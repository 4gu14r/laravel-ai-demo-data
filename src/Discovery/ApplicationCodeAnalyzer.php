<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Support\Facades\File;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Throwable;

/**
 * Builds a read-only, evidence-based symbol and call graph from application PHP.
 *
 * No application class is autoloaded or instantiated, and no method is executed.
 * The output contains structural metadata only; source text and literal values
 * are intentionally not returned.
 */
class ApplicationCodeAnalyzer
{
    private const SOURCE_DIRECTORIES = ['app', 'routes', 'bootstrap'];

    public function discover(?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $files = $this->sourceFiles($root);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $symbols = [];
        $edges = [];
        $warnings = [];
        $parsedFiles = [];

        foreach ($files as $file) {
            try {
                $source = File::get($file);
                $errorHandler = new Collecting();
                $nodes = $parser->parse($source, $errorHandler) ?? [];

                if ($errorHandler->hasErrors()) {
                    foreach ($errorHandler->getErrors() as $error) {
                        $warnings[] = $this->warning($root, $file, $error->getMessage(), $error->getStartLine());
                    }

                    continue;
                }

                $traverser = new NodeTraverser();
                $traverser->addVisitor(new NameResolver());
                $nodes = $traverser->traverse($nodes);
                $parsedFiles[] = $this->relativePath($root, $file);

                $finder = new NodeFinder();
                $classes = $finder->findInstanceOf($nodes, ClassLike::class);

                foreach ($classes as $classNode) {
                    if (! $classNode instanceof ClassLike
                        || ! property_exists($classNode, 'name')
                        || $classNode->name === null) {
                        continue;
                    }

                    $className = $this->resolvedClassLikeName($classNode, $this->namespaceForLine($nodes, $classNode->getStartLine()));

                    if ($className === null) {
                        continue;
                    }

                    $classMetadata = $this->inspectClass($classNode, $className, $root, $file, $finder, hash('sha256', $source));
                    $symbols[$className] = $classMetadata;

                    foreach ($classMetadata['dependencies'] as $dependency) {
                        $edges[] = [
                            'from' => $className.'::__construct',
                            'to' => $dependency,
                            'kind' => 'constructor_injection',
                            'line' => $classMetadata['line'],
                            'confidence' => 'high',
                        ];
                    }

                    foreach ($classMetadata['methods'] as $methodName => $method) {
                        foreach ($method['calls'] as $call) {
                            $edges[] = [
                                'from' => $className.'::'.$methodName,
                                ...$call,
                            ];
                        }
                    }
                }
            } catch (Throwable $exception) {
                $warnings[] = $this->warning($root, $file, $exception->getMessage());
            }
        }

        ksort($symbols);
        $edges = $this->normalizeEdges($edges);
        sort($parsedFiles);
        sort($warnings);

        return [
            'schema_version' => 1,
            // Local-only path used to read the already-discovered source files.
            // This value is never included in Gemini requests or generated profiles.
            'source_root' => $root,
            'source_directories' => self::SOURCE_DIRECTORIES,
            'scanned_files' => count($files),
            'parsed_files' => count($parsedFiles),
            'files' => $parsedFiles,
            'symbols' => $symbols,
            'edges' => $edges,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    private function inspectClass(
        ClassLike $class,
        string $className,
        string $root,
        string $file,
        NodeFinder $finder,
        string $sourceHash,
    ): array {
        $propertyTypes = [];
        $dependencies = [];

        foreach ($class->stmts ?? [] as $statement) {
            if ($statement instanceof Property) {
                foreach ($statement->props as $property) {
                    $propertyTypes[$property->name->toString()] = $this->classTypes($statement->type);
                    foreach ($propertyTypes[$property->name->toString()] as $type) {
                        $dependencies[$type] = true;
                    }
                }
            }
        }

        $methods = [];
        foreach ($class->stmts ?? [] as $statement) {
            if (! $statement instanceof ClassMethod) {
                continue;
            }

            $methodName = $statement->name->toString();
            $parameterTypes = [];
            $parameters = [];

            foreach ($statement->params as $parameter) {
                $parameterName = $parameter->var instanceof Node\Expr\Variable
                    && is_string($parameter->var->name)
                    ? $parameter->var->name
                    : 'unknown';

                $parameterType = $this->typeToString($parameter->type);
                $types = $this->classTypes($parameter->type);
                if ($parameterName !== 'unknown') {
                    $parameterTypes[$parameterName] = $types;
                }

                $parameters[] = [
                    'name' => $parameterName,
                    'type' => $parameterType,
                    'variadic' => $parameter->variadic,
                    'by_reference' => $parameter->byRef,
                    'has_default' => $parameter->default !== null,
                ];

                if ($methodName === '__construct') {
                    foreach ($types as $type) {
                        $dependencies[$type] = true;
                    }

                    if ($parameter->flags !== 0 && $parameterName !== 'unknown') {
                        $propertyTypes[$parameterName] = $types;
                    }
                }
            }

            $calls = [];
            $callTypes = $parameterTypes + $this->assignedVariableTypes($statement);
            if ($statement->stmts !== null) {
                foreach ([StaticCall::class, MethodCall::class, New_::class, FuncCall::class] as $callType) {
                    foreach ($finder->findInstanceOf($statement->stmts, $callType) as $callNode) {
                        $call = $this->describeCall($callNode, $className, $callTypes, $propertyTypes);
                        if ($call !== null) {
                            $calls[] = $call;
                        }
                    }
                }
            }

            $parameterArrayKeys = $this->parameterArrayKeys($statement, $parameters);

            $methods[$methodName] = [
                'source_hash' => $sourceHash,
                'visibility' => $statement->isPublic() ? 'public' : ($statement->isProtected() ? 'protected' : 'private'),
                'static' => $statement->isStatic(),
                'parameters' => array_map(static function (array $parameter) use ($parameterArrayKeys): array {
                    $parameter['array_keys'] = $parameterArrayKeys[$parameter['name']] ?? [];

                    return $parameter;
                }, $parameters),
                'return_type' => $this->typeToString($statement->returnType),
                'line' => $statement->getStartLine(),
                'end_line' => $statement->getEndLine(),
                'calls' => $this->normalizeEdges($calls),
            ];
        }

        $parent = null;
        $implements = [];
        if ($class instanceof Node\Stmt\Class_) {
            $parent = $this->nameToString($class->extends);
            $implements = array_values(array_filter(array_map(fn (Name $name): ?string => $this->nameToString($name), $class->implements)));
        } elseif ($class instanceof Node\Stmt\Interface_) {
            $implements = array_values(array_filter(array_map(fn (Name $name): ?string => $this->nameToString($name), $class->extends)));
        } elseif ($class instanceof Node\Stmt\Enum_) {
            $implements = array_values(array_filter(array_map(fn (Name $name): ?string => $this->nameToString($name), $class->implements)));
        }

        $traits = [];
        foreach ($class->stmts ?? [] as $statement) {
            if ($statement instanceof Node\Stmt\TraitUse) {
                foreach ($statement->traits as $trait) {
                    $traitName = $this->nameToString($trait);
                    if ($traitName !== null) {
                        $traits[] = $traitName;
                        $dependencies[$traitName] = true;
                    }
                }
            }
        }

        foreach ($implements as $interface) {
            $dependencies[$interface] = true;
        }
        if ($parent !== null) {
            $dependencies[$parent] = true;
        }

        ksort($methods);
        $dependencyList = array_keys($dependencies);
        sort($dependencyList);

        return [
            'kind' => match (true) {
                $class instanceof Node\Stmt\Interface_ => 'interface',
                $class instanceof Node\Stmt\Trait_ => 'trait',
                $class instanceof Node\Stmt\Enum_ => 'enum',
                default => 'class',
            },
            'file' => $this->relativePath($root, $file),
            'line' => $class->getStartLine(),
            'end_line' => $class->getEndLine(),
            'extends' => $parent,
            'implements' => $implements,
            'traits' => array_values(array_unique($traits)),
            'dependencies' => $dependencyList,
            'methods' => $methods,
        ];
    }

    /**
     * Infer simple local variables assigned directly from \`new Class\` or
     * \`Class::factory/query/create/firstOrCreate\` expressions.
     *
     * @return array<string, array<int, string>>
     */
    private function assignedVariableTypes(ClassMethod $method): array
    {
        if ($method->stmts === null) {
            return [];
        }

        $types = [];
        $finder = new NodeFinder();

        foreach ($finder->findInstanceOf($method->stmts, Assign::class) as $assignment) {
            if (! $assignment->var instanceof Node\Expr\Variable
                || ! is_string($assignment->var->name)) {
                continue;
            }

            $class = null;
            if ($assignment->expr instanceof New_) {
                $class = $this->nameToString($assignment->expr->class);
            } elseif ($assignment->expr instanceof StaticCall) {
                $class = $this->nameToString($assignment->expr->class);
            } elseif ($assignment->expr instanceof Node\Expr\MethodCall) {
                $class = $this->staticCallRootClass($assignment->expr);
            }

            if (is_string($class) && $class !== '' && ! in_array(strtolower($class), ['self', 'static', 'parent'], true)) {
                $types[$assignment->var->name] = [$class];
            }
        }

        return $types;
    }

    /**
     * Discover string-keyed array input reads for each method parameter.
     * Keys are structural evidence only; values and literals are never returned.
     *
     * @param array<int, array<string, mixed>> $parameters
     * @return array<string, array<int, string>>
     */
    private function parameterArrayKeys(ClassMethod $method, array $parameters): array
    {
        if ($method->stmts === null) {
            return [];
        }

        $arrayParameters = [];
        foreach ($parameters as $parameter) {
            if (($parameter['type'] ?? null) === 'array' && is_string($parameter['name'] ?? null)) {
                $arrayParameters[$parameter['name']] = [];
            }
        }

        if ($arrayParameters === []) {
            return [];
        }

        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($method->stmts, ArrayDimFetch::class) as $access) {
            if (! $access->var instanceof Node\Expr\Variable
                || ! is_string($access->var->name)
                || ! array_key_exists($access->var->name, $arrayParameters)
                || ! $access->dim instanceof String_) {
                continue;
            }

            $key = $access->dim->value;
            if ($key !== ''
                && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $key) === 1
                && ! preg_match('/(password|secret|token|credential|api[_-]?key|private[_-]?key|authorization)/i', $key)) {
                $arrayParameters[$access->var->name][$key] = true;
            }
        }

        foreach ($arrayParameters as $name => $keys) {
            $arrayParameters[$name] = array_keys($keys);
            sort($arrayParameters[$name]);
        }

        return $arrayParameters;
    }

