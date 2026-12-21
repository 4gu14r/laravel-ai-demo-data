<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\File;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Stmt\ClassConst;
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
use Symfony\Component\Finder\Finder;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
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
    private const SOURCE_DIRECTORIES = ['app', 'routes', 'bootstrap', 'database', 'tests', 'config'];

    private const MAX_SOURCE_FILES = 2500;
    private const MAX_SOURCE_FILE_BYTES = 524288;
    private const MAX_TOTAL_SOURCE_BYTES = 31457280;
    private const MAX_SCAN_SECONDS = 12;
    private const SAFE_LITERAL_CONSTANT_PATTERN = '/(?:_CATEGORIES|_CATEGORY_NAMES|_STATUSES|_STATUS|_TYPES|_TYPE|_ROLES|_ROLE|_KINDS|_KIND|_MODES|_MODE|_VALUES|_DIRECTIONS|_STATES|_CONVERSIONS|_INDUSTRIES|_SECTORS|_DEPARTMENTS|_SEGMENTS|_BUSINESS_TYPES|_PRODUCT_TYPES|_SERVICE_TYPES|_TAXONOMIES|_CATALOGS|_BRANDS|_UNITS)$/i';
    private const SENSITIVE_LITERAL_CONSTANT_PATTERN = '/(?:PASSWORD|SECRET|TOKEN|CREDENTIAL|API|PRIVATE|EMAIL|PHONE|ADDRESS|CUSTOMER|USER|PERSON|WEBHOOK|PAYMENT|CARD|BANK|ACCOUNT|KEY)/i';

    public function discover(?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $files = $this->sourceFiles($root);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $symbols = [];
        $edges = [];
        $warnings = [];
        $parsedFiles = [];
        $parsedClasses = [];
        $applicationClassHierarchy = [];
        $deadline = microtime(true) + self::MAX_SCAN_SECONDS;
        $scanBudgetExceeded = false;

        // Parse every application file before analyzing calls. This gives the
        // return-type resolver source-only inheritance metadata without loading
        // or instantiating application classes.
        foreach ($files as $file) {
            if (microtime(true) >= $deadline) {
                $scanBudgetExceeded = true;
                $warnings[] = 'Static PHP analysis reached its 12-second processing limit. Remaining files and methods were not inspected.';
                break;
            }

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

                    $applicationClassHierarchy[$className] = $this->classHierarchyMetadata($classNode);
                    $parsedClasses[] = [
                        'class' => $classNode,
                        'class_name' => $className,
                        'file' => $file,
                        'finder' => $finder,
                        'source_hash' => hash('sha256', $source),
                    ];
                }
            } catch (Throwable $exception) {
                $warnings[] = $this->warning($root, $file, $exception->getMessage());
            }
        }

        foreach ($parsedClasses as $parsedClass) {
            if (microtime(true) >= $deadline) {
                $scanBudgetExceeded = true;
                $warnings[] = 'Static PHP analysis reached its 12-second processing limit while building the call graph. The graph may be incomplete.';
                break;
            }

            /** @var ClassLike $classNode */
            $classNode = $parsedClass['class'];
            $className = $parsedClass['class_name'];
            $file = $parsedClass['file'];
            /** @var NodeFinder $finder */
            $finder = $parsedClass['finder'];

            $classMetadata = $this->inspectClass(
                $classNode,
                $className,
                $root,
                $file,
                $finder,
                $parsedClass['source_hash'],
                $applicationClassHierarchy,
            );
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
            'scan_truncated' => $scanBudgetExceeded,
            'files' => $parsedFiles,
            'symbols' => $symbols,
            'edges' => $edges,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * @return array{parent: ?string, traits: array<int, string>, methods: array<int, string>}
     */
    private function classHierarchyMetadata(ClassLike $class): array
    {
        $parent = $class instanceof Node\Stmt\Class_
            ? $this->nameToString($class->extends)
            : null;
        $traits = [];
        $methods = [];

        foreach ($class->stmts ?? [] as $statement) {
            if ($statement instanceof ClassMethod) {
                $methods[] = $statement->name->toString();
                continue;
            }

            if (! $statement instanceof Node\Stmt\TraitUse) {
                continue;
            }

            foreach ($statement->traits as $trait) {
                $traitName = $this->nameToString($trait);
                if ($traitName !== null) {
                    $traits[] = $traitName;
                }
            }
        }

        return [
            'parent' => $parent,
            'traits' => array_values(array_unique($traits)),
            'methods' => array_values(array_unique($methods)),
        ];
    }

    private function inspectClass(
        ClassLike $class,
        string $className,
        string $root,
        string $file,
        NodeFinder $finder,
        string $sourceHash,
        array $applicationClassHierarchy,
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
            $localVariables = $this->assignedVariableTypes($statement);
            $callTypes = $parameterTypes + $localVariables;
            if ($statement->stmts !== null) {
                foreach ([StaticCall::class, MethodCall::class, New_::class, FuncCall::class] as $callType) {
                    foreach ($finder->findInstanceOf($statement->stmts, $callType) as $callNode) {
                        $call = $this->describeCall($callNode, $className, $callTypes, $propertyTypes, $applicationClassHierarchy);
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
                'local_variables' => $localVariables,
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
        $literalConstants = $this->safeLiteralConstants($class);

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
            'literal_constants' => $literalConstants,
            'methods' => $methods,
        ];
    }

    /**
     * Extract short static arrays of business-like literal values from named
     * constants. This can expose domain values used by guards without sending
     * arbitrary application string literals to Gemini.
     *
     * @return array<string, array<int, string>>
     */
    private function safeLiteralConstants(ClassLike $class): array
    {
        $constants = [];

        foreach ($class->stmts ?? [] as $statement) {
            if (! $statement instanceof ClassConst) {
                continue;
            }

            foreach ($statement->consts as $constant) {
                $name = $constant->name->toString();
                if (preg_match(self::SAFE_LITERAL_CONSTANT_PATTERN, $name) !== 1
                    || preg_match(self::SENSITIVE_LITERAL_CONSTANT_PATTERN, $name) === 1
                    || ! $constant->value instanceof Array_) {
                    continue;
                }

                $values = [];
                $valid = true;
                foreach ($constant->value->items as $item) {
                    if ($item === null || ! $item->value instanceof String_) {
                        $valid = false;
                        break;
                    }

                    $value = trim($item->value->value);
                    if ($value === ''
                        || mb_strlen($value) > 80
                        || preg_match('/(?:https?:\\/\\/|mailto:|@|-----BEGIN|^[0-9]{7,}$|[A-Za-z0-9+\\/]{48,})/i', $value) === 1) {
                        $valid = false;
                        break;
                    }

                    $values[] = $value;
                }

                if ($valid && $values !== [] && count($values) <= 50) {
                    $constants[$name] = array_values(array_unique($values));
                }
            }
        }

        ksort($constants);

        return $constants;
    }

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
        array $applicationClassHierarchy,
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

            $targetTypes = $this->receiverTypes($node->var, $className, $parameterTypes, $propertyTypes, $applicationClassHierarchy);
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

    private function receiverTypes(Node $receiver, string $className, array $parameterTypes, array $propertyTypes, array $applicationClassHierarchy): array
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

        if ($receiver instanceof FuncCall) {
            $function = $this->nameToString($receiver->name);

            return $function !== null ? $this->functionReturnTypes($function, $receiver) : [];
        }

        if ($receiver instanceof StaticCall) {
            $class = $this->nameToString($receiver->class);
            $method = $receiver->name instanceof Node\Identifier ? $receiver->name->toString() : null;

            if ($class === null) {
                return [];
            }

            $returnTypes = $method !== null
                ? $this->frameworkMethodReturnTypes($class, $method, $applicationClassHierarchy)
                : [];

            return $returnTypes !== [] ? $returnTypes : [$class];
        }

        if ($receiver instanceof MethodCall) {
            $method = $receiver->name instanceof Node\Identifier ? $receiver->name->toString() : null;
            $receiverTypes = $this->receiverTypes($receiver->var, $className, $parameterTypes, $propertyTypes, $applicationClassHierarchy);
            $returnTypes = [];

            if ($method !== null) {
                foreach ($receiverTypes as $receiverType) {
                    $returnTypes = array_merge(
                        $returnTypes,
                        $this->frameworkMethodReturnTypes($receiverType, $method, $applicationClassHierarchy),
                    );
                }
            }

            if ($returnTypes !== []) {
                return array_values(array_unique($returnTypes));
            }

            // Preserve the analyzer's existing conservative root-class inference
            // for application/Eloquent fluent calls whose return type is not mapped.
            $rootClass = $this->staticCallRootClass($receiver);

            return $rootClass !== null ? [$rootClass] : [];
        }

        return [];
    }

    /**
     * Infer return types only for explicitly recognized Laravel redirect helpers.
     * Other functions remain unresolved as receivers and therefore fail closed.
     *
     * @return array<int, string>
     */
    private function functionReturnTypes(string $function, FuncCall $call): array
    {
        return match (strtolower(ltrim($function, '\\'))) {
            'redirect' => $call->args === []
                ? ['Illuminate\Routing\Redirector']
                : ['Illuminate\Http\RedirectResponse'],
            'back', 'to_route' => ['Illuminate\Http\RedirectResponse'],
            default => [],
        };
    }

    /**
     * Return types for the small, explicit set of Laravel redirect methods
     * needed to follow a fluent redirect response without guessing.
     *
     * @return array<int, string>
     */
    private function frameworkMethodReturnTypes(
        string $class,
        string $method,
        array $applicationClassHierarchy,
    ): array {
        $class = ltrim($class, '\\');
        $call = strtolower($class.'::'.$method);

        $redirectTypes = match ($call) {
            'illuminate\routing\redirector::route',
            'illuminate\routing\redirector::to',
            'illuminate\routing\redirector::back' => ['Illuminate\Http\RedirectResponse'],
            'illuminate\http\redirectresponse::with',
            'illuminate\http\redirectresponse::withinput',
            'illuminate\http\redirectresponse::witherrors' => ['Illuminate\Http\RedirectResponse'],
            default => [],
        };

        if ($redirectTypes !== []) {
            return $redirectTypes;
        }

        if ($this->isApplicationEloquentModel($class, $applicationClassHierarchy)) {
            if ($this->hasApplicationMethod($class, $method, $applicationClassHierarchy)) {
                return [];
            }

            $returnTypes = $this->reflectedFrameworkReturnTypes(Model::class, $method, EloquentBuilder::class);
            if ($returnTypes !== []) {
                return $returnTypes;
            }

            // Eloquent forwards unknown static model methods to its Builder.
            $returnTypes = $this->reflectedFrameworkReturnTypes(
                EloquentBuilder::class,
                $method,
                EloquentBuilder::class,
            );
            if ($returnTypes !== []) {
                return $returnTypes;
            }

            return $this->reflectedFrameworkReturnTypes(
                QueryBuilder::class,
                $method,
                EloquentBuilder::class,
            );
        }

        if ($class === EloquentBuilder::class) {
            $returnTypes = $this->reflectedFrameworkReturnTypes(
                EloquentBuilder::class,
                $method,
                EloquentBuilder::class,
            );

            return $returnTypes !== []
                ? $returnTypes
                : $this->reflectedFrameworkReturnTypes(QueryBuilder::class, $method, EloquentBuilder::class);
        }

        if ($class === QueryBuilder::class) {
            return $this->reflectedFrameworkReturnTypes(QueryBuilder::class, $method, QueryBuilder::class);
        }

        if ($class === EloquentCollection::class) {
            return $this->reflectedFrameworkReturnTypes(
                EloquentCollection::class,
                $method,
                EloquentCollection::class,
            );
        }

        if ($class === SupportCollection::class) {
            return $this->reflectedFrameworkReturnTypes(
                SupportCollection::class,
                $method,
                SupportCollection::class,
            );
        }

        return [];
    }

    /**
     * Read Eloquent inheritance from parsed application source. This avoids
     * autoloading application classes while still identifying model receivers.
     *
     * @param array<string, array{parent: ?string, traits: array<int, string>, methods: array<int, string>}> $hierarchy
     */
    private function isApplicationEloquentModel(string $class, array $hierarchy): bool
    {
        $visited = [];

        while (isset($hierarchy[$class]) && ! isset($visited[$class])) {
            $visited[$class] = true;
            $parent = $hierarchy[$class]['parent'] ?? null;

            if ($parent === Model::class) {
                return true;
            }

            if (! is_string($parent)) {
                return false;
            }

            $class = $parent;
        }

        return false;
    }

    /**
     * Custom application methods and trait methods take precedence over
     * framework proxy inference and must retain source-based inspection.
     *
     * @param array<string, array{parent: ?string, traits: array<int, string>, methods: array<int, string>}> $hierarchy
     * @param array<string, bool> $visited
     */
    private function hasApplicationMethod(
        string $class,
        string $method,
        array $hierarchy,
        array &$visited = [],
    ): bool {
        if (isset($visited[$class]) || ! isset($hierarchy[$class])) {
            return false;
        }

        $visited[$class] = true;
        $metadata = $hierarchy[$class];

        if (in_array($method, $metadata['methods'] ?? [], true)) {
            return true;
        }

        foreach (($metadata['traits'] ?? []) as $trait) {
            if ($this->hasApplicationMethod($trait, $method, $hierarchy, $visited)) {
                return true;
            }
        }

        $parent = $metadata['parent'] ?? null;

        return is_string($parent)
            && $this->hasApplicationMethod($parent, $method, $hierarchy, $visited);
    }

    /**
     * Infer a return type from a concrete method implemented by Laravel.
     * static preserves the framework receiver (for example, Eloquent
     * Collection::filter remains an Eloquent collection).
     *
     * @return array<int, string>
     */
    private function reflectedFrameworkReturnTypes(
        string $frameworkClass,
        string $method,
        string $runtimeClass,
    ): array {
        if (! method_exists($frameworkClass, $method)) {
            return [];
        }

        $reflection = new ReflectionMethod($frameworkClass, $method);
        $returnType = $reflection->getReturnType();
        $types = $returnType instanceof ReflectionUnionType
            ? $returnType->getTypes()
            : ($returnType !== null ? [$returnType] : []);
        $resolved = [];

        foreach ($types as $type) {
            if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }

            $name = $type->getName();
            if ($name === 'static' || $name === '$this') {
                $resolved[] = $runtimeClass;
                continue;
            }

            if ($name === 'self') {
                $resolved[] = $reflection->getDeclaringClass()->getName();
                continue;
            }

            $resolved[] = ltrim($name, '\\');
        }

        if ($resolved !== []) {
            return array_values(array_unique($resolved));
        }

        // Laravel documents several framework return types, including generic
        // Eloquent collections, in PHPDoc where native PHP return types are not
        // available. Resolve only the declared outer class; never infer from
        // method names or execute the framework method.
        $docComment = $reflection->getDocComment();
        if (is_string($docComment)
            && preg_match('/@return\\s+([^\\s*]+)/', $docComment, $matches) === 1) {
            $declaredTypes = explode('|', preg_replace('/<.*$/', '', $matches[1]) ?? $matches[1]);

            foreach ($declaredTypes as $declaredType) {
                $declaredType = trim($declaredType, " \t\n\r\0\x0B?");
                if ($declaredType === '' || in_array($declaredType, ['mixed', 'null'], true)) {
                    continue;
                }

                if (in_array($declaredType, ['static', '$this'], true)) {
                    $resolved[] = $runtimeClass;
                    continue;
                }

                if ($declaredType === 'self') {
                    $resolved[] = $reflection->getDeclaringClass()->getName();
                    continue;
                }

                if ($declaredType[0] !== '\\'
                    && ! str_contains($declaredType, '\\')
                    && ! in_array($declaredType, ['array', 'bool', 'boolean', 'int', 'float', 'string', 'void', 'never', 'iterable', 'callable', 'object'], true)) {
                    $declaredType = $reflection->getDeclaringClass()->getNamespaceName().'\\\\'.$declaredType;
                }

                if ($declaredType !== '') {
                    $resolved[] = ltrim($declaredType, '\\');
                }
            }
        }

        return array_values(array_unique($resolved));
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
        $selected = [];
        $totalBytes = 0;

        foreach (self::SOURCE_DIRECTORIES as $directory) {
            $path = $root.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($path)) {
                continue;
            }

            $finder = (new Finder())
                ->files()
                ->name('/\\.php$/i')
                ->ignoreVCS(true)
                ->sortByName()
                ->in($path);

            foreach ($finder as $file) {
                $filePath = $file->getPathname();
                if (is_link($filePath)) {
                    continue;
                }

                $size = $file->getSize();
                if ($size < 1 || $size > self::MAX_SOURCE_FILE_BYTES) {
                    continue;
                }

                if (count($selected) >= self::MAX_SOURCE_FILES
                    || $totalBytes + $size > self::MAX_TOTAL_SOURCE_BYTES) {
                    break 2;
                }

                $selected[] = $filePath;
                $totalBytes += $size;
            }
        }

        sort($selected);

        return $selected;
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
