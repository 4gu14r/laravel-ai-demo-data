<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Verifies source-grounded operations and their statically visible dependency
 * chains. Unresolved calls and known external effects fail closed.
 */
class ApplicationOperationSafetyInspector
{
    private const FORBIDDEN_METHODS = [
        'delete', 'deletequietly', 'forcedelete', 'forcedeletequietly',
        'destroy', 'forcedestroy', 'truncate', 'drop', 'dropifexists',
        'restore', 'restorequietly', 'push', 'pushquietly',
        'savequietly', 'updatequietly', 'incrementquietly', 'decrementquietly', 'touchquietly',
        'dispatch', 'dispatchsync', 'dispatchafterresponse', 'notify',
        'charge', 'pay', 'refund', 'capture', 'void',
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen',
        'file_put_contents', 'unlink', 'rename', 'copy', 'move_uploaded_file',
        'putfile', 'putfileas', 'attach', 'sync', 'syncwithoutdetaching', 'detach',
    ];

    /**
     * Query-builder writes are not accepted through a model's magic proxy.
     * Use explicit model persistence APIs so observer effects can be inspected.
     */
    private const FORBIDDEN_QUERY_BUILDER_METHODS = [
        'insert', 'insertgetid', 'insertorignore', 'insertusing',
        'update', 'updateorinsert', 'upsert', 'increment', 'decrement',
    ];

    private const SAFE_GATE_METHODS = [
        'authorize', 'allows', 'denies', 'check', 'any', 'none', 'inspect',
    ];

    private const SAFE_FORM_REQUEST_METHODS = [
        'validated', 'safe',
    ];

    private const SAFE_FRAMEWORK_CLASSES = [
        'Illuminate\\Support\\Str',
        'Illuminate\\Support\\Arr',
        'Illuminate\\Support\\Carbon',
        'Illuminate\\Database\\Eloquent\\Model',
        'Illuminate\\Database\\Eloquent\\Builder',
        'Illuminate\\Database\\Eloquent\\Relations\\Relation',
        'Illuminate\\Database\\Eloquent\\Relations\\HasOneOrMany',
        'Illuminate\\Database\\Eloquent\\Relations\\BelongsTo',
        'Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany',
        'Illuminate\\Support\\Collection',
        'Illuminate\\Database\\Eloquent\\Collection',
        'Carbon\\Carbon',
        'DateTime',
        'DateTimeImmutable',
        'Throwable',
        'Exception',
        'RuntimeException',
        'LogicException',
        'InvalidArgumentException',
        'DomainException',
        'Error',
    ];

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $graph
     * @param array<int, array<string, mixed>> $sourceEvidence
     * @param array<string, array<string, mixed>> $models
     * @param array<int, array<string, mixed>> $observers
     * @return array{entrypoint: string, checked_methods: array<int, string>, warnings: array<int, string>}
     */
    public function assertExecutable(
        array $operation,
        array $graph,
        array $sourceEvidence,
        array $models,
        array $observers = [],
    ): array {
        $entrypoint = $operation['entrypoint'] ?? [];
        $class = is_array($entrypoint) ? ($entrypoint['class'] ?? null) : null;
        $method = is_array($entrypoint) ? ($entrypoint['method'] ?? null) : null;
        $evidenceId = is_array($entrypoint) ? ($entrypoint['evidence_id'] ?? null) : null;

        if (! is_string($class) || ! is_string($method) || ! is_string($evidenceId)) {
            throw new InvalidArgumentException('A domain operation has no verified PHP entry point.');
        }

        $symbols = (array) ($graph['symbols'] ?? []);
        $symbol = $symbols[$class] ?? null;
        $methodMetadata = is_array($symbol) ? ($symbol['methods'][$method] ?? null) : null;

        if (! is_array($symbol)
            || ! is_array($methodMetadata)
            || ! str_starts_with(str_replace('\\', '/', (string) ($symbol['file'] ?? '')), 'app/')) {
            throw new InvalidArgumentException("Domain operation {$operation['name']} no longer resolves to an application-owned method.");
        }

        $savedEvidence = [];
        foreach ($sourceEvidence as $evidence) {
            if (is_array($evidence) && is_string($evidence['id'] ?? null)) {
                $savedEvidence[$evidence['id']] = $evidence;
            }
        }

        $saved = $savedEvidence[$evidenceId] ?? null;
        if (! is_array($saved)
            || ($saved['symbol'] ?? null) !== $class.'::'.$method
            || ! is_string($saved['source_hash'] ?? null)
            || $saved['source_hash'] === ''
            || ! hash_equals($saved['source_hash'], (string) ($methodMetadata['source_hash'] ?? ''))) {
            throw new InvalidArgumentException("Domain operation {$operation['name']} was configured against different source code. Run demo-data:configure again.");
        }

        if (($methodMetadata['visibility'] ?? null) !== 'public'
            || (bool) ($methodMetadata['static'] ?? false)
            || (str_starts_with($method, '__') && $method !== '__invoke')) {
            throw new InvalidArgumentException("Domain operation {$operation['name']} must use a public, non-static application method.");
        }

        $checked = [];
        $visited = [];
        $this->inspectMethod($class.'::'.$method, $graph, $models, $observers, $checked, $visited, 0);

        if (isset($symbols[$class]['methods']['__construct'])) {
            $this->inspectMethod($class.'::__construct', $graph, $models, $observers, $checked, $visited, 0);
        }

        sort($checked);

        return [
            'entrypoint' => $class.'::'.$method,
            'checked_methods' => $checked,
            'warnings' => [],
        ];
    }