    private function describeCall(
        Node $node,
        string $className,
        array $parameterTypes,
        array $propertyTypes,
    ): ?array {
        if ($node instanceof FuncCall) {
            $function = $this->nameToString($node->name);
            if ($function === null) {
                return [
                    'to' => null,
                    'kind' => 'function_call',
                    'line' => $node->getStartLine(),
                    'confidence' => 'unresolved',
                ];
            }

            return [
                'to' => $function,
                'method' => $function,
                'kind' => 'function_call',
                'line' => $node->getStartLine(),
                'confidence' => 'high',
            ];
        }

        if ($node instanceof New_) {
            $target = $this->nameToString($node->class);
            if ($target === null) {
                return null;
            }

            return [
                'to' => $target,
                'method' => '__construct',
                'kind' => 'construction',
                'line' => $node->getStartLine(),
                'confidence' => 'high',
            ];
        }

        if ($node instanceof StaticCall) {
            $targetClass = $this->nameToString($node->class);
            $method = $node->name instanceof Node\Identifier ? $node->name->toString() : null;

            if ($targetClass === null || $method === null) {
                return null;
            }

            $targetClass = match ($targetClass) {
                'self', 'static' => $className,
                default => $targetClass,
            };

            return [
                'to' => $targetClass.'::'.$method,
                'method' => $method,
                'receiver' => $targetClass,
                'kind' => 'static_call',
                'line' => $node->getStartLine(),
                'confidence' => 'high',
            ];
        }

        if ($node instanceof MethodCall) {
            $method = $node->name instanceof Node\Identifier ? $node->name->toString() : null;
            if ($method === null) {
                return null;
            }

            $targetTypes = $this->receiverTypes($node->var, $className, $parameterTypes, $propertyTypes);
            $target = count($targetTypes) === 1 ? $targetTypes[0].'::'.$method : null;

            return [
                'to' => $target,
                'method' => $method,
                'receiver' => $this->receiverDescription($node->var),
                'kind' => 'method_call',
                'line' => $node->getStartLine(),
                'confidence' => $target !== null ? 'high' : 'unresolved',
            ];
        }

        return null;
    }

