<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ReflectionClass;

/**
 * Discover backed enums using conventional model/attribute names.
 *
 * For a model App\Models\TransitionItem and a field named "direction", this
 * recognizes App\Enums\TransitionItemDirectionEnum without requiring an
 * Eloquent cast or a custom Factory contract.
 */
class ModelFieldEnumInspector
{
    /**
     * @param array<int, string> $fields
     * @return array<string, array<int, string|int>>
     */
    public function allowedValues(Model $model, array $fields): array
    {
        $reflection = new ReflectionClass($model);
        $modelName = $reflection->getShortName();
        $namespaces = $this->enumNamespaces($reflection->getNamespaceName());
        $allowed = [];

        foreach ($fields as $field) {
            if (! is_string($field) || $field === '') {
                continue;
            }

            $fieldName = Str::studly($field);
            $classNames = [
                $modelName.$fieldName.'Enum',
                $fieldName.'Enum',
            ];

            foreach ($namespaces as $namespace) {
                foreach ($classNames as $className) {
                    $enumClass = $namespace !== ''
                        ? $namespace.'\\'.$className
                        : $className;

                    if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
                        continue;
                    }

                    // BackedEnum::cases() is the built-in enum API. No
                    // application-defined enum methods are invoked here.
                    $values = array_map(
                        static fn (BackedEnum $case): string|int => $case->value,
                        $enumClass::cases(),
                    );

                    if ($values !== []) {
                        $allowed[$field] = $this->uniqueStrict($values);
                        break 2;
                    }
                }
            }
        }

        return $allowed;
    }

    /**
     * @return array<int, string>
     */
    private function enumNamespaces(string $modelNamespace): array
    {
        $namespaces = [$modelNamespace];

        $segments = explode('\\', $modelNamespace);

        foreach ($segments as $index => $segment) {
            if (! in_array(strtolower($segment), ['model', 'models'], true)) {
                continue;
            }

            $enumSegment = strtolower($segment) === 'model' ? 'Enum' : 'Enums';
            $segments[$index] = $enumSegment;
            $namespaces[] = implode('\\', $segments);
            $segments[$index] = $segment;
        }

        $namespaces[] = trim($modelNamespace.'\\Enums', '\\');
        $namespaces[] = trim($modelNamespace.'\\Enum', '\\');

        return array_values(array_unique($namespaces));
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
}