    /**
     * @param array<string, mixed> $graph
     * @param array<string, array<string, mixed>> $models
     * @param array<int, array<string, mixed>> $observers
     * @param array<int, string> $checked
     * @param array<string, bool> $visited
     */
    private function inspectMethod(
        string $symbol,
        array $graph,
        array $models,
        array $observers,
        array &$checked,
        array &$visited,
        int $depth,
    ): void {
        if (isset($visited[$symbol])) {
            return;
        }

        if ($depth > 12) {
            throw new InvalidArgumentException("The discovered call chain for {$symbol} is too deep to verify safely.");
        }

        $separator = strrpos($symbol, '::');
        if ($separator === false) {
            throw new InvalidArgumentException("The discovered call reference '{$symbol}' is invalid.");
        }

        $class = substr($symbol, 0, $separator);
        $method = substr($symbol, $separator + 2);
        $visited[$symbol] = true;
        $checked[] = $symbol;

        $symbols = (array) ($graph['symbols'] ?? []);
        $classMetadata = $symbols[$class] ?? null;
        $methodMetadata = is_array($classMetadata) ? ($classMetadata['methods'][$method] ?? null) : null;

        if (! is_array($methodMetadata)) {
            // Follow application-owned parent/trait methods before considering
            // framework fallbacks. Inherited custom code must be inspected too.
            $ancestorVisited = [];
            $inheritedSourceSymbol = $this->findApplicationMethodSymbol(
                $class,
                $method,
                $symbols,
                $ancestorVisited,
            );

            if ($inheritedSourceSymbol !== null && $inheritedSourceSymbol !== $symbol) {
                $this->inspectMethod(
                    $inheritedSourceSymbol,
                    $graph,
                    $models,
                    $observers,
                    $checked,
                    $visited,
                    $depth + 1,
                );

                return;
            }

            if ($this->isModelClass($class, $models) && $this->isSafeModelCall($class, $method)) {
                $this->inspectModelObservers($class, $method, $graph, $models, $observers, $checked, $visited, $depth + 1);

                return;
            }

            if ($this->isSafeFrameworkCall($class, $method)) {
                return;
            }

            throw new InvalidArgumentException("The call chain references {$symbol}, which has no source evidence or safe framework allowlist entry.");
        }

        foreach (($methodMetadata['calls'] ?? []) as $call) {
            if (! is_array($call)) {
                throw new InvalidArgumentException("The call graph for {$symbol} contains an invalid reference.");
            }

            $target = $call['to'] ?? null;
            $kind = $call['kind'] ?? null;
            $confidence = $call['confidence'] ?? null;

            if (! is_string($target) || $target === '' || $confidence === 'unresolved') {
                $relationshipCall = $this->verifiedRelationshipCall($call, $methodMetadata, $models);

                if ($relationshipCall !== null) {
                    if (($relationshipCall['writes'] ?? false) === true) {
                        $this->inspectModelObservers(
                            $relationshipCall['related_model'],
                            (string) ($call['method'] ?? ''),
                            $graph,
                            $models,
                            $observers,
                            $checked,
                            $visited,
                            $depth + 1,
                        );
                    }

                    continue;
                }

                $receiver = is_string($call['receiver'] ?? null) ? $call['receiver'] : 'unknown receiver';
                $methodName = is_string($call['method'] ?? null) ? $call['method'] : 'unknown method';
                $line = isset($call['line']) ? ' at line '.(int) $call['line'] : '';

                throw new InvalidArgumentException("The call chain for {$symbol} contains an unresolved dynamic call {$receiver}->{$methodName}(){$line}; automatic execution was blocked.");
            }

            if (($kind ?? null) === 'construction') {
                $targetClass = ltrim($target, '\\');

                if ($this->isForbiddenClass($targetClass)) {
                    throw new InvalidArgumentException("The call chain for {$symbol} constructs a blocked external dependency {$targetClass}.");
                }

                if (str_starts_with($targetClass, 'App\\')) {
                    if (! isset($symbols[$targetClass])) {
                        throw new InvalidArgumentException("The call chain for {$symbol} constructs application class {$targetClass} without source evidence.");
                    }

                    if (isset($symbols[$targetClass]['methods']['__construct'])) {
                        $this->inspectMethod($targetClass.'::__construct', $graph, $models, $observers, $checked, $visited, $depth + 1);
                    }

                    continue;
                }

                if (in_array($targetClass, self::SAFE_FRAMEWORK_CLASSES, true)) {
                    continue;
                }

                throw new InvalidArgumentException("The call chain for {$symbol} constructs unverified dependency {$targetClass}.");
            }

            $targetSeparator = strrpos($target, '::');
            if ($targetSeparator === false) {
                if ($this->isForbiddenFunction($target)) {
                    throw new InvalidArgumentException("The call chain for {$symbol} contains forbidden external function {$target}().");
                }

                if (! $this->isSafeFunction($target)) {
                    throw new InvalidArgumentException("The call chain for {$symbol} contains an unverified function {$target}().");
                }

                continue;
            }

            $targetClass = substr($target, 0, $targetSeparator);
            $targetMethod = substr($target, $targetSeparator + 2);

            if ($this->isForbiddenTarget($targetClass, $targetMethod)) {
                throw new InvalidArgumentException("The call chain for {$symbol} contains a blocked side effect {$target}().");
            }

            if ($this->isModelClass($targetClass, $models)) {
                $scopeSymbol = $this->resolveModelScopeSymbol($targetClass, $targetMethod, $models, $symbols);

                if ($scopeSymbol !== null) {
                    $this->inspectMethod($scopeSymbol, $graph, $models, $observers, $checked, $visited, $depth + 1);

                    continue;
                }
            }

            if (str_starts_with($targetClass, 'App\\')) {
                $hasApplicationOverride = isset($symbols[$targetClass]['methods'][$targetMethod]);

                if (! $hasApplicationOverride
                    && $this->isModelClass($targetClass, $models)
                    && $this->isSafeModelCall($targetClass, $targetMethod)) {
                    $this->inspectModelObservers($targetClass, $targetMethod, $graph, $models, $observers, $checked, $visited, $depth + 1);

                    continue;
                }

                if (! isset($symbols[$targetClass])) {
                    throw new InvalidArgumentException("The call chain for {$symbol} references application class {$targetClass} without source evidence.");
                }

                $this->inspectMethod($target, $graph, $models, $observers, $checked, $visited, $depth + 1);
                continue;
            }

            if ($this->isModelClass($targetClass, $models) && $this->isSafeModelCall($targetClass, $targetMethod)) {
                $this->inspectModelObservers($targetClass, $targetMethod, $graph, $models, $observers, $checked, $visited, $depth + 1);

                continue;
            }

            if ($this->isSafeFrameworkCall($targetClass, $targetMethod)) {
                continue;
            }

            if (($kind ?? null) === 'construction'
                && in_array(ltrim($targetClass, '\\'), self::SAFE_FRAMEWORK_CLASSES, true)) {
                continue;
            }

            throw new InvalidArgumentException("The call chain for {$symbol} reaches unverified dependency {$target}; add a safe application adapter or use an explicit DemoDataWorkflow.");
        }

        // Constructor dependencies are a distinct graph edge, not a source call.
        if ($method === '__construct') {
            foreach (($graph['edges'] ?? []) as $edge) {
                if (! is_array($edge)
                    || ($edge['from'] ?? null) !== $symbol
                    || ($edge['kind'] ?? null) !== 'constructor_injection'
                    || ! is_string($edge['to'] ?? null)) {
                    continue;
                }

                $dependency = $edge['to'];
                if (str_starts_with($dependency, 'App\\') && isset($symbols[$dependency])) {
                    if (isset($symbols[$dependency]['methods']['__construct'])) {
                        $this->inspectMethod($dependency.'::__construct', $graph, $models, $observers, $checked, $visited, $depth + 1);
                    }

                    continue;
                }

                if (in_array(ltrim($dependency, '\\'), self::SAFE_FRAMEWORK_CLASSES, true)) {
                    continue;
                }

                throw new InvalidArgumentException("Constructor {$symbol} depends on unverified class {$dependency}; automatic execution was blocked.");
            }
        }
    }

