<?php

declare(strict_types=1);

namespace Solo\Container;

use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Container\Exceptions\ContainerException;
use Solo\Container\Exceptions\NotFoundException;
use Solo\Container\Internal\Autowirer;
use Solo\Container\Internal\Bindings;
use Solo\Container\Internal\LazyProxy;

/** @no-named-arguments */
final class Container implements WritableContainerInterface
{
    /** The ids that resolve to the container itself until set() or bind() registers them. */
    private const array SELF_IDS = [
        self::class => true,
        ContainerInterface::class => true,
        WritableContainerInterface::class => true,
    ];

    /** @var array<string, callable(self): mixed> */
    private array $services = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var array<string, class-string> */
    private array $bindings = [];

    /** @var array<string, true> */
    private array $lazy = [];

    /** @var array<string, bool|object> Active proxy, or whether an eager result may still be cached. */
    private array $resolving = [];

    /** @param array<string, callable(self): mixed> $services */
    public function __construct(array $services = [])
    {
        foreach ($services as $id => $factory) {
            $this->set((string) $id, $factory);
        }
    }

    /**
     * Register the factory of an id. It replaces the id's factory or binding and
     * drops the instance cached for it.
     *
     * @param callable(self): mixed $factory
     */
    public function set(string $id, callable $factory): void
    {
        $this->services[$id] = $factory;
        unset($this->bindings[$id]);
        $this->invalidate($id);
    }

    public function reset(): void
    {
        $this->instances = [];
        foreach ($this->resolving as $id => $active) {
            if ($active === true) {
                $this->resolving[$id] = false;
            }
        }
    }

    /**
     * Make an id resolve to a class. It replaces the id's factory or binding and
     * drops the instance cached for it.
     *
     * @param class-string $concrete
     */
    public function bind(string $abstract, string $concrete): void
    {
        $this->bindings[$abstract] = $concrete;
        unset($this->services[$abstract]);
        $this->invalidate($abstract);
    }

