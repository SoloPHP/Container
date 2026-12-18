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
     * @param ContainerInterface|(Closure(string, self, ?object): object) $initializer
     */
    public function __construct(
        private ReflectionClass $class,
        private string $id,
        private string $at,
        private ContainerInterface|Closure $initializer,
    ) {
    }

    /**
     * Returns null for classes without state. The caller then initializes eagerly.
     *
     * @throws ContainerException
     */
    public function create(): ?object
    {
        $class = $this->class;

        // PHP would create an ordinary object without calling its constructor.
        // Discarding it would run a destructor on a service we never built.
        if ($class->hasMethod('__destruct') && !self::hasState($class)) {
            return null;
        }

        try {
            $proxy = $class->newLazyProxy($this);
        } catch (\Error $e) {
            throw new ContainerException("Cannot create a lazy proxy for {$this->at}: {$e->getMessage()}.", 0, $e);
        }

        // PHP marks the proxy of a class without instance properties as initialized
        // at once, without ever running the initializer: build the instance now.
        return $class->isUninitializedLazyObject($proxy) ? $proxy : null;
    }

    public function __invoke(?object $proxy = null): object
    {
        return $this->initializer instanceof Closure
            ? ($this->initializer)($this->id, $this, $proxy)
            : $this->forward($this->initializer->get($this->id), $proxy);
    }

    public function forward(mixed $value, ?object $proxy): object
    {
        $name = $proxy !== null ? $proxy::class : $this->class->getName();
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