    /**
     * Include every conventionally discovered observer event invoked by a model
     * persistence call. This matters for derived inventory/audit records.
     *
     * @param array<string, mixed> $graph
     * @param array<string, array<string, mixed>> $models
     * @param array<int, array<string, mixed>> $observers
     * @param array<int, string> $checked
     * @param array<string, bool> $visited
     */
    private function inspectModelObservers(
        string $modelClass,
        string $method,
        array $graph,
        array $models,
        array $observers,
        array &$checked,
        array &$visited,
        int $depth,
    ): void {
        $method = strtolower($method);
        $events = match ($method) {
            'create', 'createmany', 'firstorcreate', 'forcecreate' => ['saving', 'creating', 'created', 'saved'],
            'save', 'update', 'increment', 'decrement' => ['saving', 'updating', 'updated', 'saved'],
            'updateorcreate' => ['saving', 'creating', 'created', 'saved', 'updating', 'updated'],
            default => [],
        };

        if ($events === []) {
            return;
        }

        foreach ($observers as $observer) {
            if (! is_array($observer)
                || ($observer['source_model'] ?? null) !== $modelClass
                || ! is_string($observer['observer_class'] ?? null)
                || ! is_array($observer['events'] ?? null)) {
                continue;
            }

            $observerClass = $observer['observer_class'];
            foreach (array_intersect($events, $observer['events']) as $event) {
                if (isset($graph['symbols'][$observerClass]['methods'][$event])) {
                    $this->inspectMethod(
                        $observerClass.'::'.$event,
                        $graph,
                        $models,
                        $observers,
                        $checked,
                        $visited,
                        $depth + 1,
                    );
                }
            }
        }
    }

