<?php

declare(strict_types=1);

namespace Solo\Container\Internal;

use Psr\Container\ContainerInterface;
use ReflectionClass;
use Solo\Container\Exceptions\ContainerException;

/**
 * Builds a class from its constructor. Service lookup and lazy references
 * belong to the calling container.
 *
 * @internal
 */
final class Autowirer
{
    /**
     * @param class-string $class
     * @param callable(string, string, string): object $lazy Receives the id, declared type and parameter description.
     */
    public static function build(string $class, ContainerInterface $container, callable $lazy): object
    {
        $reflection = self::reflect($class);
        $arguments = [];

        foreach (self::parameters($reflection) as $param) {
            if (is_string($param)) {
                $arguments[] = $container->get($param);
                continue;
            }

            $target = $param->id ?? $param->type;
            if ($target === null || ($param->optional && !$container->has($target))) {
                if (!$param->variadic) {
                    $arguments[] = $param->defaultValue();
                }
                continue;
            }

            if ($param->lazy && $param->type !== null) {
                $proxy = $lazy($target, $param->type, $param->description());
                $arguments[] = $param->checked($target, $proxy);
                continue;
            }

            // Lookup by type already guarantees the parameter's type.
            $value = $container->get($target);
            $arguments[] = $param->id === null ? $value : $param->checked($target, $value);
        }

        return $reflection->newInstanceArgs($arguments);
    }

    /**
     * @param class-string $class
     * @return ReflectionClass<object>
     * @throws ContainerException
     */
    public static function reflect(string $class): ReflectionClass
    {
        $reflection = new ReflectionClass($class);

        if (!$reflection->isInstantiable()) {
            throw new ContainerException("Class '$class' is not instantiable.");
        }

        return $reflection;
    }

    /**
     * The parameters of a class constructor, in order. A required dependency
     * with no attributes needs only its type, no retained ReflectionParameter.
     *
     * @param ReflectionClass<object> $class
     * @return list<string|Parameter>
     * @throws ContainerException
     */
    private static function parameters(ReflectionClass $class): array
    {
        // Classes have fixed signatures. Cache only their metadata, never a
        // container, a resolved argument or an evaluated default object.
        /** @var array<class-string, list<string|Parameter>> $parameters */
        static $parameters = [];

        $name = $class->getName();
        if (isset($parameters[$name])) {
            return $parameters[$name];
        }

        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return $parameters[$name] = [];
        }

        // Subclasses inheriting the constructor share its signature, including
        // the declaring scope of self, parent and parameter attributes.
        $declaring = $constructor->getDeclaringClass()->getName();
        if (!isset($parameters[$declaring])) {
            $params = [];
            foreach ($constructor->getParameters() as $param) {
                $params[] = Parameter::fromReflection($param, $declaring);
            }
            $parameters[$declaring] = $params;
        }

        return $parameters[$name] = $parameters[$declaring];
    }
}
