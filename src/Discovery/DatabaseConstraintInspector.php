<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Read finite value restrictions from the active database schema.
 *
 * Only recognizable finite constraints are returned. Arbitrary CHECK
 * expressions such as ranges and multi-column business rules are not guessed.
 */
class DatabaseConstraintInspector
{
    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    public function allowedValues(Model $model): array
    {
        $connection = $model->getConnection();
        $table = $connection->getTablePrefix().$model->getTable();

        try {
            return match ($connection->getDriverName()) {
                'pgsql' => $this->postgres($connection, $table),
                'sqlite' => $this->sqlite($connection, $table),
                'mysql', 'mariadb' => $this->mysql($connection, $table),
                'sqlsrv' => $this->sqlServer($connection, $table),
                default => [],
            };
        } catch (Throwable) {
            // Explicit Factory constraints and PHP enum casts remain available
            // as deterministic fallbacks when schema introspection is unavailable.
            return [];
        }
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function postgres(Connection $connection, string $table): array
    {
        $allowed = [];

        $enumRows = $connection->select(
            <<<'SQL'
                SELECT attribute.attname AS column_name, enum.enumlabel AS allowed_value
                FROM pg_attribute AS attribute
                INNER JOIN pg_class AS relation ON relation.oid = attribute.attrelid
                INNER JOIN pg_namespace AS namespace ON namespace.oid = relation.relnamespace
                INNER JOIN pg_type AS data_type ON data_type.oid = attribute.atttypid
                INNER JOIN pg_enum AS enum ON enum.enumtypid = data_type.oid
                WHERE relation.relname = ?
                  AND namespace.nspname = ANY (current_schemas(false))
                  AND attribute.attnum > 0
                  AND NOT attribute.attisdropped
                ORDER BY attribute.attnum, enum.enumsortorder
            SQL,
            [$table],
        );

        foreach ($enumRows as $row) {
            $column = (string) $row->column_name;
            $allowed[$column][] = (string) $row->allowed_value;
        }

        $checkRows = $connection->select(
            <<<'SQL'
                SELECT attribute.attname AS column_name,
                       pg_get_constraintdef(constraint_row.oid) AS definition
                FROM pg_constraint AS constraint_row
                INNER JOIN pg_class AS relation ON relation.oid = constraint_row.conrelid
                INNER JOIN pg_namespace AS namespace ON namespace.oid = relation.relnamespace
                INNER JOIN unnest(constraint_row.conkey) AS constrained_column(attnum) ON TRUE
                INNER JOIN pg_attribute AS attribute
                    ON attribute.attrelid = relation.oid
                   AND attribute.attnum = constrained_column.attnum
                WHERE constraint_row.contype = 'c'
                  AND relation.relname = ?
                  AND namespace.nspname = ANY (current_schemas(false))
            SQL,
            [$table],
        );

        foreach ($checkRows as $row) {
            $column = (string) $row->column_name;
            $values = $this->valuesFromCheck((string) $row->definition, $column);

            if ($values !== null) {
                $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values);
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function sqlite(Connection $connection, string $table): array
    {
        $row = $connection->selectOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        );

        $definition = is_object($row) ? (string) ($row->sql ?? '') : '';
        $allowed = [];

        foreach ($this->checkExpressions($definition) as $expression) {
            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values);
                }
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function mysql(Connection $connection, string $table): array
    {
        $allowed = [];

        $enumRows = $connection->select(
            <<<'SQL'
                SELECT COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = ?
                  AND DATA_TYPE = 'enum'
            SQL,
            [$table],
        );

        foreach ($enumRows as $row) {
            $column = (string) $row->column_name;
            $values = $this->sqlStringLiterals((string) $row->column_type);

            if ($values !== []) {
                $allowed[$column] = $values;
            }
        }

        $checkRows = $connection->select(
            <<<'SQL'
                SELECT check_constraint.CHECK_CLAUSE AS definition
                FROM information_schema.TABLE_CONSTRAINTS AS table_constraint
                INNER JOIN information_schema.CHECK_CONSTRAINTS AS check_constraint
                    ON check_constraint.CONSTRAINT_SCHEMA = table_constraint.CONSTRAINT_SCHEMA
                   AND check_constraint.CONSTRAINT_NAME = table_constraint.CONSTRAINT_NAME
                WHERE table_constraint.CONSTRAINT_SCHEMA = DATABASE()
                  AND table_constraint.TABLE_NAME = ?
                  AND table_constraint.CONSTRAINT_TYPE = 'CHECK'
            SQL,
            [$table],
        );

        foreach ($checkRows as $row) {
            $expression = (string) $row->definition;

            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values);
                }
            }
        }