    private function verifiedRelationshipCall(array $call, array $methodMetadata, array $models): ?array
    {
        $callMethod = strtolower((string) ($call['method'] ?? ''));

        if (! in_array($callMethod, [
            'create', 'createmany', 'firstorcreate', 'updateorcreate', 'save', 'savemany',
            'associate', 'dissociate', 'delete', 'get', 'first', 'exists', 'where', 'wherein',
        ], true)) {
            return null;
        }

        $receiver = $call['receiver'] ?? null;
        if (! is_string($receiver)
            || preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)((?:->[A-Za-z_][A-Za-z0-9_]*\(\))+)$/', $receiver, $matches) !== 1) {
            return null;
        }

        $rootVariable = $matches[1];
        preg_match_all('/->([A-Za-z_][A-Za-z0-9_]*)\(\)/', $matches[2], $relationMatches);
        $relationNames = $relationMatches[1] ?? [];
        if ($relationNames === []) {
            return null;
        }

        $rootType = null;
        foreach (($methodMetadata['parameters'] ?? []) as $parameter) {
            if (is_array($parameter)
                && ($parameter['name'] ?? null) === $rootVariable
                && is_string($parameter['type'] ?? null)) {
                $rootType = ltrim($parameter['type'], '?\\');
                break;
            }
        }