    /**
     * Mark an id so it always resolves to a lazy proxy.
     *
     * The proxy stands in for the real instance and builds it on first use,
     * which lets the container break a circular dependency: the dependent
     * constructor receives the proxy and completes without re-entering
     * resolution. The id must resolve (directly or through a binding) to an
     * instantiable class. For per-injection-point laziness use the #[Lazy]
     * attribute on the constructor parameter instead.
     *
     * The container itself is never proxied: under an id that resolves to it,
     * the mark applies once the id is registered.
     */
    public function lazy(string $id): void
    {
        $this->lazy[$id] = true;
        $this->invalidate($id);
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id])
            || isset($this->bindings[$id])
            || isset(self::SELF_IDS[$id])
            || class_exists($id);
    }

    /**
     * An id that names a class or interface resolves to an instance of it: a
     * factory or binding that yields anything else throws ContainerException.
     * Any other id resolves to whatever was registered for it.
     *
     * The container's own class and the interfaces it implements resolve to the
     * container itself until set() or bind() registers them.
     *
     * @template T of object
     * @param class-string<T>|string $id
     * @return ($id is class-string<T> ? T : mixed)
     * @throws NotFoundException
     * @throws ContainerException
     */
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        // The container needs neither a proxy nor a cached reference to itself.
        if (isset(self::SELF_IDS[$id]) && !$this->registered($id)) {
            return $this;
        }

        if (isset($this->lazy[$id])) {
            return $this->lazyProxy($id, $id, "'$id'", true);
        }

        return $this->resolve($id);
    }

    private function invalidate(string $id): void
    {
        if (!$this->instances && !$this->resolving) {
            return;
        }

        foreach (Bindings::affected($this->bindings, $id) as $key) {
            unset($this->instances[$key]);
            if (($this->resolving[$key] ?? false) === true) {
                $this->resolving[$key] = false;
            }
        }
    }

    /**
     * Track the build through proxy initialization. Only eager results go
     * in the cache, since a deferred service already has a shared proxy.
     *
     * @return ($lazy is null ? mixed : object)
     */
    private function resolve(string $id, ?LazyProxy $lazy = null, ?object $proxy = null): mixed
    {
        if (isset($this->resolving[$id])) {
            throw new ContainerException("Circular dependency detected: {$this->chain($id)}");
        }

        $this->resolving[$id] = $proxy ?? true;

        try {
            $value = $this->build($id);
            if ($lazy !== null) {
                // PHP cannot unwrap a proxy whose initializer is already running.
                if (count($this->resolving) > 1 && is_object($value)) {
                    $active = array_search($value, $this->resolving, true);
                    if ($active !== false) {
                        throw new ContainerException("Circular dependency detected: {$this->chain((string) $active)}");
                    }
                }

                $value = $lazy->forward($value, $proxy);
                if ($proxy !== null) {
                    return $value;
                }
            }

            if (!$value instanceof $id) {
                $this->assertUntypedId($id, $value);
            }

            // A factory may have replaced this registration or reset the container.
            if ($this->resolving[$id] === true) {
                $this->instances[$id] = $value;
            }

            return $value;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    private function build(string $id): mixed
    {
        try {
            if (isset($this->services[$id])) {
                return $this->services[$id]($this);
            }

            if (isset($this->bindings[$id])) {
                return $this->get($this->bindings[$id]);
            }

            if (class_exists($id)) {
                return Autowirer::build($id, $this, $this->lazyProxy(...));
            }
        } catch (NotFoundExceptionInterface $e) {
            // A missing dependency is an error resolving this id, not a missing entry (PSR-11).
            throw new ContainerException("Cannot resolve {$this->chain()}: {$e->getMessage()}", 0, $e);
        }

        throw $this->notFound($id);
    }

    /** The ids being resolved, outermost first, followed by $tail. */
    private function chain(string ...$tail): string
    {
        return implode(' -> ', [...array_keys($this->resolving), ...$tail]);
    }

    private function registered(string $id): bool
    {
        return isset($this->services[$id]) || isset($this->bindings[$id]);
    }

    private function notFound(string $id): NotFoundException
    {
        return new NotFoundException("Service '$id' not found in container.");
    }

    /**
     * A value that failed instanceof is valid only under a free-form id.
     *
     * @throws ContainerException
     */
    private function assertUntypedId(string $id, mixed $value): void
    {
        // class_exists() has run the autoloader for $id, so interface_exists() need not.
        if (class_exists($id) || interface_exists($id, false)) {
            throw new ContainerException("Service '$id' is " . get_debug_type($value) . ", not an instance of $id.");
        }
    }

    /**
     * A lazy service caches its proxy and builds through resolve(). A lazy
     * parameter gets a private proxy that looks up the shared entry via get().
     */
    private function lazyProxy(string $id, string $type, string $at, bool $service = false): object
    {
        if (!$service && isset(self::SELF_IDS[$id]) && !$this->registered($id)) {
            return $this;
        }

        if (!$this->has($id)) {
            throw $this->notFound($id);
        }

        $target = isset($this->bindings[$type]) ? Bindings::target($this->bindings, $type) : $type;
        if ($target !== null && isset(self::SELF_IDS[$target]) && !$this->registered($target)) {
            $target = self::class;
        }

        if ($target === null || !class_exists($target)) {
            throw new ContainerException(
                "Cannot create a lazy proxy for $at: '$type' does not resolve to an instantiable class."
            );
        }

        $lazy = new LazyProxy(Autowirer::reflect($target), $id, $at, $service ? $this->resolve(...) : $this);
        $proxy = $lazy->create();
        if (!$service || $proxy === null) {
            return $proxy ?? $lazy();
        }

        if (!$proxy instanceof $id) {
            $this->assertUntypedId($id, $proxy);
        }

        return $this->instances[$id] = $proxy;
    }
}
