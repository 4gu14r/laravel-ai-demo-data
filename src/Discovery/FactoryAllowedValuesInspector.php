<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use BackedEnum;
use Illuminate\Database\Eloquent\Factories\Factory;
use ReflectionMethod;

class FactoryAllowedValuesInspector
{
    /**
     * Discover finite values selected by conventional randomElement(Enum::cases())
     * or randomElement(Enum::selectableValues()) Factory expressions.
     *
     * Source is parsed statically. Application methods are never invoked.
     *
     * @return array<string, array<int, string|int>>
     */
    public function allowedValues(Factory $factory): array
    {
        $definitionMethod = new ReflectionMethod($factory, 'definition');
        $source = $this->methodSource($definitionMethod);

        if ($source === null) {
            return [];
        }

        $source = $this->withoutComments($source);
        $definitionClass = $definitionMethod->getDeclaringClass();
        $imports = $this->imports((string) $definitionMethod->getFileName());
        $allowed = [];

        preg_match_all(
            <<<'REGEX'
                ~(['"])([A-Za-z_][A-Za-z0-9_]*)\1\s*=>\s*(?:fake\(\)|\$this->faker)\s*->\s*randomElement\(\s*(\\?[A-Za-z_][A-Za-z0-9_\\]*)::([A-Za-z_][A-Za-z0-9_]*)\s*\(\s*\)\s*\)~s
            REGEX,
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            $field = $match[2];
            $enumClass = $this->resolveClass($match[3], $definitionClass->getNamespaceName(), $imports);
            $method = $match[4];

            if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
                continue;
            }

            $values = $this->enumValues($enumClass, $method);

            if ($values !== null && $values !== []) {
                $allowed[$field] = $values;
            }
        }

        return $allowed;
    }

    /**
     * @return array<int, string|int>|null
     */
    private function enumValues(string $enumClass, string $method): ?array
    {
        if ($method === 'cases') {
            return array_map(
                static fn (BackedEnum $case): string|int => $case->value,
                $enumClass::cases(),
            );
        }

        if (! method_exists($enumClass, $method)) {
            return null;
        }

        $reflection = new ReflectionMethod($enumClass, $method);

        if (! $reflection->isStatic()
            || $reflection->getNumberOfRequiredParameters() > 0
            || $reflection->getDeclaringClass()->getName() !== $enumClass) {
            return null;
        }

        $source = $this->methodSource($reflection);

        if ($source === null) {
            return null;
        }

        $source = $this->withoutComments($source);
        $source = preg_replace('/^.*?\{\s*/s', '', $source, 1) ?? $source;
        $source = preg_replace('/\}\s*$/', '', $source, 1) ?? $source;

        if (preg_match('/^\s*return\s*\[(.*)\]\s*;\s*$/s', $source, $match) !== 1) {
            return null;
        }

        $items = $this->splitArrayItems($match[1]);
        $definitionClass = $reflection->getDeclaringClass();
        $imports = $this->imports((string) $reflection->getFileName());

        if ($items === []) {
            return null;
        }

        $values = [];

        foreach ($items as $item) {
            $value = $this->enumArrayValue($item, $enumClass, $definitionClass->getNamespaceName(), $imports);

            if ($value === null) {
                return null;
            }

            $values[] = $value;
        }

        return $this->uniqueStrict($values);
    }

    /**
     * @return array<int, string|int>|null
     */
    private function enumArrayValue(string $expression, string $enumClass, string $namespace, array $imports): string|int|null
    {
        $expression = trim($expression);

        if (preg_match('/^(\\\\)?([A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)\s*->\s*value$/', $expression, $match) === 1) {
            $resolvedClass = $this->resolveClass($match[2], $namespace, $imports);
            $case = constant($resolvedClass.'::'.$match[3]);

            return $case instanceof BackedEnum ? $case->value : null;
        }

        if (preg_match('/^\\?([A-Za-z_][A-Za-z0-9_\\]*)::([A-Za-z_][A-Za-z0-9_]*)\s*->\s*value$/', $expression, $match) === 1) {
            $resolvedClass = $this->resolveClass($match[1], $namespace, $imports);
            $case = constant($resolvedClass.'::'.$match[2]);

            return $case instanceof BackedEnum ? $case->value : null;
        }

        if (preg_match("/^'((?:\\\\\\\\.|[^'])*)'$/s", $expression, $match) === 1) {
            return str_replace(["\\\\'", "\\\\\\\\"], ["'", "\\\\"], $match[1]);
        }

        if (preg_match('/^"((?:\\\\\\\\.|[^"])*)"$/s', $expression, $match) === 1) {
            return stripcslashes($match[1]);
        }

        if (preg_match('/^-?\d+$/', $expression) === 1) {
            return (int) $expression;
        }

        return null;
    }

    /**
     * Split a simple PHP array literal into top-level comma-separated items.
     *
     * @return array<int, string>
     */
    private function splitArrayItems(string $expression): array
    {
        $items = [];
        $current = '';
        $quote = null;
        $escaped = false;
        $depth = 0;

        foreach (str_split($expression) as $character) {
            if ($quote !== null) {
                $current .= $character;

                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                $current .= $character;
                continue;
            }

            if ($character === '(' || $character === '[' || $character === '{') {
                $depth++;
            } elseif ($character === ')' || $character === ']' || $character === '}') {
                $depth--;
            }

            if ($character === ',' && $depth === 0) {
                if (trim($current) !== '') {
                    $items[] = trim($current);
                }

                $current = '';
                continue;
            }

            $current .= $character;
        }

        if (trim($current) !== '') {
            $items[] = trim($current);
        }

        return $items;
    }

    private function methodSource(ReflectionMethod $method): ?string
    {
        $file = $method->getFileName();

        if (! is_string($file) || ! is_file($file)) {
            return null;
        }

        $lines = file($file);

        if ($lines === false) {
            return null;
        }

        return implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));
    }

    private function withoutComments(string $source): string
    {
        $filtered = '';

        foreach (token_get_all('<?php '.$source) as $token) {
            if (is_array($token)) {
                [$type, $text] = $token;

                if ($type === T_OPEN_TAG || $type === T_COMMENT || $type === T_DOC_COMMENT) {
                    continue;
                }

                $filtered .= $text;
                continue;
            }

            $filtered .= $token;
        }

        return $filtered;
    }

    /**
     * @return array<string, string>
     */
    private function imports(string $file): array
    {
        $source = is_file($file) ? file_get_contents($file) : false;

        if (! is_string($source)) {
            return [];
        }

        preg_match_all('/^\s*use\s+([^;]+);/m', $source, $matches);
        $imports = [];

        foreach ($matches[1] ?? [] as $statement) {
            $statement = trim($statement);

            if (str_starts_with($statement, 'function ') || str_starts_with($statement, 'const ') || str_contains($statement, '{')) {
                continue;
            }

            $parts = preg_split('/\s+as\s+/i', $statement);
            $class = ltrim(trim($parts[0] ?? ''), '\\');

            if ($class === '') {
                continue;
            }

            $imports[trim($parts[1] ?? class_basename($class))] = $class;
        }

        return $imports;
    }

    /**
     * @param array<int, string|int> $values
     * @return array<int, string|int>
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

    /**
     * @param array<string, string> $imports
     */
    private function resolveClass(string $name, string $namespace, array $imports): string
    {
        $name = trim($name);

        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $parts = explode('\\', $name, 2);
        $alias = $parts[0];

        if (isset($imports[$alias])) {
            return $imports[$alias].(isset($parts[1]) ? '\\'.$parts[1] : '');
        }

        return trim($namespace.'\\'.$name, '\\');
    }
}