        return $this->normalize($allowed);
    }

    /**
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function sqlServer(Connection $connection, string $table): array
    {
        $rows = $connection->select(
            <<<'SQL'
                SELECT check_constraint.definition AS definition
                FROM sys.check_constraints AS check_constraint
                INNER JOIN sys.tables AS table_definition
                    ON table_definition.object_id = check_constraint.parent_object_id
                WHERE table_definition.name = ?
            SQL,
            [$table],
        );

        $allowed = [];

        foreach ($rows as $row) {
            $expression = (string) $row->definition;

            foreach ($this->columnNames($expression) as $column) {
                $values = $this->valuesFromCheck($expression, $column);

                if ($values !== null) {
                    $allowed[$column] = $this->intersect($allowed[$column] ?? null, $values);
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

        while (($position = stripos($definition, 'CHECK', $offset)) !== false) {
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
            '/(?:["\x60\[])([A-Za-z_][A-Za-z0-9_]*)["\x60\]]|(?<![A-Za-z0-9_])([A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_])/',
            $expression,
            $matches,
        );

        $reserved = [
            'AND', 'OR', 'NOT', 'IN', 'IS', 'NULL', 'TRUE', 'FALSE',
            'CHECK', 'CAST', 'AS', 'ANY', 'ARRAY', 'CHARACTER', 'VARYING',
            'TEXT', 'VARCHAR', 'NCHAR', 'NVARCHAR', 'COLLATE', 'BINARY',
        ];
        $columns = [];

        foreach (array_merge($matches[1] ?? [], $matches[2] ?? []) as $name) {
            if ($name === '' || in_array(strtoupper($name), $reserved, true)) {
                continue;
            }

            $columns[$name] = true;
        }

        return array_keys($columns);
    }

    /**
     * Extract a finite IN (...) or PostgreSQL = ANY (ARRAY[...]) list for one
     * exact column. Other CHECK expression shapes are intentionally ignored.
     *
     * @return array<int, string|int|float|bool>|null
     */
    private function valuesFromCheck(string $expression, string $column): ?array
    {
        $quotedColumn = preg_quote($column, '/');
        $identifier = '(?:"'.$quotedColumn.'"|\x60'.$quotedColumn.'\x60|\['.$quotedColumn.'\]|'.$quotedColumn.')';

        if (preg_match(
            '/'.$identifier.'\s*(?:::\s*[A-Za-z_][A-Za-z0-9_ ]*)?\s+NOT\s+IN\s*\(/i',
            $expression,
        ) === 1) {
            return null;
        }

        $list = null;

        if (preg_match(
            '/'.$identifier.'\s*(?:::\s*[A-Za-z_][A-Za-z0-9_ ]*)?\s+IN\s*\(([^()]*)\)/i',
            $expression,
            $match,
        ) === 1) {
            $list = $match[1];
        } elseif (preg_match(
            '/\(?\s*'.$identifier.'\s*\)?\s*(?:::\s*[A-Za-z_][A-Za-z0-9_ ]*)?\s*=\s*ANY\s*\(\s*\(?\s*ARRAY\s*\[([^\]]+)\]/i',
            $expression,
            $match,
        ) === 1) {
            $list = $match[1];
        }

        if ($list === null) {
            return null;
        }

        $values = $this->sqlStringLiterals($list);

        if ($values !== []) {
            return $values;
        }

        $tokens = array_map('trim', explode(',', $list));
        $scalars = [];

        foreach ($tokens as $token) {
            $token = preg_replace('/::[A-Za-z_][A-Za-z0-9_ ]*$/', '', $token) ?? $token;

            if (preg_match('/^-?\d+$/', $token) === 1) {
                $scalars[] = (int) $token;
            } elseif (preg_match('/^-?\d+\.\d+$/', $token) === 1) {
                $scalars[] = (float) $token;
            } elseif (in_array(strtoupper($token), ['TRUE', 'FALSE'], true)) {
                $scalars[] = strtoupper($token) === 'TRUE';
            } else {
                return null;
            }
        }

        return $scalars !== [] ? array_values(array_unique($scalars, SORT_REGULAR)) : null;
    }

    /**
     * @return array<int, string>
     */
    private function sqlStringLiterals(string $expression): array
    {
        preg_match_all("/'((?:''|[^'])*)'/", $expression, $matches);

        $values = array_map(
            static fn (string $value): string => str_replace("''", "'", $value),
            $matches[1] ?? [],
        );

        return array_values(array_unique($values));
    }

    /**
     * @param array<string, array<int, string|int|float|bool>> $allowed
     * @return array<string, array<int, string|int|float|bool>>
     */
    private function normalize(array $allowed): array
    {
        foreach ($allowed as $column => $values) {
            $values = array_values(array_unique($values, SORT_REGULAR));

            if ($values === []) {
                unset($allowed[$column]);
                continue;
            }

            $allowed[$column] = $values;
        }

        return $allowed;
    }

    /**
     * @param array<int, string|int|float|bool>|null $current
     * @param array<int, string|int|float|bool> $next
     * @return array<int, string|int|float|bool>
     */
    private function intersect(?array $current, array $next): array
    {
        if ($current === null) {
            return $next;
        }

        return array_values(array_filter(
            $current,
            static fn (string|int|float|bool $value): bool => in_array($value, $next, true),
        ));
    }
}
