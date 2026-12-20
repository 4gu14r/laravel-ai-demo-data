<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

/**
 * Read finite value restrictions from the active database schema.
 *
 * Only standalone, single-column finite constraints are inferred. Composite
 * and logical CHECK expressions are deliberately ignored rather than guessed.
 */
class DatabaseConstraintInspector
{
    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    public function allowedValues(Model $model): array
    {
        $connection = $model->getConnection();
        [$schema, $table] = $this->tableParts($connection, $model->getTable());

        try {
            return match ($connection->getDriverName()) {
                'pgsql' => $this->postgres($connection, $table, $schema),
                'sqlite' => $this->sqlite($connection, $table, $schema),
                'mysql', 'mariadb' => $this->mysql($connection, $table, $schema),
                'sqlsrv' => $this->sqlServer($connection, $table, $schema),
                default => [],
            };
        } catch (InvalidArgumentException $exception) {
            // Contradictory finite constraints must not fall back to free-form AI.
            throw $exception;
        } catch (Throwable) {
            // Keep deterministic enum and Factory constraints as fallbacks when
            // schema introspection is unavailable.
            return [];
        }
    }

    /**
     * Split an optional schema from the table name and apply the connection
     * prefix only to the table component.
     *
     * @return array{0: ?string, 1: string}
     */
    private function tableParts(Connection $connection, string $table): array
    {
        $segments = preg_split('/\s*\.\s*/', trim($table)) ?: [];
        $tableName = (string) array_pop($segments);
        $schema = $segments !== [] ? (string) end($segments) : null;

        $tableName = trim(trim($tableName, "\"[]"), chr(96));
        $schema = $schema !== null ? trim(trim($schema, "\"[]"), chr(96)) : null;

        return [
            $schema !== '' ? $schema : null,
            $connection->getTablePrefix().$tableName,
        ];
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function postgres(Connection $connection, string $table, ?string $schema): array
    {
        $allowed = [];
        $schemaFilter = $schema === null
            ? 'AND pg_table_is_visible(relation.oid)'
            : 'AND table_schema.nspname = ?';
        $parameters = [$table];

        if ($schema !== null) {
            $parameters[] = $schema;
        }

        $enumRows = $connection->select(
            <<<SQL
                SELECT attribute.attname AS column_name, enum.enumlabel AS allowed_value
                FROM pg_attribute AS attribute
                INNER JOIN pg_class AS relation ON relation.oid = attribute.attrelid
                INNER JOIN pg_namespace AS table_schema ON table_schema.oid = relation.relnamespace
                INNER JOIN pg_type AS data_type ON data_type.oid = attribute.atttypid
                INNER JOIN pg_enum AS enum ON enum.enumtypid = data_type.oid
                WHERE relation.relname = ?
                  {$schemaFilter}
                  AND attribute.attnum > 0
                  AND NOT attribute.attisdropped
                ORDER BY attribute.attnum, enum.enumsortorder
            SQL,
            $parameters,
        );

        foreach ($enumRows as $row) {
            $column = (string) $row->column_name;
            $allowed[$column][] = (string) $row->allowed_value;
        }

        $checkRows = $connection->select(
            <<<SQL
                SELECT attribute.attname AS column_name,
                       pg_get_constraintdef(constraint_row.oid) AS definition
                FROM pg_constraint AS constraint_row
                INNER JOIN pg_class AS relation ON relation.oid = constraint_row.conrelid
                INNER JOIN pg_namespace AS table_schema ON table_schema.oid = relation.relnamespace
                INNER JOIN unnest(constraint_row.conkey) AS constrained_column(attnum) ON TRUE
                INNER JOIN pg_attribute AS attribute
                    ON attribute.attrelid = relation.oid
                   AND attribute.attnum = constrained_column.attnum
                WHERE constraint_row.contype = 'c'
                  AND relation.relname = ?
                  {$schemaFilter}
                  AND cardinality(constraint_row.conkey) = 1
            SQL,
            $parameters,
        );

        foreach ($checkRows as $row) {
            $column = (string) $row->column_name;
            $values = $this->valuesFromCheck((string) $row->definition, $column);

            if ($values !== null) {
                $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values, $column);
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function sqlite(Connection $connection, string $table, ?string $schema): array
    {
        $catalog = $schema === null
            ? 'sqlite_master'
            : $connection->getQueryGrammar()->wrap($schema).'.sqlite_master';
        $row = $connection->selectOne(
            "SELECT sql FROM {$catalog} WHERE type = 'table' AND name = ?",
            [$table],
        );

        $definition = is_object($row) ? (string) ($row->sql ?? '') : '';
        $allowed = [];

        foreach ($this->checkExpressions($definition) as $expression) {
            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values, $column);
                }
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function mysql(Connection $connection, string $table, ?string $schema): array
    {
        $allowed = [];
        $columnSchemaFilter = $schema === null ? 'TABLE_SCHEMA = DATABASE()' : 'TABLE_SCHEMA = ?';
        $constraintSchemaFilter = $schema === null
            ? 'table_constraint.CONSTRAINT_SCHEMA = DATABASE()'
            : 'table_constraint.CONSTRAINT_SCHEMA = ?';
        $parameters = $schema === null ? [$table] : [$schema, $table];

        $enumRows = $connection->select(
            <<<SQL
                SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type
                FROM information_schema.COLUMNS
                WHERE {$columnSchemaFilter}
                  AND TABLE_NAME = ?
                  AND DATA_TYPE = 'enum'
            SQL,
            $parameters,
        );

        foreach ($enumRows as $row) {
            $columnType = (string) $row->column_type;

            if (preg_match('/^enum\s*\((.*)\)$/is', $columnType, $match) !== 1) {
                continue;
            }

            $values = $this->scalarList($match[1]);

            if ($values !== null) {
                $allowed[(string) $row->column_name] = $values;
            }
        }

        $checkRows = $connection->select(
            <<<SQL
                SELECT check_constraint.CHECK_CLAUSE AS definition
                FROM information_schema.TABLE_CONSTRAINTS AS table_constraint
                INNER JOIN information_schema.CHECK_CONSTRAINTS AS check_constraint
                    ON check_constraint.CONSTRAINT_SCHEMA = table_constraint.CONSTRAINT_SCHEMA
                   AND check_constraint.CONSTRAINT_NAME = table_constraint.CONSTRAINT_NAME
                WHERE {$constraintSchemaFilter}
                  AND table_constraint.TABLE_NAME = ?
                  AND table_constraint.CONSTRAINT_TYPE = 'CHECK'
            SQL,
            $parameters,
        );

        foreach ($checkRows as $row) {
            $expression = (string) $row->definition;

            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values, $column);
                }
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function sqlServer(Connection $connection, string $table, ?string $schema): array
    {
        $schemaFilter = $schema === null
            ? 'schema_definition.name = SCHEMA_NAME()'
            : 'schema_definition.name = ?';
        $parameters = $schema === null ? [$table] : [$table, $schema];

        $rows = $connection->select(
            <<<SQL
                SELECT check_constraint.definition AS definition
                FROM sys.check_constraints AS check_constraint
                INNER JOIN sys.tables AS table_definition
                    ON table_definition.object_id = check_constraint.parent_object_id
                INNER JOIN sys.schemas AS schema_definition
                    ON schema_definition.schema_id = table_definition.schema_id
                WHERE table_definition.name = ?
                  AND {$schemaFilter}
            SQL,
            $parameters,
        );

        $allowed = [];

        foreach ($rows as $row) {
            $expression = (string) $row->definition;

            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values, $column);
                }
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<int, string>
     */
    private function checkExpressions(string $definition): array
    {
        $expressions = [];
        $offset = 0;

        while (preg_match('/\bCHECK\s*\(/i', $definition, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $position = $match[0][1];
            $open = strpos($definition, '(', $position + 5);

            if ($open === false) {
                break;
            }

            $depth = 0;
            $quote = null;
            $length = strlen($definition);

            for ($index = $open; $index < $length; $index++) {
                $character = $definition[$index];

                if ($quote !== null) {
                    if ($character === $quote) {
                        if (($definition[$index + 1] ?? null) === $quote) {
                            $index++;
                            continue;
                        }

                        $quote = null;
                    }

                    continue;
                }

                if ($character === "'" || $character === '"' || ord($character) === 96) {
                    $quote = $character;
                    continue;
                }

                if ($character === '(') {
                    $depth++;
                } elseif ($character === ')') {
                    $depth--;

                    if ($depth === 0) {
                        $expressions[] = substr($definition, $open + 1, $index - $open - 1);
                        $offset = $index + 1;
                        continue 2;
                    }
                }
            }

            break;
        }

        return $expressions;
    }

    /**
     * @return array<int, string>
     */
    private function columnNames(string $expression): array
    {
        preg_match_all(
            '/(?:"([A-Za-z_][A-Za-z0-9_]*)"|\x60([A-Za-z_][A-Za-z0-9_]*)\x60|\[([A-Za-z_][A-Za-z0-9_]*)\]|(?<![A-Za-z0-9_])([A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_]))/',
            $expression,
            $matches,
        );

        $reserved = [
            'AND', 'OR', 'NOT', 'IN', 'IS', 'NULL', 'TRUE', 'FALSE',
            'CHECK', 'CAST', 'AS', 'ANY', 'ARRAY', 'CHARACTER', 'VARYING',
            'TEXT', 'VARCHAR', 'NCHAR', 'NVARCHAR', 'COLLATE', 'BINARY',
        ];
        $columns = [];

        foreach (array_merge($matches[1] ?? [], $matches[2] ?? [], $matches[3] ?? [], $matches[4] ?? []) as $name) {
            if ($name === '' || in_array(strtoupper($name), $reserved, true)) {
                continue;
            }

            $columns[$name] = true;
        }

        return array_keys($columns);
    }

    /**
     * Extract a finite IN (...) or PostgreSQL = ANY (ARRAY[...]) list for one
     * exact column. The complete CHECK expression must be a single comparison.
     *
     * @return array<int, string|int|float|bool>|null
     */
    private function valuesFromCheck(string $expression, string $column): ?array
    {
        $expression = trim($expression);

        if (preg_match('/^CHECK\s*\((.*)\)\s*$/is', $expression, $checkMatch) === 1) {
            $expression = $checkMatch[1];
        }

        $expression = $this->stripOuterParentheses($expression);
        $quotedColumn = preg_quote($column, '/');
        $identifier = '(?:"'.$quotedColumn.'"|\x60'.$quotedColumn.'\x60|\['.$quotedColumn.'\]|'.$quotedColumn.')';
        $leftOperand = '\(?\s*'.$identifier.'\s*\)?';
        $cast = '(?:\s*::\s*[A-Za-z_][A-Za-z0-9_]*(?:\s+[A-Za-z_][A-Za-z0-9_]*)?(?:\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\))?(?:\[\])?)?';

        if (preg_match(
            '/^\s*'.$leftOperand.$cast.'\s+IN\s*\((.*)\)\s*$/is',
            $expression,
            $match,
        ) === 1) {
            return $this->scalarList($match[1]);
        }

        if (preg_match(
            '/^\s*'.$leftOperand.$cast.'\s*=\s*ANY\s*\((.*)\)\s*$/is',
            $expression,
            $match,
        ) !== 1) {
            return null;
        }

        $arrayExpression = $this->stripOuterParentheses($match[1]);

        if (preg_match(
            '/^\s*\(?\s*ARRAY\s*\[([^\]]*)\]\s*\)?'.$cast.'\s*$/is',
            $arrayExpression,
            $arrayMatch,
        ) !== 1) {
            return null;
        }

        return $this->scalarList($arrayMatch[1]);
    }

    private function stripOuterParentheses(string $expression): string
    {
        $expression = trim($expression);

        while (strlen($expression) >= 2
            && $expression[0] === '('
            && $expression[strlen($expression) - 1] === ')') {
            $depth = 0;
            $quote = null;
            $wrapped = true;
            $length = strlen($expression);

            for ($index = 0; $index < $length; $index++) {
                $character = $expression[$index];

                if ($quote !== null) {
                    if ($character === $quote) {
                        if (($expression[$index + 1] ?? null) === $quote) {
                            $index++;
                            continue;
                        }

                        $quote = null;
                    }

                    continue;
                }

                if ($character === "'" || $character === '"' || ord($character) === 96) {
                    $quote = $character;
                    continue;
                }

                if ($character === '(') {
                    $depth++;
                } elseif ($character === ')') {
                    $depth--;

                    if ($depth === 0 && $index < $length - 1) {
                        $wrapped = false;
                        break;
                    }
                }
            }

            if (! $wrapped || $depth !== 0 || $quote !== null) {
                break;
            }

            $expression = trim(substr($expression, 1, -1));
        }

        return $expression;
    }

    /**
     * Parse a comma-separated list containing only SQL scalar literals.
     *
     * @return array<int, string|int|float|bool>|null
     */
    private function scalarList(string $expression): ?array
    {
        $tokens = $this->splitSqlList($expression);

        if ($tokens === []) {
            return null;
        }

        $values = [];

        foreach ($tokens as $token) {
            $value = $this->scalarValue($token);

            if ($value === null) {
                return null;
            }

            if (! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values !== [] ? $values : null;
    }

    /**
     * @return array<int, string>
     */
    private function splitSqlList(string $expression): array
    {
        $tokens = [];
        $current = '';
        $quoted = false;
        $depth = 0;
        $length = strlen($expression);

        for ($index = 0; $index < $length; $index++) {
            $character = $expression[$index];

            if ($quoted) {
                $current .= $character;

                if ($character === "'") {
                    if (($expression[$index + 1] ?? null) === "'") {
                        $current .= $expression[++$index];
                    } else {
                        $quoted = false;
                    }
                }

                continue;
            }

            if ($character === "'") {
                $quoted = true;
                $current .= $character;
                continue;
            }

            if ($character === '(') {
                $depth++;
            } elseif ($character === ')') {
                $depth--;

                if ($depth < 0) {
                    return [];
                }
            }

            if ($character === ',' && $depth === 0) {
                $tokens[] = trim($current);
                $current = '';
                continue;
            }

            $current .= $character;
        }

        if ($quoted || $depth !== 0) {
            return [];
        }

        $tokens[] = trim($current);

        return array_values(array_filter($tokens, static fn (string $token): bool => $token !== ''));
    }

    /**
     * @return string|int|float|bool|null
     */
    private function scalarValue(string $token): string|int|float|bool|null
    {
        $token = trim($token);
        $cast = '(?:\s*::\s*[A-Za-z_][A-Za-z0-9_]*(?:\s+[A-Za-z_][A-Za-z0-9_]*)?(?:\s*\(\s*\d+(?:\s*,\s*\d+)?\s*\))?(?:\[\])?)?';

        if (preg_match('~^\'((?:\'\'|[^\'])*)\''.$cast.'$~is', $token, $match) === 1) {
            return str_replace("''", "'", $match[1]);
        }

        if (preg_match('/^(-?\d+)'.$cast.'$/i', $token, $match) === 1) {
            return (int) $match[1];
        }

        if (preg_match('/^(-?\d+\.\d+)'.$cast.'$/i', $token, $match) === 1) {
            return (float) $match[1];
        }

        if (preg_match('/^(TRUE|FALSE)'.$cast.'$/i', $token, $match) === 1) {
            return strtoupper($match[1]) === 'TRUE';
        }

        return null;
    }

    /**
     * @param array<string, array<int, string|int|float|bool>> $allowed
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function normalize(array $allowed): array
    {
        foreach ($allowed as $column => $values) {
            $unique = [];

            foreach ($values as $value) {
                if (! in_array($value, $unique, true)) {
                    $unique[] = $value;
                }
            }

            if ($unique === []) {
                unset($allowed[$column]);
                continue;
            }

            $allowed[$column] = $unique;
        }

        return $allowed;
    }

    /**
     * @param array<int, string|int|float|bool>|null $current
     * @param array<int, string|int|float|bool> $next
     * @return array<int, string|int|float|bool>
     */
    private function intersect(?array $current, array $next, string $column): array
    {
        if ($current === null) {
            return $this->uniqueStrict($next);
        }

        $intersection = array_values(array_filter(
            $current,
            static fn (string|int|float|bool $value): bool => in_array($value, $next, true),
        ));

        if ($intersection === []) {
            throw new InvalidArgumentException(
                "Conflicting finite database constraints were found for column '{$column}'.",
            );
        }

        return $this->uniqueStrict($intersection);
    }

    /**
     * @param array<int, string|int|float|bool> $values
     * @return array<int, string|int|float|bool>
     */
    private function uniqueStrict(array $values): array
    {
        $unique = [];

        foreach ($values as $value) {
            if (! in_array($value, $unique, true)) {
                $unique[] = $value;
            }
        }

        return $unique;
    }
}