    private function receiverTypes(Node $receiver, string $className, array $parameterTypes, array $propertyTypes): array
    {
        if ($receiver instanceof Node\Expr\Variable) {
            if ($receiver->name === 'this') {
                return [$className];
            }

            return is_string($receiver->name) ? ($parameterTypes[$receiver->name] ?? []) : [];
        }

        if ($receiver instanceof PropertyFetch && $receiver->var instanceof Node\Expr\Variable && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier) {
            return $propertyTypes[$receiver->name->toString()] ?? [];
        }

        if ($receiver instanceof New_) {
            $name = $this->nameToString($receiver->class);
            return $name !== null ? [$name] : [];
        }

        if ($receiver instanceof MethodCall) {
            $rootClass = $this->staticCallRootClass($receiver);

            return $rootClass !== null ? [$rootClass] : [];
        }

        return [];
    }

    private function staticCallRootClass(Node $expression): ?string
    {
        if ($expression instanceof StaticCall) {
            return $this->nameToString($expression->class);
        }

        if ($expression instanceof MethodCall) {
            return $this->staticCallRootClass($expression->var);
        }

        return null;
    }

    private function receiverDescription(Node $receiver): string
    {
        if ($receiver instanceof Node\Expr\Variable) {
            return is_string($receiver->name) ? '$'.$receiver->name : 'dynamic variable';
        }

        if ($receiver instanceof PropertyFetch
            && $receiver->var instanceof Node\Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier) {
            return '$this->'.$receiver->name->toString();
        }

        if ($receiver instanceof MethodCall && $receiver->name instanceof Node\Identifier) {
            return $this->receiverDescription($receiver->var).'->'.$receiver->name->toString().'()';
        }

        if ($receiver instanceof StaticCall && $receiver->name instanceof Node\Identifier) {
            return (string) $this->nameToString($receiver->class).'::'.$receiver->name->toString().'()';
        }

        return $receiver::class;
    }