        if ($rootType === null) {
            $localTypes = $methodMetadata['local_variables'][$rootVariable] ?? [];
            if (is_array($localTypes) && count($localTypes) === 1 && is_string($localTypes[0])) {
                $rootType = $localTypes[0];
            }
        }

        if (! is_string($rootType) || ! isset($models[$rootType])) {
            return null;
        }

        $currentClass = $rootType;
        $finalRelationType = null;
        $finalRelatedModel = null;

        foreach ($relationNames as $relationName) {
            $relation = null;
            foreach (($models[$currentClass]['relationships'] ?? []) as $candidate) {
                if (is_array($candidate) && ($candidate['name'] ?? null) === $relationName) {
                    $relation = $candidate;
                    break;
                }
            }

            if (! is_array($relation)
                || ! is_string($relation['related_model'] ?? null)
                || ! isset($models[$relation['related_model']])) {
                return null;
            }

            $finalRelationType = $relation['type'] ?? null;
            $finalRelatedModel = $relation['related_model'];
            $currentClass = $finalRelatedModel;
        }

        if (in_array($callMethod, ['associate', 'dissociate'], true)) {
            return $finalRelationType === 'belongs_to'
                ? ['related_model' => $finalRelatedModel, 'writes' => false]
                : null;
        }

        // Relationship deletes are permitted only for parent-owned one-to-one
        // and one-to-many relations. Keep direct model deletes and many-to-many
        // deletes blocked by the global destructive-operation guard.
        if ($callMethod === 'delete') {
            return in_array($finalRelationType, ['has_one', 'has_many', 'morph_one', 'morph_many'], true)
                ? ['related_model' => $finalRelatedModel, 'writes' => true]
                : null;
        }

        if (in_array($callMethod, ['create', 'createmany', 'firstorcreate', 'updateorcreate', 'save', 'savemany'], true)) {
            return in_array($finalRelationType, ['has_one', 'has_many', 'morph_one', 'morph_many'], true)
                && is_string($finalRelatedModel)
                ? ['related_model' => $finalRelatedModel, 'writes' => true]
                : null;
        }

