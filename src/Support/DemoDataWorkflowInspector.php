<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Support;

use Aguiar\LaravelAiDemoData\Contracts\DemoDataWorkflow;
use ReflectionClass;
use ReflectionMethod;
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

        if (is_subclass_of($workflowClass, DemoDataWorkflow::class)) {
            return true;
        }

        try {
            $class = new ReflectionClass($workflowClass);

            if (! $class->isInstantiable()) {
                return false;
            }

            return self::hasPublicMethod($class, 'persist', 2)
                && self::hasPublicMethod($class, 'cleanup', 1);
        } catch (Throwable) {
            return false;
        }
    }

    private static function hasPublicMethod(ReflectionClass $class, string $name, int $minimumParameters): bool
    {
        if (! $class->hasMethod($name)) {
            return false;
        }

        $method = $class->getMethod($name);

        return $method->isPublic()
            && ! $method->isStatic()
            && $method->getNumberOfRequiredParameters() <= $minimumParameters
            && $method->getNumberOfParameters() >= $minimumParameters;
    }
}