    private function resolvedClassLikeName(ClassLike $class, string $namespace): ?string
    {
        $name = $class->getAttribute('namespacedName');

        if ($name instanceof Name) {
            return $name->toString();
        }

        if (is_string($name) && $name !== '') {
            return ltrim($name, '\\');
        }

        if (! property_exists($class, 'name') || $class->name === null) {
            return null;
        }

        return trim($namespace.'\\'.$class->name->toString(), '\\');
    }

    private function namespaceForLine(array $nodes, int $line): string
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_
                && $line >= $node->getStartLine()
                && $line <= $node->getEndLine()) {
                return $node->name?->toString() ?? '';
            }
        }

        return '';
    }

    private function nameToString(?Node $node): ?string
    {
        if ($node instanceof Name) {
            $resolved = $node->getAttribute('resolvedName');
            $name = $resolved instanceof Name ? $resolved->toString() : $node->toString();

            return in_array(strtolower($name), ['self', 'static', 'parent'], true)
                ? strtolower($name)
                : ltrim($name, '\\');
        }

        return null;
    }

    private function classTypes(?Node $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof Node\NullableType) {
            return $this->classTypes($type->type);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $types = [];
            foreach ($type->types as $part) {
                $types = array_merge($types, $this->classTypes($part));
            }

            return array_values(array_unique($types));
        }

        if ($type instanceof Name) {
            $name = $this->nameToString($type);
            return $name !== null && ! in_array(strtolower($name), ['self', 'static', 'parent'], true) ? [$name] : [];
        }

        return [];
    }

    private function typeToString(?Node $type): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof Node\NullableType) {
            return '?'.$this->typeToString($type->type);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $separator = $type instanceof Node\UnionType ? '|' : '&';

            return implode($separator, array_filter(array_map(fn (Node $part): ?string => $this->typeToString($part), $type->types)));
        }

        if ($type instanceof Name) {
            return $this->nameToString($type);
        }

        if ($type instanceof Node\Identifier) {
            return $type->toString();
        }

        return null;
    }

    private function sourceFiles(string $root): array
    {
        $files = [];

        foreach (self::SOURCE_DIRECTORIES as $directory) {
            $path = $root.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($path)) {
                continue;
            }

            foreach (File::allFiles($path) as $file) {
                if (strtolower($file->getExtension()) === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    private function relativePath(string $root, string $file): string
    {
        return ltrim(str_replace($root, '', $file), DIRECTORY_SEPARATOR);
    }

    private function warning(string $root, string $file, string $message, ?int $line = null): string
    {
        $location = $this->relativePath($root, $file).($line !== null ? ':'.$line : '');

        return $location.': '.$message;
    }

    private function normalizeEdges(array $edges): array
    {
        $unique = [];
        foreach ($edges as $edge) {
            $key = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $unique[$key] = $edge;
        }

        $edges = array_values($unique);
        usort($edges, static fn (array $a, array $b): int => [
            (string) ($a['from'] ?? ''),
            (string) ($a['to'] ?? ''),
            (string) ($a['kind'] ?? ''),
            (int) ($a['line'] ?? 0),
        ] <=> [
            (string) ($b['from'] ?? ''),
            (string) ($b['to'] ?? ''),
            (string) ($b['kind'] ?? ''),
            (int) ($b['line'] ?? 0),
        ]);

        return $edges;
    }
}
.$receiver->name : 'dynamic variable';
        }

        if ($receiver instanceof PropertyFetch && $receiver->var instanceof Node\Expr\Variable && $receiver->var->name === 'this' && $receiver->name instanceof Node\Identifier) {
            return '$this->'.$receiver->name->toString();
        }

        if ($receiver instanceof MethodCall && $receiver->name instanceof Node\Identifier) {
            return $this->receiverDescription($receiver->var).'->'.$receiver->name->toString().'()';
        }

        if ($receiver instanceof StaticCall && $receiver->name instanceof Node\Identifier) {
            return (string) $this->nameToString($receiver->class).'::'.$receiver->name->toString().'()';
        }

        return $receiver::class;
    }

    private function resolvedClassLikeName(ClassLike $class, string $namespace): ?string
    {
        $name = $class->getAttribute('namespacedName');

        if ($name instanceof Name) {
            return $name->toString();
        }

        if (is_string($name) && $name !== '') {
            return ltrim($name, '\\');
        }

        if (! property_exists($class, 'name') || $class->name === null) {
            return null;
        }

        return trim($namespace.'\\'.$class->name->toString(), '\\');
    }

    private function namespaceForLine(array $nodes, int $line): string
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node\Stmt\Namespace_
                && $line >= $node->getStartLine()
                && $line <= $node->getEndLine()) {
                return $node->name?->toString() ?? '';
            }
        }

        return '';
    }

    private function nameToString(?Node $node): ?string
    {
        if ($node instanceof Name) {
            $resolved = $node->getAttribute('resolvedName');
            $name = $resolved instanceof Name ? $resolved->toString() : $node->toString();

            return in_array(strtolower($name), ['self', 'static', 'parent'], true)
                ? strtolower($name)
                : ltrim($name, '\\');
        }

        return null;
    }

    private function classTypes(?Node $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof Node\NullableType) {
            return $this->classTypes($type->type);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $types = [];
            foreach ($type->types as $part) {
                $types = array_merge($types, $this->classTypes($part));
            }

            return array_values(array_unique($types));
        }

        if ($type instanceof Name) {
            $name = $this->nameToString($type);
            return $name !== null && ! in_array(strtolower($name), ['self', 'static', 'parent'], true) ? [$name] : [];
        }

        return [];
    }

    private function typeToString(?Node $type): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($type instanceof Node\NullableType) {
            return '?'.$this->typeToString($type->type);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $separator = $type instanceof Node\UnionType ? '|' : '&';

            return implode($separator, array_filter(array_map(fn (Node $part): ?string => $this->typeToString($part), $type->types)));
        }

        if ($type instanceof Name) {
            return $this->nameToString($type);
        }

        if ($type instanceof Node\Identifier) {
            return $type->toString();
        }

        return null;
    }

    private function sourceFiles(string $root): array
    {
        $files = [];

        foreach (self::SOURCE_DIRECTORIES as $directory) {
            $path = $root.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($path)) {
                continue;
            }

            foreach (File::allFiles($path) as $file) {
                if (strtolower($file->getExtension()) === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    private function relativePath(string $root, string $file): string
    {
        return ltrim(str_replace($root, '', $file), DIRECTORY_SEPARATOR);
    }

    private function warning(string $root, string $file, string $message, ?int $line = null): string
    {
        $location = $this->relativePath($root, $file).($line !== null ? ':'.$line : '');

        return $location.': '.$message;
    }

    private function normalizeEdges(array $edges): array
    {
        $unique = [];
        foreach ($edges as $edge) {
            $key = json_encode($edge, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $unique[$key] = $edge;
        }

        $edges = array_values($unique);
        usort($edges, static fn (array $a, array $b): int => [
            (string) ($a['from'] ?? ''),
            (string) ($a['to'] ?? ''),
            (string) ($a['kind'] ?? ''),
            (int) ($a['line'] ?? 0),
        ] <=> [
            (string) ($b['from'] ?? ''),
            (string) ($b['to'] ?? ''),
            (string) ($b['kind'] ?? ''),
            (int) ($b['line'] ?? 0),
        ]);

        return $edges;
    }
}