        return in_array($finalRelationType, ['belongs_to', 'has_one', 'has_many', 'belongs_to_many', 'morph_one', 'morph_many'], true)
            && in_array($callMethod, ['get', 'first', 'exists', 'where', 'wherein'], true)
            ? ['related_model' => $finalRelatedModel, 'writes' => false]
            : null;
    }

    private function isForbiddenClass(string $class): bool
    {
        $class = ltrim($class, '\\');

        if (preg_match('/(payment|gateway|mailer|sms|notification|webhook|httpclient|client)/i', class_basename($class)) === 1) {
            return true;
        }

        foreach ([
            'GuzzleHttp\\',
            'Stripe\\',
            'MercadoPago\\',
            'PayPal\\',
            'Square\\',
            'Symfony\\Component\\Mailer\\',
            'Illuminate\\Support\\Facades\\Http',
            'Illuminate\\Support\\Facades\\Mail',
            'Illuminate\\Support\\Facades\\Notification',
            'Illuminate\\Support\\Facades\\Queue',
        ] as $blockedPrefix) {
            if ($class === rtrim($blockedPrefix, '\\') || str_starts_with($class, $blockedPrefix)) {
                return true;
            }
        }

        return false;
    }

    private function isForbiddenTarget(string $class, string $method): bool
    {
        $method = strtolower($method);
        $class = ltrim($class, '\\');

        if (in_array($method, self::FORBIDDEN_METHODS, true)
            || in_array($method, ['send', 'put', 'post', 'patch', 'request'], true)
                && (str_contains($class, 'Http') || str_contains($class, 'Mail') || str_contains($class, 'Storage') || str_contains($class, 'Client'))) {
            return true;
        }

        foreach ([
            'Illuminate\\Support\\Facades\\Http',
            'Illuminate\\Support\\Facades\\Mail',
            'Illuminate\\Support\\Facades\\Notification',
            'Illuminate\\Support\\Facades\\Queue',
            'Illuminate\\Support\\Facades\\Bus',
            'Illuminate\\Support\\Facades\\Storage',
            'Illuminate\\Support\\Facades\\Process',
            'Illuminate\\Support\\Facades\\Artisan',
            'Illuminate\\Support\\Facades\\Broadcast',
            'Illuminate\\Support\\Facades\\Event',
            'Illuminate\\Contracts\\Queue\\ShouldQueue',
            'GuzzleHttp\\Client',
            'Stripe\\',
            'MercadoPago\\',
            'PayPal\\',
            'Square\\',
        ] as $blockedClass) {
            if ($class === $blockedClass || str_starts_with($class, $blockedClass)) {
                return true;
            }
        }

        if ($class === 'Illuminate\\Support\\Facades\\DB'
            && in_array($method, ['table', 'statement', 'unprepared', 'insert', 'update', 'delete', 'upsert'], true)) {
            return true;
        }

        if (preg_match('/(payment|gateway|mailer|sms|notification|webhook)/i', class_basename($class)) === 1) {
            return true;
        }

        return false;
    }

    private function isForbiddenFunction(string $function): bool
    {
        return in_array(strtolower($function), self::FORBIDDEN_METHODS, true)
            || in_array(strtolower($function), [
                'curl_init', 'curl_exec', 'curl_setopt', 'mail',
                'dispatch', 'dispatch_sync', 'event', 'request',
                'shell_exec', 'exec', 'system', 'passthru',
                'file_put_contents', 'unlink', 'rename', 'copy',
                'proc_open', 'popen',
            ], true);
    }

    private function isSafeFunction(string $function): bool
    {
        return in_array(strtolower($function), [
            'now', 'today', 'collect', 'filled', 'blank', 'optional',
            'config', 'trans', '__', 'array_merge', 'array_map',
            'array_filter', 'array_values', 'array_keys', 'count',
            'strtolower', 'strtoupper', 'trim', 'strlen', 'intval',
            'floatval', 'is_array', 'is_string', 'is_int', 'is_numeric',
            'in_array', 'round', 'max', 'min', 'abs',
            // Pure, deterministic PHP multibyte string helpers. Stateful
            // mbstring configuration and callback-based helpers stay excluded.
            'mb_strtolower', 'mb_strtoupper', 'mb_convert_case',
            'mb_strlen', 'mb_substr', 'mb_strpos', 'mb_stripos',
            'mb_strrpos', 'mb_strripos', 'mb_strstr', 'mb_stristr',
            'mb_strwidth', 'mb_strimwidth', 'mb_ord', 'mb_chr',
            'mb_scrub', 'mb_check_encoding', 'mb_detect_encoding',
            'mb_convert_encoding', 'mb_encode_numericentity',
            'mb_decode_numericentity', 'mb_encode_mimeheader',
            'redirect', 'back', 'to_route',
        ], true);
    }

    private function isSafeFrameworkCall(string $class, string $method): bool
    {
        $class = ltrim($class, '\\');
        $method = strtolower($method);

        if ($this->isSafeFormRequestCall($class, $method)) {
            return true;
        }

        if (in_array($class, [
            'Illuminate\\Support\\Facades\\Gate',
            'Illuminate\\Contracts\\Auth\\Access\\Gate',
            'Illuminate\\Auth\\Access\\Gate',
        ], true)) {
            return in_array($method, self::SAFE_GATE_METHODS, true);
        }

        if ($class === 'Illuminate\\Support\\Facades\\DB') {
            return $method === 'transaction';
        }

        if ($class === 'Illuminate\\Routing\\Redirector') {
            return in_array($method, ['route', 'to', 'back'], true);
        }

        if ($class === 'Illuminate\\Http\\RedirectResponse') {
            return in_array($method, ['with', 'withinput', 'witherrors'], true);
        }

        if ($class === 'Illuminate\\Support\\Facades\\Validator') {
            return in_array($method, ['make', 'validate'], true);
        }

        if ($class === 'Illuminate\\Support\\Facades\\Log') {
            return in_array($method, ['debug', 'info', 'notice', 'warning'], true);
        }

        if (in_array($class, self::SAFE_FRAMEWORK_CLASSES, true)) {
            return true;
        }

        if (str_starts_with($class, 'Illuminate\\Database\\Eloquent\\Relations\\')) {
            return in_array($method, [
                'create', 'createmany', 'save', 'savemany',
                'associate', 'dissociate', 'getresults', 'getrelated',
                'where', 'wherein', 'first', 'get', 'exists',
            ], true);
        }

        if (str_starts_with($class, 'Illuminate\\Support\\')) {
            return true;
        }

        return false;
    }

    /**
     * Trust only Laravel's own read-only FormRequest accessors when Reflection
     * proves the method is inherited unchanged from FormRequest itself.
     * Application overrides and custom request base classes remain source-inspected.
     */
    private function isSafeFormRequestCall(string $class, string $method): bool
    {
        $formRequestClass = 'Illuminate\\Foundation\\Http\\FormRequest';

        if (! in_array($method, self::SAFE_FORM_REQUEST_METHODS, true)
            || ! class_exists($formRequestClass)
            || ! class_exists($class)
            || ($class !== $formRequestClass && ! is_subclass_of($class, $formRequestClass))
            || ! method_exists($class, $method)) {
            return false;
        }

        $reflection = new ReflectionMethod($class, $method);

        if ($reflection->getDeclaringClass()->getName() !== $formRequestClass) {
            return false;
        }

        $frameworkFile = (new ReflectionClass($formRequestClass))->getFileName();
        $methodFile = $reflection->getFileName();

        return is_string($frameworkFile)
            && is_string($methodFile)
            && realpath($frameworkFile) !== false
            && realpath($frameworkFile) === realpath($methodFile);
    }

    private function isModelClass(string $class, array $models): bool
    {
        return isset($models[$class]);
    }

    /**
     * Resolve Laravel's dynamic local-scope dispatch to the actual application
     * method. The method is still inspected as ordinary application code.
     *
     * Supports both the legacy scopeFoo() convention and #[Scope] methods,
     * including inherited methods when their declaring source is in the graph.
     *
     * @param array<string, array<string, mixed>> $models
     * @param array<string, mixed> $symbols
     */
    private function resolveModelScopeSymbol(
        string $modelClass,
        string $scopeName,
        array $models,
        array $symbols,
    ): ?string {
        if (! isset($models[$modelClass])
            || ! class_exists($modelClass)
            || ! is_subclass_of($modelClass, Model::class)) {
            return null;
        }

        $scopeMethod = null;

        // Laravel 12+ attribute-based local scopes use the query method name
        // itself and mark it with Illuminate's Scope attribute.
        if (method_exists($modelClass, $scopeName)) {
            $candidate = new ReflectionMethod($modelClass, $scopeName);

            if ($candidate->getAttributes(Scope::class) !== []) {
                $scopeMethod = $candidate;
            }
        }

        // Older Laravel applications conventionally define scopeFilter() for
        // a dynamic filter() query. Never infer this from a name alone: require
        // a real, non-private reflected method and a matching AST symbol.
        if ($scopeMethod === null) {
            $legacyMethod = 'scope'.ucfirst($scopeName);

            if (method_exists($modelClass, $legacyMethod)) {
                $candidate = new ReflectionMethod($modelClass, $legacyMethod);

                if (! $candidate->isPrivate()) {
                    $scopeMethod = $candidate;
                }
            }
        }

        if ($scopeMethod === null) {
            return null;
        }

        $methodName = $scopeMethod->getName();
        $visited = [];
        $sourceSymbol = $this->findApplicationMethodSymbol(
            $scopeMethod->getDeclaringClass()->getName(),
            $methodName,
            $symbols,
            $visited,
        );

        if ($sourceSymbol === null) {
            $visited = [];
            $sourceSymbol = $this->findApplicationMethodSymbol(
                $modelClass,
                $methodName,
                $symbols,
                $visited,
            );
        }

        return $sourceSymbol;
    }

    /**
     * Locate a method in application source symbols, following discovered
     * traits and application parent classes. This covers scopes composed into
     * models without trusting framework or vendor implementations.
     *
     * @param array<string, mixed> $symbols
     * @param array<string, bool> $visited
     */
    private function findApplicationMethodSymbol(
        string $class,
        string $method,
        array $symbols,
        array &$visited,
    ): ?string {
        if (isset($visited[$class])) {
            return null;
        }

        $visited[$class] = true;
        $symbol = $symbols[$class] ?? null;

        if (! is_array($symbol)) {
            return null;
        }

        $sourceFile = str_replace('\\', '/', (string) ($symbol['file'] ?? ''));
        if (isset($symbol['methods'][$method]) && str_starts_with($sourceFile, 'app/')) {
            return $class.'::'.$method;
        }

        foreach (($symbol['traits'] ?? []) as $trait) {
            if (! is_string($trait)) {
                continue;
            }

            $found = $this->findApplicationMethodSymbol($trait, $method, $symbols, $visited);
            if ($found !== null) {
                return $found;
            }
        }

        $parent = $symbol['extends'] ?? null;
        if (is_string($parent)) {
            return $this->findApplicationMethodSymbol($parent, $method, $symbols, $visited);
        }

        return null;
    }

    /**
     * Resolve Eloquent APIs from the installed framework instead of maintaining
     * a per-method list for methods inherited by every application model.
     *
     * Application overrides and custom traits are not trusted here: their source
     * file is outside Laravel's Eloquent implementation directory and must be
     * inspected through the application source graph.
     */
    private function isSafeModelCall(string $modelClass, string $method): bool
    {
        $method = strtolower($method);

        if (in_array($method, self::FORBIDDEN_METHODS, true)) {
            return false;
        }

        if ($this->isFrameworkEloquentMethod($modelClass, $method)) {
            return true;
        }

        // Unknown dynamic methods (including application local scopes) are
        // not guessed. Only concrete methods whose source belongs to Laravel's
        // Eloquent or query-builder implementation are trusted.
        return false;
    }

    private function isFrameworkEloquentMethod(string $modelClass, string $method): bool
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return false;
        }

        // A concrete application method or custom trait must remain source-
        // inspected even when Laravel also exposes a method with the same name.
        if (method_exists($modelClass, $method)) {
            return $this->isLaravelEloquentImplementation(
                new ReflectionMethod($modelClass, $method),
            );
        }

        // Eloquent forwards some calls from models to its own Builder. Resolve
        // concrete Builder APIs the same way, without guessing unknown scopes.
        if (method_exists(EloquentBuilder::class, $method)) {
            return $this->isLaravelEloquentImplementation(
                new ReflectionMethod(EloquentBuilder::class, $method),
            );
        }

        // Remaining standard query methods are forwarded to the base query
        // builder. Resolve them from the installed framework instead of keeping
        // a growing list of names. Query-builder writes stay explicitly denied.
        if (method_exists(QueryBuilder::class, $method)) {
            if (in_array($method, self::FORBIDDEN_QUERY_BUILDER_METHODS, true)) {
                return false;
            }

            return $this->isLaravelQueryBuilderImplementation(
                new ReflectionMethod(QueryBuilder::class, $method),
            );
        }

        return false;
    }

    private function isLaravelEloquentImplementation(ReflectionMethod $method): bool
    {
        $modelFile = (new ReflectionClass(Model::class))->getFileName();

        if (! is_string($modelFile)) {
            return false;
        }

        // Eloquent uses framework traits shared from Illuminate/Database/Concerns,
        // so validate against the database component root, not only Eloquent/.
        return $this->isFrameworkImplementation($method, dirname(dirname($modelFile)));
    }

    private function isLaravelQueryBuilderImplementation(ReflectionMethod $method): bool
    {
        $queryBuilderFile = (new ReflectionClass(QueryBuilder::class))->getFileName();

        if (! is_string($queryBuilderFile)) {
            return false;
        }

        return $this->isFrameworkImplementation($method, dirname($queryBuilderFile));
    }

    private function isFrameworkImplementation(ReflectionMethod $method, string $frameworkDirectory): bool
    {
        $methodFile = $method->getFileName();

        if (! is_string($methodFile)) {
            return false;
        }

        $frameworkDirectory = realpath($frameworkDirectory);
        $implementationFile = realpath($methodFile);

        if ($frameworkDirectory === false || $implementationFile === false) {
            return false;
        }

        return str_starts_with(
            $implementationFile,
            rtrim($frameworkDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR,
        );
    }
}
