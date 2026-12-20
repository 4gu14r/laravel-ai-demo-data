<?php

declare(strict_types=1);

namespace Aguiar\\LaravelAiDemoData\\Support;

use Aguiar\\LaravelAiDemoData\\Contracts\\DemoDataWorkflow;
use Aguiar\\LaravelAiDemoData\\Generation\\DemoDataRunContext;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/**
 * Validates both the explicit package contract and the interface-free
 * convention used by applications that install Demo Data as a dev dependency.
 */
final class DemoDataWorkflowInspector
{
    public static function supports(mixed $workflowClass): bool
    {
        if (! is_string($workflowClass) || ! class_exists($workflowClass)) {
            return false;
        }

        try {
            $class = new ReflectionClass($workflowClass);

            if (! $class->isInstantiable()) {
                return false;
            }

            if ($class->implementsInterface(DemoDataWorkflow::class)) {
                return true;
            }

            return self::hasPublicMethod($class, 'persist', [
                'array',
                DemoDataRunContext::class,
            ]) && self::hasPublicMethod($class, 'cleanup', [
                DemoDataRunContext::class,
            ]);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, string> $argumentTypes
     */
    private static function hasPublicMethod(ReflectionClass $class, string $name, array $argumentTypes): bool
    {
        if (! $class->hasMethod($name)) {
            return false;
        }

        $method = $class->getMethod($name);
        $parameters = $method->getParameters();
        $argumentCount = count($argumentTypes);

        if (! $method->isPublic()
            || $method->isStatic()
            || $method->getNumberOfRequiredParameters() > $argumentCount
            || count($parameters) < $argumentCount) {
            return false;
        }

        foreach ($argumentTypes as $index => $argumentType) {
            if (! self::acceptsArgument($parameters[$index]->getType(), $argumentType, $method->getDeclaringClass())) {
                return false;
            }
        }

        return true;
    }

    private static function acceptsArgument(
        ?ReflectionType $parameterType,
        string $argumentType,
        ReflectionClass $declaringClass,
    ): bool {
        if ($parameterType === null) {
            return true;
        }

        if ($parameterType instanceof ReflectionUnionType) {
            foreach ($parameterType->getTypes() as $type) {
                if (self::acceptsNamedArgument($type, $argumentType, $declaringClass)) {
                    return true;
                }
            }

            return false;
        }

        if ($parameterType instanceof ReflectionIntersectionType) {
            foreach ($parameterType->getTypes() as $type) {
                if (! self::acceptsNamedArgument($type, $argumentType, $declaringClass)) {
                    return false;
                }
            }

            return true;
        }

        return $parameterType instanceof ReflectionNamedType
            && self::acceptsNamedArgument($parameterType, $argumentType, $declaringClass);
    }

    private static function acceptsNamedArgument(
        ReflectionNamedType $parameterType,
        string $argumentType,
        ReflectionClass $declaringClass,
    ): bool {
        $name = $parameterType->getName();

        if ($parameterType->isBuiltin()) {
            if ($name === 'mixed') {
                return true;
            }

            if ($argumentType === 'array') {
                return in_array($name, ['array', 'iterable'], true);
            }

            return $name === 'object' && class_exists($argumentType);
        }

        $name = match ($name) {
            'self', 'static' => $declaringClass->getName(),
            'parent' => $declaringClass->getParentClass()?->getName() ?? $name,
            default => $name,
        };

        return class_exists($argumentType)
            && (class_exists($name) || interface_exists($name))
            && is_a($argumentType, $name, true);
    }
}
