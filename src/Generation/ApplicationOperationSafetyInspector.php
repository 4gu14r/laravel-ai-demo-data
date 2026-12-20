<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use InvalidArgumentException;

/**
 * Verifies that a source-grounded operation remains executable in the current
 * application and that its statically visible call chain has no known external
 * or irreversible effects.
 *
 * This is intentionally fail-closed. Unsupported dynamic calls are not run.
 */
class ApplicationOperationSafetyInspector
{
    private const FORBIDDEN_METHODS = [
        'delete', 'deletequietly', 'forcedelete', 'truncate', 'drop', 'dropifexists',
        'dispatch', 'dispatchsync', 'dispatchafterresponse', 'notify',
        'charge', 'pay', 'refund', 'capture', 'authorize', 'void',
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen',
        'file_put_contents', 'unlink', 'rename', 'copy', 'move_uploaded_file',
        'putfile', 'putfileas', 'attach', 'sync', 'syncwithoutdetaching', 'detach',
    ];

    private const SAFE_ELOQUENT_STATIC_METHODS = [
        'query', 'newquery', 'newquerywithoutscopes', 'with', 'withcount',
        'where', 'orwhere', 'wherein', 'wherehas', 'orderBy', 'orderbydesc',
        'find', 'findorfail', 'first', 'firstorfail', 'firstwhere',
        'create', 'createmany', 'firstorcreate', 'updateorcreate',
    ];

    private const SAFE_ELOQUENT_INSTANCE_METHODS = [
        'save', 'update', 'fill', 'refresh', 'fresh', 'load', 'loadmissing',
        'setattribute', 'getattribute', 'getkey', 'getkeyname', 'gettable',
        'getconnection', 'getconnectionname', 'getmorphclass', 'relationloaded',
        'unsetrelation', 'setrelation', 'touch',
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
    ];

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $graph
     * @param array<int, array<string, mixed>> $sourceEvidence
     * @param array<string, array<string, mixed>> $models
     * @return array{entrypoint: string, checked_methods: array<int, string>, warnings: array<int, string>}
     */
    public function assertExecutable(array $operation, array $graph, array $sourceEvidence, array $models): array
    {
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
            || str_starts_with($method, '__')) {
            throw new InvalidArgumentException("Domain operation {$operation['name']} must use a public, non-static application method.");
        }

        $checked = [];
        $visited = [];
        $this->inspectMethod(
            $class.'::'.$method,
            $symbols,
            $models,
            $checked,
            $visited,
            0,
        );

        $constructor = $class.'::__construct';
        if (isset($symbols[$class]['methods']['__construct'])) {
            $this->inspectMethod($constructor, $symbols, $models, $checked, $visited, 0);
        }

        sort($checked);

        return [
            'entrypoint' => $class.'::'.$method,
            'checked_methods' => $checked,
            'warnings' => [],
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $symbols
     * @param array<string, array<string, mixed>> $models
     * @param array<int, string> $checked
     * @param array<string, bool> $visited
     */
    private function inspectMethod(
        string $symbol,
        array $symbols,
        array $models,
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

        $classMetadata = $symbols[$class] ?? null;
        $methodMetadata = is_array($classMetadata) ? ($classMetadata['methods'][$method] ?? null) : null;

        if (! is_array($methodMetadata)) {
            if ($this->isModelClass($class, $models) && $this->isSafeModelCall($method)) {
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
                throw new InvalidArgumentException("The call chain for {$symbol} contains an unresolved dynamic call; automatic execution was blocked.");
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

            if (str_starts_with($targetClass, 'App\\')) {
                if (! isset($symbols[$targetClass])) {
                    if ($this->isModelClass($targetClass, $models) && $this->isSafeModelCall($targetMethod)) {
                        continue;
                    }

                    throw new InvalidArgumentException("The call chain for {$symbol} references application class {$targetClass} without source evidence.");
                }

                $this->inspectMethod($target, $symbols, $models, $checked, $visited, $depth + 1);
                continue;
            }

            if ($this->isModelClass($targetClass, $models) && $this->isSafeModelCall($targetMethod)) {
                continue;
            }

            if ($this->isSafeFrameworkCall($targetClass, $targetMethod)) {
                continue;
            }

            if (($kind ?? null) === 'construction'
                && in_array($targetClass, self::SAFE_FRAMEWORK_CLASSES, true)) {
                continue;
            }

            throw new InvalidArgumentException("The call chain for {$symbol} reaches unverified dependency {$target}; add a safe application adapter or use an explicit DemoDataWorkflow.");
        }
    }

    private function isForbiddenTarget(string $class, string $method): bool
    {
        $method = strtolower($method);
        $class = ltrim($class, '\\');

        if (in_array($method, self::FORBIDDEN_METHODS, true)
            || in_array($method, ['send', 'put', 'post', 'patch', 'request'], true)
                && (str_contains($class, 'Http') || str_contains($class, 'Mail') || str_contains($class, 'Storage') || str_contains($class, 'Client'))) {
            // Database reads use get()/first()/find(), never a network get().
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

        if ($class === 'Illuminate\\Support\\Facades\\Event'
            && in_array($method, ['dispatch', 'dispatchuntil', 'listen'], true)) {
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
        ], true);
    }

    private function isSafeFrameworkCall(string $class, string $method): bool
    {
        $class = ltrim($class, '\\');
        $method = strtolower($method);

        if ($class === 'Illuminate\\Support\\Facades\\DB') {
            return $method === 'transaction';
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
                'attach', 'sync', 'syncwithoutdetaching',
                'associate', 'dissociate', 'getresults', 'getrelated',
                'where', 'wherein', 'first', 'get', 'exists',
            ], true);
        }

        if (str_starts_with($class, 'Illuminate\\Support\\')) {
            return true;
        }

        return false;
    }

    private function isModelClass(string $class, array $models): bool
    {
        return isset($models[$class]);
    }

    private function isSafeModelCall(string $method): bool
    {
        $method = strtolower($method);

        return in_array($method, self::SAFE_ELOQUENT_STATIC_METHODS, true)
            || in_array($method, self::SAFE_ELOQUENT_INSTANCE_METHODS, true);
    }
}
