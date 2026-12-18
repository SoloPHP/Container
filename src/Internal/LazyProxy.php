<?php

declare(strict_types=1);

namespace Solo\Container\Internal;

use Closure;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Solo\Container\Exceptions\ContainerException;
use stdClass;

/**
 * Native lazy proxies. The container requires an exact class match and builds
 * classes without instance properties eagerly.
 *
 * @internal
 */
final readonly class LazyProxy
{
    /**
     * @param ReflectionClass<object> $class
     * @param ContainerInterface|(Closure(string, bool): mixed) $initializer
     */
    private function __construct(
        private ReflectionClass $class,
        private string $id,
        private string $at,
        private ContainerInterface|Closure $initializer,
    ) {
    }

    /**
     * A lazy parameter looks up its id in the container on first use.
     * A service marked lazy() uses a closure to build its own entry.
     * The closure receives the id and whether PHP deferred initialization.
     *
     * @param ReflectionClass<object> $class an instantiable class
     * @param ContainerInterface|(Closure(string, bool): mixed) $initializer
     * @throws ContainerException
     */
    public static function create(
        ReflectionClass $class,
        string $id,
        string $at,
        ContainerInterface|Closure $initializer,
    ): object {
        $forward = new self($class, $id, $at, $initializer);

        // PHP would create an ordinary object without calling its constructor.
        // Discarding it would run a destructor on a service we never built.
        if ($class->hasMethod('__destruct') && !self::hasState($class)) {
            return $forward();
        }

        try {
            $proxy = $class->newLazyProxy($forward);
        } catch (\Error $e) {
            throw new ContainerException("Cannot create a lazy proxy for $at: {$e->getMessage()}.", 0, $e);
        }

        // PHP marks the proxy of a class without instance properties as initialized
        // at once, without ever running the initializer: build the instance now.
        return $class->isUninitializedLazyObject($proxy) ? $proxy : $forward();
    }

    public function __invoke(?object $proxy = null): object
    {
        $name = $this->class->getName();
        $value = $this->initializer instanceof Closure
            ? ($this->initializer)($this->id, $proxy !== null)
            : $this->initializer->get($this->id);

        if (!is_object($value) || $value::class !== $name) {
            throw new ContainerException(
                "Cannot initialize the lazy proxy for {$this->at}: it resolved to " . get_debug_type($value)
                . ", not an instance of exactly $name."
            );
        }

        if ($value === $proxy) {
            throw new ContainerException("Circular dependency detected: $name -> $name");
        }

        // A lazy injection can itself refer to a service marked lazy().
        return $this->class->initializeLazyObject($value);
    }

    /** @param ReflectionClass<object> $class */
    private static function hasState(ReflectionClass $class): bool
    {
        do {
            // Let newLazyProxy() report unsupported internal classes.
            if ($class->isInternal() && $class->getName() !== stdClass::class) {
                return true;
            }

            foreach ($class->getProperties() as $property) {
                if (!$property->isStatic() && !$property->isVirtual()) {
                    return true;
                }
            }
            // A parent may hold private state invisible to its child.
            $class = $class->getParentClass();
        } while ($class !== false);

        return false;
    }
}
