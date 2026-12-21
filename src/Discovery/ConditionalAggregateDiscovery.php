<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Support\Facades\File;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Throw_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Throwable;

/**
 * Finds narrowly supported conditional aggregate creation patterns.
 *
 * The scanner parses application PHP files but never executes them. It only
 * accepts a typed parent-model parameter, a verified Eloquent has-one/many
 * relation create call, a false predicate guard, and a predicate chain that
 * resolves to one related-model field and one literal string-array constant.
 */
class ConditionalAggregateDiscovery
{
    private const MAX_FILES = 1000;

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<string, array<string, mixed>>
     */
    public function discover(array $models, ?string $applicationRoot = null): array
    {
        $root = rtrim($applicationRoot ?? base_path(), DIRECTORY_SEPARATOR);
        $directory = $root.DIRECTORY_SEPARATOR.'app';

        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        foreach (File::allFiles($directory) as $file) {
            if (strtolower($file->getExtension()) !== 'php' || is_link($file->getPathname())) {
                continue;
            }

            $files[] = $file->getPathname();
            if (count($files) >= self::MAX_FILES) {
                break;
            }
        }
        sort($files);

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $classes = [];
        $classFiles = [];

        foreach ($files as $path) {
            try {
                $nodes = $parser->parse(File::get($path)) ?? [];
                $traverser = new NodeTraverser();
                $traverser->addVisitor(new NameResolver());
                $nodes = $traverser->traverse($nodes);
            } catch (Throwable) {
                continue;
            }

            foreach ((new NodeFinder())->findInstanceOf($nodes, ClassLike::class) as $classNode) {
                $className = $classNode->getAttribute('namespacedName');
                if (! $className instanceof Node\Name) {
                    continue;
                }

                $name = $className->toString();
                $classes[$name] = $classNode;
                $classFiles[$name] = $path;
            }
        }

        $result = [];

        foreach ($classes as $consumerClass => $consumerNode) {
            foreach ($consumerNode->getMethods() as $method) {
                $typedParameters = $this->typedParameters($method);

                foreach ($this->relationshipCreateCalls($method) as $call) {
                    $parentClass = $typedParameters[$call['parent']] ?? null;
                    if (! is_string($parentClass) || ! isset($models[$parentClass])) {
                        continue;
                    }

                    $relationship = $this->findParentRelationship(
                        $models[$parentClass],
                        $call['relationship'],
                        $call['method'],
                    );
                    if ($relationship === null) {
                        continue;
                    }

                    $predicate = $this->falseGuard($method, $call['parent'], $call['line']);
                    if ($predicate === null || ! isset($classes[$parentClass])) {
                        continue;
                    }

                    $condition = $this->resolvePredicate(
                        $parentClass,
                        $predicate,
                        $models,
                        $classes[$parentClass],
                    );
                    if ($condition === null) {
                        continue;
                    }

                    $key = $parentClass.'::'.$call['relationship'];
                    $result[$key] = [
                        'parent_model' => $parentClass,
                        'relationship' => $call['relationship'],
                        'child_model' => $relationship['related_model'],
                        'guard' => [
                            'class' => $consumerClass,
                            'method' => $method->name->toString(),
                            'predicate' => $predicate,
                            'applies_when' => true,
                        ],
                        'condition' => $condition,
                        'source_file' => str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($classFiles[$consumerClass], strlen($root)), DIRECTORY_SEPARATOR)),
                    ];
                }
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function typedParameters(ClassMethod $method): array
    {
        $types = [];

        foreach ($method->params as $parameter) {
            if (! $parameter->var instanceof Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            $type = $this->resolvedType($parameter->type);
            if ($type !== null) {
                $types[$parameter->var->name] = $type;
            }
        }

        return $types;
    }

    /**
     * @return array<int, array{relationship: string, parent: string, method: string, line: int}>
     */
    private function relationshipCreateCalls(ClassMethod $method): array
    {
        if ($method->stmts === null) {
            return [];
        }

        $result = [];

        foreach ((new NodeFinder())->findInstanceOf($method->stmts, MethodCall::class) as $call) {
            $childMethod = $this->methodName($call);
            if (! in_array($childMethod, ['create', 'createMany'], true) || ! $call->var instanceof MethodCall) {
                continue;
            }

            $relationCall = $call->var;
            if (! $relationCall->var instanceof Variable || ! is_string($relationCall->var->name)) {
                continue;
            }

            $relationship = $this->methodName($relationCall);
            if ($relationship === null) {
                continue;
            }

            $result[] = [
                'relationship' => $relationship,
                'parent' => $relationCall->var->name,
                'method' => $childMethod,
                'line' => $call->getStartLine(),
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array<string, mixed>|null
     */
    private function findParentRelationship(array $metadata, string $name, string $method): ?array
    {
        if (! in_array($method, ['create', 'createMany'], true)) {
            return null;
        }

        foreach ((array) ($metadata['relationships'] ?? []) as $relationship) {
            if (is_array($relationship)
                && ($relationship['name'] ?? null) === $name
                && in_array($relationship['type'] ?? null, ['has_one', 'has_many'], true)
                && is_string($relationship['related_model'] ?? null)) {
                return $relationship;
            }
        }

        return null;
    }

    private function falseGuard(ClassMethod $method, string $variable, int $createLine): ?string
    {
        if ($method->stmts === null) {
            return null;
        }

        foreach ((new NodeFinder())->findInstanceOf($method->stmts, If_::class) as $if) {
            if ($if->getStartLine() >= $createLine || ! $this->guardExits($if)) {
                continue;
            }

            if (! $if->cond instanceof BooleanNot || ! $if->cond->expr instanceof MethodCall) {
                continue;
            }

            $predicateCall = $if->cond->expr;
            if ($predicateCall->var instanceof Variable
                && $predicateCall->var->name === $variable) {
                return $this->methodName($predicateCall);
            }
        }

        return null;
    }

    private function guardExits(If_ $if): bool
    {
        $finder = new NodeFinder();

        return $finder->findFirstInstanceOf($if->stmts, Return_::class) !== null
            || $finder->findFirstInstanceOf($if->stmts, Throw_::class) !== null;
    }

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<string, mixed>|null
     */
    private function resolvePredicate(
        string $parentClass,
        string $predicate,
        array $models,
        ClassLike $parentNode,
    ): ?array {
        $methods = [];
        foreach ($parentNode->getMethods() as $method) {
            $methods[$method->name->toString()] = $method;
        }

        $queue = [$predicate];
        $visited = [];
        $parentFields = [];
        $relatedFields = [];
        $constantNames = [];
        $normalizers = [];

        $belongsTo = array_values(array_filter(
            (array) ($models[$parentClass]['relationships'] ?? []),
            static fn (array $relationship): bool => ($relationship['type'] ?? null) === 'belongs_to'
                && is_string($relationship['related_model'] ?? null)
                && is_string($relationship['foreign_key'] ?? null),
        ));
        $relatedClasses = array_fill_keys(array_column($belongsTo, 'related_model'), true);

        while ($queue !== []) {
            $name = array_shift($queue);
            if (! is_string($name) || isset($visited[$name]) || ! isset($methods[$name])) {
                continue;
            }
            $visited[$name] = true;
            $method = $methods[$name];
            if ($method->stmts === null) {
                continue;
            }

            $finder = new NodeFinder();

            foreach ($finder->findInstanceOf($method->stmts, MethodCall::class) as $call) {
                $called = $this->methodName($call);
                if ($called === null) {
                    continue;
                }

                if ($call->var instanceof Variable && $call->var->name === 'this') {
                    $queue[] = $called;
                }

                if (in_array(strtolower($called), ['trim', 'ascii', 'strtolower', 'mb_strtolower'], true)
                    || str_contains(strtolower($called), 'normalize')) {
                    $normalizers[$called] = true;
                }
            }

            foreach ($finder->findInstanceOf($method->stmts, StaticCall::class) as $call) {
                $called = $this->methodName($call);
                if ($called === null) {
                    continue;
                }

                $scope = strtolower($this->nameToString($call->class) ?? '');
                if (in_array($scope, ['self', 'static'], true)) {
                    $queue[] = $called;
                }

                if (in_array(strtolower($called), ['trim', 'ascii', 'strtolower', 'mb_strtolower'], true)
                    || str_contains(strtolower($called), 'normalize')) {
                    $normalizers[$called] = true;
                }
            }

            foreach ($finder->findInstanceOf($method->stmts, PropertyFetch::class) as $property) {
                $field = $this->propertyName($property);
                if ($field !== null && $property->var instanceof Variable && $property->var->name === 'this') {
                    $parentFields[$field] = true;
                }
            }

            $typedVariables = [];
            foreach ($finder->findInstanceOf($method->stmts, Node\Param::class) as $parameter) {
                if (! $parameter->var instanceof Variable || ! is_string($parameter->var->name)) {
                    continue;
                }
                $type = $this->resolvedType($parameter->type);
                if ($type !== null) {
                    $typedVariables[$parameter->var->name] = $type;
                }
            }

            foreach ($finder->findInstanceOf($method->stmts, PropertyFetch::class) as $property) {
                if (! $property->var instanceof Variable || ! is_string($property->var->name)) {
                    continue;
                }
                $relatedClass = $typedVariables[$property->var->name] ?? null;
                $field = $this->propertyName($property);
                if (is_string($relatedClass) && isset($relatedClasses[$relatedClass]) && $field !== null) {
                    $relatedFields[$relatedClass][$field] = true;
                }
            }

            foreach ($finder->findInstanceOf($method->stmts, ClassConstFetch::class) as $constant) {
                $scope = strtolower($this->nameToString($constant->class) ?? '');
                if (in_array($scope, ['self', 'static'], true) && $constant->name instanceof Node\Identifier) {
                    $constantNames[$constant->name->toString()] = true;
                }
            }
        }

        $parentRelation = null;
        foreach ($belongsTo as $relationship) {
            if (isset($parentFields[$relationship['foreign_key']])) {
                if ($parentRelation !== null) {
                    return null;
                }
                $parentRelation = $relationship;
            }
        }
        if (! is_array($parentRelation)) {
            return null;
        }

        $relatedClass = $parentRelation['related_model'];
        $relatedColumns = array_keys((array) ($models[$relatedClass]['columns'] ?? []));
        $candidateFields = array_values(array_filter(
            array_keys($relatedFields[$relatedClass] ?? []),
            static fn (string $field): bool => in_array($field, $relatedColumns, true),
        ));
        if (count($candidateFields) !== 1) {
            return null;
        }

        $literalConstants = [];
        foreach (array_keys($constantNames) as $constantName) {
            $values = $this->literalStringConstant($parentNode, $constantName);
            if ($values !== null) {
                $literalConstants[$constantName] = $values;
            }
        }
        if (count($literalConstants) !== 1) {
            return null;
        }

        $constantName = array_key_first($literalConstants);
        $values = $literalConstants[$constantName];
        if ($values === [] || count($values) > 50) {
            return null;
        }

        $normalizer = 'lower-trim';
        if (isset($normalizers['ascii']) || isset($normalizers['normalizeCategoryName'])) {
            $normalizer = 'ascii-lower-trim';
        }

        return [
            'belongs_to' => [
                'name' => $parentRelation['name'],
                'model' => $relatedClass,
                'foreign_key' => $parentRelation['foreign_key'],
            ],
            'field' => $candidateFields[0],
            'operator' => 'in',
            'values' => $values,
            'constant' => $constantName,
            'normalizer' => $normalizer,
        ];
    }

    private function literalStringConstant(ClassLike $class, string $name): ?array
    {
        foreach ((new NodeFinder())->findInstanceOf($class, ClassConst::class) as $statement) {
            foreach ($statement->consts as $constant) {
                if ($constant->name->toString() !== $name || ! $constant->value instanceof Array_) {
                    continue;
                }

                $values = [];
                foreach ($constant->value->items as $item) {
                    if ($item === null || ! $item->value instanceof String_) {
                        return null;
                    }
                    $values[] = $item->value->value;
                }

                return array_values(array_unique($values));
            }
        }

        return null;
    }

    private function methodName(MethodCall|StaticCall $call): ?string
    {
        return $call->name instanceof Node\Identifier ? $call->name->toString() : null;
    }

    private function propertyName(PropertyFetch $property): ?string
    {
        return $property->name instanceof Node\Identifier ? $property->name->toString() : null;
    }

    private function resolvedType(?Node $type): ?string
    {
        if (! $type instanceof Node\Name) {
            return null;
        }

        $resolved = $type->getAttribute('resolvedName');

        return $resolved instanceof Node\Name ? $resolved->toString() : $type->toString();
    }

    private function nameToString(Node\Name|Node\Expr $node): ?string
    {
        return $node instanceof Node\Name ? $node->toString() : null;
    }
}
