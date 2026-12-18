# Changelog

## 4.1.1 — 2026-12-18

### Fixed

- Replacing a registration or marking it lazy now clears cached aliases along the entire binding chain. Existing consumers keep the dependencies they received.
- A factory that changes its own registration or calls `reset()` can no longer put an obsolete value back in the cache.
- A lazy factory returning its own proxy, directly or through lazy aliases, now raises `ContainerException` for the cycle.
- A lazy service without instance properties runs its destructor only for the real instance.
- An unresolved variadic constructor parameter receives zero arguments. A known dependency still supplies one argument.

### Changed

- Auto-wiring shares metadata for inherited constructors and retains parameter reflection only for default values. Each container resolves its own arguments, including fresh default objects.
- Lazy constructor arguments use a single initializer object that looks up the shared service on first use.
- Declared the existing `psr/container` 2.x dependency directly. The test suite supports PHPUnit 12.5 and 13.

## 4.1.0 — 2026-11-11

### Added

- **The container resolves to itself.** `get()` of `Solo\Container\Container`, `Psr\Container\ContainerInterface` or `Solo\Contracts\Container\WritableContainerInterface` returns the container, and a constructor parameter of one of these types receives the container that builds the class — with nothing to register. `has()` is `true` for the three ids, and `reset()` does not affect them. A registration takes over: after `set()` or `bind()` on one of these ids, that id resolves to what was registered. See [The Container Itself](https://solophp.github.io/Container/features/autowiring#the-container-itself).

### Changed

- `get(Container::class)` returns the container. It used to auto-wire a new, empty `Container` and cache it, so a class asking for `Container` was handed a container that knew none of the application's services.
- `get()` of the two interfaces used to throw `NotFoundException` until they were registered, and `has()` was `false` for them. A parameter of one of these types with a default value — `?ContainerInterface $container = null` — was left at its default; it now receives the container.
- `lazy()` on one of the three ids, and `#[Lazy]` on a parameter of such a type, yield the container itself rather than a proxy, as it is already built. `lazy(Container::class)` used to yield a proxy of a new, empty container; the interfaces threw. Once the id is registered, the mark applies as to any other id.
- With `#[Inject('id')] #[Lazy]` on a parameter typed with one of the two interfaces, the proxy is of `Container` when the interface is not registered, where building the class used to throw `ContainerException`. The id must yield a `Container`, as with an explicit `bind(ContainerInterface::class, Container::class)`.

## 4.0.0 — 2026-10-28

The container is strict and its types are guaranteed: an id that names a class resolves to an instance of that class or fails, each id has one registration, and a missing dependency is reported as an error building the service that needs it. `get(Foo::class)` is a `Foo` to PHPStan, so code analysed at level max needs no cast after it. See the [upgrade guide](https://solophp.github.io/Container/guide/upgrading).

### Breaking changes

- **Class names resolve to instances.** A factory or binding registered under a class or interface name must yield an instance of it; anything else — another class, `null`, a string — throws `ContainerException`: `Service 'X' is Y, not an instance of X.` Ids that are not class names are not checked.
- **One registration per id.** `set()` and `bind()` replace each other: the last registration of an id wins, where a factory used to win over a binding whatever the order. `bind()` now drops the instance cached for the id, as `set()` and `lazy()` do.
- **Missing dependencies are container errors (PSR-11).** `NotFoundException` means only that the id passed to `get()` is unknown. A dependency missing while an entry is built throws `ContainerException` — `Cannot resolve A -> B: Service 'C' not found in container.` — with the `NotFoundException` as its previous exception.
- **Optional dependencies take their default.** A class, interface or `#[Inject]` dependency the container does not know leaves a parameter with a default value at that default, where it used to throw. A known dependency that cannot be built still throws.
- **Lazy services.** A lazy id whose factory yields anything but an instance of exactly the proxied class throws `ContainerException` on first use, instead of a PHP `TypeError`. A lazy id bound to a class that is not an instance of the id throws at `get()`. An unregistered `#[Inject]` id with `#[Lazy]` fails when the dependent class is built, not on first use. A class without properties is built at once: PHP cannot defer it, and 3.x returned a proxy whose factory and constructor never ran.
- **Constructor.** `new Container([...])` registers each factory with `set()`, so a value that is not callable throws `TypeError` at construction.
- Requires `solophp/contracts` ^1.7.

### Added

- **Typed `get()`** — `get(Foo::class)` and `get($class)` with a `class-string<Foo>` are `Foo`, a plain `class-string` is `object`, any other id is `mixed`. `WritableContainerInterface` from `solophp/contracts` 1.7 declares the same, so service providers typed against it are covered with no configuration.
- Factories given to the constructor and to `set()` are typed `callable(Container): mixed`: PHPStan infers an untyped factory parameter as the container and reports a factory that cannot take it.
- The package is analysed at PHPStan level max, with fixtures that check the inferred types.
- [Documentation site](https://solophp.github.io/Container/).

### Changed

- Reading constructor parameters and creating lazy proxies moved into `Solo\Container\Internal\Parameter` and `Solo\Container\Internal\LazyProxy`. Both are `@internal`, not part of the public API.
- The Composer archive no longer contains `docs/`, `tests/` and the package's own tool configs.

Earlier releases are described in [GitHub Releases](https://github.com/SoloPHP/Container/releases).
