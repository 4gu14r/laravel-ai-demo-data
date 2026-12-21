<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Support\Facades\File;

/**
 * Discover application-owned model workflows without executing application code.
 *
 * The scanner only reads PHP source and extracts class names, Eloquent observer
 * registrations, observer lifecycle methods, model write calls, and relationships
 * already discovered by ModelDiscovery. Source contents and literal values are
 * never returned.
 */
class ApplicationWorkflowDiscovery
{
    public function __construct(private readonly ApplicationCodeAnalyzer $codeAnalyzer) {}
    private const WRITE_METHODS = [
        'create',
        'createMany',
        'forceCreate',
        'firstOrCreate',
        'updateOrCreate',
        'upsert',
        'insert',
        'insertGetId',
        'update',
        'increment',
        'decrement',
        'delete',
        'forceDelete',
        'restore',
    ];

    private const OBSERVER_EVENTS = [
        'retrieved',
        'creating',
        'created',
        'updating',
        'updated',
        'saving',
        'saved',
        'deleting',
        'deleted',
        'restoring',
        'restored',
        'replicating',
        'forceDeleting',
        'forceDeleted',
    ];

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array{
     *     observers: array<int, array<string, mixed>>,
     *     derived_models: array<string, array<string, mixed>>,
     *     aggregate_children: array<string, array<string, mixed>>
     * }
     */
    public function discover(array $models, ?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $files = $this->phpFiles($root.DIRECTORY_SEPARATOR.'app');
        $sources = [];
        $classFiles = [];

        foreach ($files as $path) {
            try {
                $source = $this->withoutCommentsAndStrings(File::get($path));
            } catch (\Throwable) {
                continue;
            }

            $class = $this->declaredClass($source);

            if ($class !== null) {
                $classFiles[$class] = $path;
            }

            $sources[$path] = $source;
        }

        $registrations = [];

        foreach ($sources as $path => $source) {
            $namespace = $this->namespace($source);
            $imports = $this->imports($source);

            preg_match_all(
                '/\b([A-Za-z_][A-Za-z0-9_\\\\]*)\s*::\s*observe\s*\(\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*::\s*class\s*\)/',
                $source,
                $matches,
                PREG_SET_ORDER,
            );

            foreach ($matches as $match) {
                $modelClass = $this->resolveClass($match[1], $namespace, $imports);
                $observerClass = $this->resolveClass($match[2], $namespace, $imports);

                if (isset($models[$modelClass])) {
                    $registrations[$modelClass][$observerClass] = true;
                }
            }

            // Model-local boot methods commonly use static::observe(...) or
            // self::observe(...) instead of naming the model class explicitly.
            $declaredModel = $this->declaredClass($source);

            if ($declaredModel !== null && isset($models[$declaredModel])) {
                preg_match_all(
                    '/\b(?:static|self)\s*::\s*observe\s*\(\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*::\s*class\s*\)/',
                    $source,
                    $localMatches,
                );

                foreach ($localMatches[1] as $observerName) {
                    $observerClass = $this->resolveClass($observerName, $namespace, $imports);
                    $registrations[$declaredModel][$observerClass] = true;
                }
            }

            // Laravel's ObservedBy attribute can be placed on an Eloquent model.
            preg_match_all(
                '/#\[\s*([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*\((.*?)\)\s*\]/s',
                $source,
                $attributes,
                PREG_SET_ORDER,
            );

            foreach ($attributes as $attribute) {
                $attributeClass = $this->resolveClass($attribute[1], $namespace, $imports);

                if (class_basename($attributeClass) !== 'ObservedBy') {
                    continue;
                }

                preg_match_all(
                    '/([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*::\s*class/',
                    $attribute[2],
                    $observerMatches,
                );

                $sourceModel = $this->declaredClass($source);

                if ($sourceModel === null || ! isset($models[$sourceModel])) {
                    continue;
                }

                foreach ($observerMatches[1] as $observerName) {
                    $observerClass = $this->resolveClass($observerName, $namespace, $imports);
                    $registrations[$sourceModel][$observerClass] = true;
                }
            }
        }

        $observers = [];
        $derivedModels = [];

        foreach ($registrations as $sourceModel => $registeredObservers) {
            foreach (array_keys($registeredObservers) as $observerClass) {
                $observerPath = $classFiles[$observerClass] ?? null;

                if ($observerPath === null) {
                    continue;
                }

                $observerSource = $sources[$observerPath] ?? '';
                $namespace = $this->namespace($observerSource);
                $imports = $this->imports($observerSource);
                $events = $this->observerEvents($observerSource);
                $effects = $this->modelWriteEffects($observerSource, $namespace, $imports, $models);

                $observers[] = [
                    'source_model' => $sourceModel,
                    'observer_class' => $observerClass,
                    'events' => $events,
                    'effects' => $effects,
                ];

                foreach ($effects as $effect) {
                    $target = $effect['model'];

                    if ($target === $sourceModel) {
                        continue;
                    }

                    $derivedModels[$target]['sources'][$sourceModel] = true;
                    $derivedModels[$target]['observers'][$observerClass] = true;

                    foreach ($effect['operations'] as $operation) {
                        $derivedModels[$target]['operations'][$operation] = true;
                    }
                }
            }
        }

        $normalizedDerived = [];

        foreach ($derivedModels as $class => $evidence) {
            $normalizedDerived[$class] = [
                'sources' => array_keys($evidence['sources'] ?? []),
                'observers' => array_keys($evidence['observers'] ?? []),
                'operations' => array_keys($evidence['operations'] ?? []),
                'reason' => 'An application observer registered for a source model performs write operations on this model.',
            ];
            sort($normalizedDerived[$class]['sources']);
            sort($normalizedDerived[$class]['observers']);
            sort($normalizedDerived[$class]['operations']);
        }

        ksort($normalizedDerived);
        usort($observers, static fn (array $a, array $b): int => [$a['source_model'], $a['observer_class']] <=> [$b['source_model'], $b['observer_class']]);

        $result = [
            'observers' => $observers,
            'derived_models' => $normalizedDerived,
            'aggregate_children' => $this->aggregateChildren($models),
        ];

        // Full application call-graph analysis is reserved for the opt-in
        // domain-workflow mode. Factory-first generation needs only observer
        // and aggregate metadata to avoid duplicate derived records.
        if ((bool) config('demo-data.generation.domain_workflows', false)) {
            $result['code_graph'] = $this->codeAnalyzer->discover($root);
        }

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<string, array<string, mixed>>
     */
    private function aggregateChildren(array $models): array
    {
        $children = [];

        foreach ($models as $parentClass => $parent) {
            if (! (bool) ($parent['factory']['available'] ?? false)) {
                continue;
            }

            foreach (($parent['relationships'] ?? []) as $relationship) {
                $childClass = $relationship['related_model'] ?? null;
                $type = $relationship['type'] ?? null;

                if (! is_string($childClass)
                    || ! isset($models[$childClass])
                    || $childClass === $parentClass
                    || ! in_array($type, ['has_many', 'has_one'], true)) {
                    continue;
                }

                $relationshipName = strtolower((string) ($relationship['name'] ?? ''));
                $relationshipName = trim(preg_replace('/([a-z])([A-Z])/', '$1_$2', $relationshipName) ?? '', '_');
                $childHasFactory = (bool) ($models[$childClass]['factory']['available'] ?? false);
                $isLineItemRelationship = preg_match('/(^|_)(items?|lines?|details?|entries|rows?|components?)(_|$)/', $relationshipName) === 1;
                $parentBasename = class_basename($parentClass);
                $childBasename = class_basename($childClass);
                $isConventionalOwnedChild = str_starts_with($childBasename, $parentBasename)
                    && preg_match('/(item|line|detail|entry|row|component)s?$/i', $childBasename) === 1;

                // A regular has-many association (for example Category::products())
                // does not by itself make the child an aggregate-owned record.
                // Factory-backed children are treated as aggregate items only when
                // the relationship or class naming provides a conventional signal.
                if ($childHasFactory && ! $isLineItemRelationship && ! $isConventionalOwnedChild) {
                    continue;
                }

                $children[$childClass]['parents'][$parentClass.'::'.($relationship['name'] ?? 'unknown')] = [
                    'model' => $parentClass,
                    'relationship' => $relationship['name'] ?? null,
                    'type' => $type,
                    'foreign_key' => $relationship['foreign_key'] ?? null,
                ];
            }
        }

        $normalized = [];

        foreach ($children as $childClass => $metadata) {
            $parents = array_values($metadata['parents'] ?? []);
            usort($parents, static fn (array $a, array $b): int => [$a['model'], $a['relationship']] <=> [$b['model'], $b['relationship']]);

            $normalized[$childClass] = [
                'parents' => $parents,
                'reason' => 'This model is owned by a parent aggregate and must be created through the parent workflow, even when it has its own Laravel factory.',
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<int, array{model: string, operations: array<int, string>}>
     */
    private function modelWriteEffects(string $source, string $namespace, array $imports, array $models): array
    {
        $effects = [];

        preg_match_all(
            '/\b([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*::\s*('.implode('|', self::WRITE_METHODS).')\s*\(/i',
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            $modelClass = $this->resolveClass($match[1], $namespace, $imports);

            if (! isset($models[$modelClass])) {
                continue;
            }

            $operation = $match[2];
            $effects[$modelClass][$operation] = true;
        }

        $normalized = [];

        foreach ($effects as $model => $operations) {
            $names = array_keys($operations);
            sort($names);
            $normalized[] = ['model' => $model, 'operations' => $names];
        }

        usort($normalized, static fn (array $a, array $b): int => $a['model'] <=> $b['model']);

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    private function observerEvents(string $source): array
    {
        preg_match_all(
            '/\bfunction\s+('.implode('|', self::OBSERVER_EVENTS).')\s*\(/i',
            $source,
            $matches,
        );

        $events = array_values(array_unique(array_map('strtolower', $matches[1] ?? [])));
        sort($events);

        return $events;
    }

    /**
     * @return array<string, string>
     */
    private function imports(string $source): array
    {
        preg_match_all('/^\s*use\s+([^;]+);/m', $source, $matches);
        $imports = [];

        foreach ($matches[1] ?? [] as $statement) {
            $statement = trim($statement);

            if (str_starts_with($statement, 'function ') || str_starts_with($statement, 'const ')) {
                continue;
            }

            // Grouped imports are ignored safely; ordinary PSR-4 imports are the
            // common form used by Laravel observer registrations.
            if (str_contains($statement, '{')) {
                continue;
            }

            $parts = preg_split('/\s+as\s+/i', $statement);
            $class = ltrim(trim($parts[0] ?? ''), '\\');

            if ($class === '') {
                continue;
            }

            $alias = trim($parts[1] ?? class_basename($class));
            $imports[$alias] = $class;
        }

        return $imports;
    }

    /**
     * @param array<string, string> $imports
     */
    private function resolveClass(string $name, ?string $namespace, array $imports): string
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

        return trim((string) $namespace.'\\'.$name, '\\');
    }

    private function namespace(string $source): ?string
    {
        if (preg_match('/\bnamespace\s+([^;{]+)\s*[;{]/', $source, $match) === 1) {
            return trim($match[1]);
        }

        return null;
    }

    private function declaredClass(string $source): ?string
    {
        $namespace = $this->namespace($source);

        if (preg_match('/\bclass\s+([A-Za-z_][A-Za-z0-9_]*)/', $source, $match) !== 1) {
            return null;
        }

        return trim((string) $namespace.'\\'.$match[1], '\\');
    }

    /**
     * Keep PHP structure while removing comments and literal contents.
     *
     * This prevents examples or documentation inside comments and strings from
     * being mistaken for real observer registrations or model write calls.
     */
    private function withoutCommentsAndStrings(string $source): string
    {
        $filtered = '';

        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                $filtered .= $token;
                continue;
            }

            [$type, $text] = $token;

            if (in_array($type, [
                T_COMMENT,
                T_DOC_COMMENT,
                T_CONSTANT_ENCAPSED_STRING,
                T_ENCAPSED_AND_WHITESPACE,
                T_INLINE_HTML,
                T_START_HEREDOC,
                T_END_HEREDOC,
            ], true)) {
                $filtered .= preg_replace('/[^\\r\\n]/', ' ', $text) ?? str_repeat(' ', strlen($text));
                continue;
            }

            $filtered .= $text;
        }

        return $filtered;
    }

    /**
     * @return array<int, string>
     */
    private function phpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $paths = [];

        foreach (File::allFiles($directory) as $file) {
            if (strtolower($file->getExtension()) === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }
}
