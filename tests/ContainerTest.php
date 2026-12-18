<?php

declare(strict_types=1);

namespace Solo\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Solo\Container\Container;
use Solo\Container\Exceptions\ContainerException;
use Solo\Container\Exceptions\NotFoundException;
use Solo\Contracts\Container\WritableContainerInterface;
use Solo\Tests\Fixtures\AbstractService;
use Solo\Tests\Fixtures\AttrCircularA;
use Solo\Tests\Fixtures\AttrCircularB;
use Solo\Tests\Fixtures\CircularA;
use Solo\Tests\Fixtures\CircularB;
use Solo\Tests\Fixtures\ClassWithDefaultParam;
use Solo\Tests\Fixtures\ClassWithDependency;
use Solo\Tests\Fixtures\ClassWithDependencySubclass;
use Solo\Tests\Fixtures\ClassWithUnresolvable;
use Solo\Tests\Fixtures\DefaultService;
use Solo\Tests\Fixtures\NeedsContainers;
use Solo\Tests\Fixtures\NeedsInjectedContainer;
use Solo\Tests\Fixtures\NeedsInjectedSelf;
use Solo\Tests\Fixtures\NeedsInjectedServices;
use Solo\Tests\Fixtures\NeedsInjectedValue;
use Solo\Tests\Fixtures\NeedsInjectWithoutId;
use Solo\Tests\Fixtures\NeedsInterface;
use Solo\Tests\Fixtures\NeedsInterfaceIndirectly;
use Solo\Tests\Fixtures\NeedsLazyContainers;
use Solo\Tests\Fixtures\NeedsLazyDependency;
use Solo\Tests\Fixtures\NeedsLazyInjected;
use Solo\Tests\Fixtures\NeedsLazyInjectedContainer;
use Solo\Tests\Fixtures\NeedsLazyInjectedService;
use Solo\Tests\Fixtures\NeedsOptionalBroken;
use Solo\Tests\Fixtures\NeedsOptionalContainer;
use Solo\Tests\Fixtures\NeedsOptionalInjected;
use Solo\Tests\Fixtures\NeedsOptionalService;
use Solo\Tests\Fixtures\NeedsParent;
use Solo\Tests\Fixtures\ServiceInterface;
use Solo\Tests\Fixtures\Stateless;
use Solo\Tests\Fixtures\StatelessWithDestructor;
use Solo\Tests\Fixtures\WithVariadics;
use Solo\Tests\Fixtures\WithVariadicServices;
use ArrayObject;
use ReflectionClass;
use stdClass;
use TypeError;
use WeakReference;

class ContainerTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    private function assertLazyUninitialized(object $proxy): void
    {
        $this->assertTrue((new ReflectionClass($proxy::class))->isUninitializedLazyObject($proxy));
    }

    private function assertNotLazy(object $object): void
    {
        $this->assertFalse((new ReflectionClass($object::class))->isUninitializedLazyObject($object));
    }

    public function testImplementsPsr11Interface(): void
    {
        $this->assertInstanceOf(ContainerInterface::class, $this->container);
    }

    public function testConstructorWithServices(): void
    {
        $container = new Container([
            'a' => fn() => 'value-a',
        ]);

        $this->assertEquals('value-a', $container->get('a'));
    }

    public function testSetGetAndSingleton(): void
    {
        $this->container->set('service', fn() => new stdClass());

        $this->assertTrue($this->container->has('service'));
        $this->assertSame(
            $this->container->get('service'),
            $this->container->get('service')
        );
    }

    public function testBind(): void
    {
        $this->container->bind(ServiceInterface::class, DefaultService::class);

        $this->assertTrue($this->container->has(ServiceInterface::class));
        $this->assertInstanceOf(DefaultService::class, $this->container->get(ServiceInterface::class));
    }

    public function testAutoResolveWithDependencies(): void
    {
        $this->assertTrue($this->container->has(ClassWithDependency::class));

        $resolved = $this->container->get(ClassWithDependency::class);

        $this->assertInstanceOf(stdClass::class, $resolved->dependency);
    }

    public function testAutoResolveClassWithoutConstructor(): void
    {
        $resolved = $this->container->get(stdClass::class);

        $this->assertInstanceOf(stdClass::class, $resolved);
    }

    public function testDefaultParameterValues(): void
    {
        $resolved = $this->container->get(ClassWithDefaultParam::class);

        $this->assertEquals('default', $resolved->value);
    }

    public function testUnresolvedVariadicParametersTakeNoArguments(): void
    {
        $resolved = $this->container->get(WithVariadics::class);

        $this->assertSame('default', $resolved->label);
        $this->assertSame([], $resolved->values);
        $this->assertSame([], $this->container->get(WithVariadicServices::class)->services);
    }

    public function testVariadicServiceStillReceivesAKnownDependencyAfterReset(): void
    {
        $this->assertSame([], $this->container->get(WithVariadicServices::class)->services);
        $this->container->reset();
        $this->container->bind(ServiceInterface::class, DefaultService::class);

        $this->assertSame(
            [$this->container->get(DefaultService::class)],
            $this->container->get(WithVariadicServices::class)->services
        );
    }

    public function testThrowsNotFoundForNonExistent(): void
    {
        $this->assertFalse($this->container->has('non-existent'));

        $this->expectException(NotFoundException::class);
        $this->container->get('non-existent');
    }

    public function testThrowsOnNonInstantiableClass(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->get(AbstractService::class);
    }

    public function testThrowsOnUnresolvableDependency(): void
    {
        $this->expectException(ContainerException::class);
        $this->container->get(ClassWithUnresolvable::class);
    }

    public function testSetInvalidatesCachedInstance(): void
    {
        $this->container->set(stdClass::class, fn() => (object)['db' => 'db1']);
        $first = $this->container->get(stdClass::class);
        $this->assertSame('db1', $first->db);

        $this->container->set(stdClass::class, fn() => (object)['db' => 'db2']);
        $second = $this->container->get(stdClass::class);
        $this->assertSame('db2', $second->db);
        $this->assertNotSame($first, $second);
    }

    public function testDetectsSelfBindingCycle(): void
    {
        $this->container->bind(stdClass::class, stdClass::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected: stdClass -> stdClass');
        $this->container->get(stdClass::class);
    }

    public function testDetectsTwoStepBindingCycle(): void
    {
        $this->container->bind(stdClass::class, ArrayObject::class);
        $this->container->bind(ArrayObject::class, stdClass::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected: stdClass -> ArrayObject -> stdClass');
        $this->container->get(stdClass::class);
    }

    public function testDetectsAutoResolveCycle(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageMatches(
            '/Circular dependency detected: \S+CircularA -> \S+CircularB -> \S+CircularA/'
        );
        $this->container->get(CircularA::class);
    }

    public function testDetectsCycleInFactory(): void
    {
        $this->container->set('self', fn($c) => $c->get('self'));

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected: self -> self');
        $this->container->get('self');
    }

    public function testResetClearsAllInstances(): void
    {
        $this->container->set('a', fn() => new stdClass());
        $this->container->set('b', fn() => new stdClass());
        $a1 = $this->container->get('a');
        $b1 = $this->container->get('b');

        $this->container->reset();

        $this->assertNotSame($a1, $this->container->get('a'));
        $this->assertNotSame($b1, $this->container->get('b'));
    }

    public function testLazyResolvesToUninitializedProxy(): void
    {
        $this->container->lazy(ClassWithDependency::class);

        $proxy = $this->container->get(ClassWithDependency::class);

        $this->assertInstanceOf(ClassWithDependency::class, $proxy);
        $this->assertLazyUninitialized($proxy);

        // First property access transparently builds the real instance.
        $this->assertInstanceOf(stdClass::class, $proxy->dependency);
    }

    public function testLazyProxyIsSingleton(): void
    {
        $this->container->lazy(ClassWithDependency::class);

        $this->assertSame(
            $this->container->get(ClassWithDependency::class),
            $this->container->get(ClassWithDependency::class)
        );
    }

    public function testLazyBreaksCircularDependency(): void
    {
        $this->container->lazy(CircularB::class);

        $a = $this->container->get(CircularA::class);

        $this->assertInstanceOf(CircularA::class, $a);
        $this->assertInstanceOf(CircularB::class, $a->b);
        // The proxy resolves back to the shared CircularA instance on access.
        $this->assertSame($a, $a->b->a);
        // get() returns the same cached proxy that was injected.
        $this->assertSame($a->b, $this->container->get(CircularB::class));
    }

    public function testLazyProxyStillBreaksTheCycleAfterReset(): void
    {
        $this->container->lazy(CircularA::class);
        $old = $this->container->get(CircularA::class);
        $this->container->reset();

        $b = $old->b;
        $this->assertNotSame($old, $b->a);
        $this->assertLazyUninitialized($b->a);
        $this->assertSame($b->a, $this->container->get(CircularA::class));
        $this->assertSame($b, $b->a->b);
    }

    public function testLazyProxyStillBreaksTheCycleAfterSet(): void
    {
        $this->container->lazy(CircularA::class);
        $old = $this->container->get(CircularA::class);
        $this->container->set(CircularA::class, static function (Container $c): CircularA {
            return new CircularA(new CircularB($c->get(CircularA::class)));
        });

        $current = $old->b->a;
        $this->assertNotSame($old, $current);
        $this->assertLazyUninitialized($current);
        $this->assertSame($current, $this->container->get(CircularA::class));
        $this->assertNotSame($old->b, $current->b);
    }

    public function testOldProxyReportsTheNewStatelessClassAfterRebinding(): void
    {
        $this->container->bind(ServiceInterface::class, DefaultService::class);
        $this->container->lazy(ServiceInterface::class);
        $old = $this->container->get(ServiceInterface::class);
        $this->assertInstanceOf(DefaultService::class, $old);

        $this->container->bind(ServiceInterface::class, Stateless::class);
        $this->assertInstanceOf(Stateless::class, $this->container->get(ServiceInterface::class));

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            'it resolved to ' . Stateless::class . ', not an instance of exactly ' . DefaultService::class
        );
        $this->assertSame('default', $old->name);
    }

    public function testInitializingTheNewProxyDuringTheOriginalBuildIsACycle(): void
    {
        $id = DefaultService::class;
        $this->container->lazy($id);
        $old = $this->container->get($id);
        $this->container->set($id, static fn(Container $c) => new DefaultService($c->get($id)->name));

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Circular dependency detected: $id -> $id");
        $this->assertSame('default', $old->name);
    }

    public function testStatelessLazyFactoryCannotResolveItself(): void
    {
        $this->container->set(Stateless::class, static fn(Container $c) => $c->get(Stateless::class));
        $this->container->lazy(Stateless::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $this->container->get(Stateless::class);
    }

    public function testLazyOnNonInstantiableClassThrows(): void
    {
        $this->container->lazy(AbstractService::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('is not instantiable');
        $this->container->get(AbstractService::class);
    }

    public function testLazyOnMissingIdThrowsNotFound(): void
    {
        $this->container->lazy('App\\Missing');

        $this->expectException(NotFoundException::class);
        $this->container->get('App\\Missing');
    }

    public function testLazyOnCyclicBindingThrowsInsteadOfHanging(): void
    {
        $this->container->bind(stdClass::class, ArrayObject::class);
        $this->container->bind(ArrayObject::class, stdClass::class);
        $this->container->lazy(stdClass::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot create a lazy proxy');
        $this->container->get(stdClass::class);
    }

    public function testLazyOnUnproxyableInternalClassThrows(): void
    {
        $this->container->lazy(ArrayObject::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot create a lazy proxy');
        $this->container->get(ArrayObject::class);
    }

    public function testDestructorDoesNotBypassInternalParentRestriction(): void
    {
        $service = new class extends ArrayObject {
            public function __destruct()
            {
                $this->exchangeArray([]);
            }
        };
        $this->container->lazy($service::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot create a lazy proxy');
        $this->container->get($service::class);
    }

    public function testLazyAfterEagerResolutionInvalidatesCache(): void
    {
        $real = $this->container->get(ClassWithDependency::class);
        $this->assertNotLazy($real);

        $this->container->lazy(ClassWithDependency::class);

        $proxy = $this->container->get(ClassWithDependency::class);
        $this->assertNotSame($real, $proxy);
        $this->assertLazyUninitialized($proxy);
    }

    public function testLazyResolvesBoundInterfaceToConcreteProxy(): void
    {
        $this->container->bind(ContainerInterface::class, Container::class);
        $this->container->lazy(ContainerInterface::class);

        $proxy = $this->container->get(ContainerInterface::class);

        $this->assertInstanceOf(ContainerInterface::class, $proxy);
        $this->assertInstanceOf(Container::class, $proxy);
        $this->assertLazyUninitialized($proxy);
    }

    public function testNullReturningFactoryIsCached(): void
    {
        $calls = 0;
        $this->container->set('config', function () use (&$calls) {
            $calls++;
            return null;
        });

        $this->assertNull($this->container->get('config'));
        $this->assertNull($this->container->get('config'));
        $this->assertSame(1, $calls);
    }

    public function testLazyAttributeInjectsUninitializedProxy(): void
    {
        $resolved = $this->container->get(NeedsLazyDependency::class);

        $this->assertInstanceOf(ClassWithDependency::class, $resolved->dependency);
        $this->assertLazyUninitialized($resolved->dependency);

        // First member access transparently builds the real instance.
        $this->assertInstanceOf(stdClass::class, $resolved->dependency->dependency);
    }

    public function testLazyAttributeBreaksCircularDependency(): void
    {
        $a = $this->container->get(AttrCircularA::class);

        $this->assertInstanceOf(AttrCircularA::class, $a);
        $this->assertInstanceOf(AttrCircularB::class, $a->b);
        // The #[Lazy] proxy resolves back to the shared AttrCircularA on access.
        $this->assertSame($a, $a->b->a);
    }

    public function testInjectResolvesParametersById(): void
    {
        $primary = new stdClass();
        $secondary = new stdClass();
        $this->container->set('primary', fn() => $primary);
        $this->container->set('secondary', fn() => $secondary);

        $resolved = $this->container->get(NeedsInjectedServices::class);

        $this->assertSame($primary, $resolved->primary);
        $this->assertSame($secondary, $resolved->secondary);
    }

    public function testInjectPassesNonClassValuesAsTheyAre(): void
    {
        $this->container->set('app.name', fn() => 'Solo');

        $this->assertSame('Solo', $this->container->get(NeedsInjectedValue::class)->name);
    }

    public function testInjectOnMissingIdThrowsContainerException(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            'Cannot resolve ' . NeedsInjectedServices::class . ": Service 'primary' not found in container."
        );

        $this->container->get(NeedsInjectedServices::class);
    }

    public function testInjectOnMissingIdFallsBackToTheDefault(): void
    {
        $this->assertSame('default', $this->container->get(NeedsInjectedValue::class)->name);
    }

    #[DataProvider('notAStdClass')]
    public function testInjectRejectsAValueTheTypeDoesNotAccept(mixed $value): void
    {
        $this->container->set('primary', fn() => $value);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            "Service 'primary' injected into '\$primary' in class '" . NeedsInjectedServices::class
            . "' is " . get_debug_type($value) . ', not stdClass.'
        );

        $this->container->get(NeedsInjectedServices::class);
    }

    /** @return iterable<string, array{mixed}> */
    public static function notAStdClass(): iterable
    {
        yield 'another class' => [new ArrayObject()];
        yield 'null for a non-nullable parameter' => [null];
    }

    public function testInjectPassesNullToNullableParameter(): void
    {
        $this->container->set('optional', fn() => null);

        $this->assertNull($this->container->get(NeedsOptionalInjected::class)->optional);
    }

    public function testInjectWithLazyResolvesTheIdOnFirstUse(): void
    {
        $calls = 0;
        $this->container->set('dependency', function () use (&$calls) {
            $calls++;
            return new ClassWithDependency(new stdClass());
        });

        $resolved = $this->container->get(NeedsLazyInjected::class);

        $this->assertLazyUninitialized($resolved->dependency);
        $this->assertSame(0, $calls);
        $this->assertInstanceOf(stdClass::class, $resolved->dependency->dependency);
        $this->assertSame(1, $calls);
    }

    #[DataProvider('notExactlyTheProxiedClass')]
    public function testInjectWithLazyChecksTheExactClassOnFirstUse(mixed $value): void
    {
        $this->container->set('dependency', fn() => $value);
        $resolved = $this->container->get(NeedsLazyInjected::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            'it resolved to ' . get_debug_type($value)
            . ', not an instance of exactly ' . ClassWithDependency::class . '.'
        );

        $this->assertInstanceOf(stdClass::class, $resolved->dependency->dependency);
    }

    /** @return iterable<string, array{mixed}> */
    public static function notExactlyTheProxiedClass(): iterable
    {
        yield 'another class' => [new stdClass()];
        yield 'a subclass' => [new ClassWithDependencySubclass(new stdClass())];
        yield 'null' => [null];
    }

    public function testInjectWithLazyProxiesAnInterfaceThroughItsBinding(): void
    {
        $this->container->set('service', fn() => new DefaultService('injected'));
        $this->container->bind(ServiceInterface::class, DefaultService::class);

        $proxy = $this->container->get(NeedsLazyInjectedService::class)->service;

        $this->assertInstanceOf(DefaultService::class, $proxy);
        $this->assertLazyUninitialized($proxy);
        $this->assertSame('injected', $proxy->name);
    }

    public function testInjectWithLazyOnUnboundInterfaceThrowsContainerException(): void
    {
        $this->container->set('service', fn() => new DefaultService());

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            "'" . ServiceInterface::class . "' does not resolve to an instantiable class."
        );

        $this->container->get(NeedsLazyInjectedService::class);
    }

    public function testLazyInjectionForwardsToTheInstanceBehindALazyService(): void
    {
        $this->container->lazy(ClassWithDependency::class);
        $this->container->bind('dependency', ClassWithDependency::class);

        $direct = $this->container->get(NeedsLazyDependency::class)->dependency;
        $injected = $this->container->get(NeedsLazyInjected::class)->dependency;

        // Both proxies and the service's own proxy share one real instance.
        $marker = new stdClass();
        $direct->dependency = $marker;
        $this->assertSame($marker, $injected->dependency);
        $this->assertSame($marker, $this->container->get(ClassWithDependency::class)->dependency);
    }

    public function testInjectResolvesSelfTypedParameter(): void
    {
        $peer = new NeedsInjectedSelf(null);
        $this->container->set('peer', fn() => $peer);

        $this->assertSame($peer, $this->container->get(NeedsInjectedSelf::class)->peer);
    }

    public function testParentTypedParameterResolvesToTheParentClass(): void
    {
        $resolved = $this->container->get(NeedsParent::class);

        $this->assertSame($this->container->get(ClassWithDependency::class), $resolved->base);
    }

    public function testInheritedConstructorResolvesSelfInItsDeclaringClass(): void
    {
        $child = new class (null) extends NeedsInjectedSelf {
        };
        $peer = new NeedsInjectedSelf(null);
        $this->container->set('peer', fn() => $peer);

        $this->assertSame($peer, $this->container->get($child::class)->peer);
        $this->assertSame($peer, $this->container->get(NeedsInjectedSelf::class)->peer);
    }

    public function testInheritedConstructorKeepsOnlyItsSignatureAcrossContainers(): void
    {
        $child = new class extends NeedsOptionalService {
        };
        $first = $this->container->get($child::class);
        $parent = $this->container->get(NeedsOptionalService::class);
        $this->assertNotSame($first->withDefault, $parent->withDefault);

        $other = new Container();
        $other->bind(ServiceInterface::class, DefaultService::class);
        $service = $other->get(DefaultService::class);
        $this->assertSame($service, $other->get($child::class)->withDefault);
        $this->assertSame($service, $other->get($child::class)->nullable);
    }

    public function testInjectWithoutIdThrowsContainerException(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            "Invalid #[Inject] on '\$service' in class '" . NeedsInjectWithoutId::class . "'"
        );

        $this->container->get(NeedsInjectWithoutId::class);
    }

    /** @param callable(Container): void $register */
    #[DataProvider('notAContainer')]
    public function testAnInterfaceIdMustResolveToAnInstanceOfIt(callable $register, string $actual): void
    {
        $register($this->container);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            "Service '" . ContainerInterface::class . "' is $actual, not an instance of "
            . ContainerInterface::class . '.'
        );

        $this->container->get(ContainerInterface::class);
    }

    /** @return iterable<string, array{callable(Container): void, string}> */
    public static function notAContainer(): iterable
    {
        $factory = static fn(mixed $value) => static fn(Container $c) => $c->set(
            ContainerInterface::class,
            fn() => $value,
        );

        yield 'a factory returning another class' => [$factory(new stdClass()), 'stdClass'];
        yield 'a factory returning null' => [$factory(null), 'null'];
        yield 'a factory returning a string' => [$factory('container'), 'string'];
        yield 'a binding to another class' => [
            static fn(Container $c) => $c->bind(ContainerInterface::class, stdClass::class),
            'stdClass',
        ];
        yield 'a lazy binding to another class' => [
            static function (Container $c): void {
                $c->bind(ContainerInterface::class, ClassWithDependency::class);
                $c->lazy(ContainerInterface::class);
            },
            ClassWithDependency::class,
        ];
    }

    public function testFactoryUnderAClassNameMayReturnASubclass(): void
    {
        $subclass = new ClassWithDependencySubclass(new stdClass());
        $this->container->set(ClassWithDependency::class, fn() => $subclass);

        $this->assertSame($subclass, $this->container->get(ClassWithDependency::class));
    }

    public function testBindInvalidatesCachedInstance(): void
    {
        $first = $this->container->get(ClassWithDependency::class);

        $this->container->bind(ClassWithDependency::class, ClassWithDependencySubclass::class);
        $second = $this->container->get(ClassWithDependency::class);

        $this->assertInstanceOf(ClassWithDependencySubclass::class, $second);
        $this->assertNotSame($first, $second);
    }

    public function testTheLastRegistrationOfAnIdWins(): void
    {
        $this->container->set('service', fn() => 'factory');
        $this->container->bind('service', stdClass::class);
        $this->assertInstanceOf(stdClass::class, $this->container->get('service'));

        $this->container->set('service', fn() => 'factory');
        $this->assertSame('factory', $this->container->get('service'));
    }

    public function testMissingDependencyIsAContainerExceptionNamingTheChain(): void
    {
        try {
            $this->container->get(NeedsInterfaceIndirectly::class);
            $this->fail('Expected a ContainerException.');
        } catch (ContainerException $e) {
            $this->assertSame(
                'Cannot resolve ' . NeedsInterfaceIndirectly::class . ' -> ' . NeedsInterface::class
                . ": Service '" . ServiceInterface::class . "' not found in container.",
                $e->getMessage()
            );
            $this->assertInstanceOf(NotFoundException::class, $e->getPrevious());
        }
    }

    public function testFactoryThatGetsAMissingIdThrowsContainerException(): void
    {
        $this->container->set('report', fn(Container $c) => $c->get('missing'));

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Cannot resolve report: Service 'missing' not found in container.");

        $this->container->get('report');
    }

    public function testFactoryThatHitsAForeignNotFoundThrowsContainerException(): void
    {
        $missing = new class ('Entry not found.') extends \Exception implements NotFoundExceptionInterface {
        };
        $this->container->set('report', fn() => throw $missing);

        try {
            $this->container->get('report');
            $this->fail('Expected a ContainerException.');
        } catch (ContainerException $e) {
            $this->assertSame('Cannot resolve report: Entry not found.', $e->getMessage());
            $this->assertSame($missing, $e->getPrevious());
        }
    }

    public function testBindingToAMissingClassThrowsContainerException(): void
    {
        // @phpstan-ignore argument.type (a binding to a class that does not exist)
        $this->container->bind('logger', 'App\\MissingLogger');

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Cannot resolve logger: Service 'App\\MissingLogger' not found in container.");

        $this->container->get('logger');
    }

    public function testUnknownOptionalDependencyTakesTheDefault(): void
    {
        $resolved = $this->container->get(NeedsOptionalService::class);

        $this->assertNull($resolved->nullable);
        $this->assertInstanceOf(DefaultService::class, $resolved->withDefault);
    }

    public function testDefaultObjectIsBuiltAnewForEachInstance(): void
    {
        $first = $this->container->get(NeedsOptionalService::class)->withDefault;
        $this->container->reset();

        $this->assertNotSame($first, $this->container->get(NeedsOptionalService::class)->withDefault);
    }

    public function testInvalidInjectFailsBeforeAnyDependencyIsBuilt(): void
    {
        $calls = 0;
        $this->container->set(ClassWithDependency::class, function () use (&$calls) {
            $calls++;

            return new ClassWithDependency(new stdClass());
        });

        try {
            $this->container->get(NeedsInjectWithoutId::class);
            $this->fail('Expected a ContainerException.');
        } catch (ContainerException $e) {
            $this->assertStringStartsWith("Invalid #[Inject] on '\$service'", $e->getMessage());
            $this->assertSame(0, $calls);
        }
    }

    public function testKnownOptionalDependencyIsResolved(): void
    {
        $service = new DefaultService();
        $this->container->set(ServiceInterface::class, fn() => $service);

        $resolved = $this->container->get(NeedsOptionalService::class);

        $this->assertSame($service, $resolved->nullable);
        $this->assertSame($service, $resolved->withDefault);
    }

    public function testOptionalDependencyThatCannotBeBuiltDoesNotFallBack(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Cannot resolve ' . NeedsOptionalBroken::class . ' -> ' . NeedsInterface::class);

        $this->container->get(NeedsOptionalBroken::class);
    }

    public function testLazyInjectionOfAnUnknownIdFailsAtInjection(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            'Cannot resolve ' . NeedsLazyInjected::class . ": Service 'dependency' not found in container."
        );

        $this->container->get(NeedsLazyInjected::class);
    }

    public function testLazyClassWithoutPropertiesIsBuiltAtOnce(): void
    {
        $calls = 0;
        $this->container->set(Stateless::class, function () use (&$calls) {
            $calls++;

            return new Stateless();
        });
        $this->container->lazy(Stateless::class);

        $service = $this->container->get(Stateless::class);

        // PHP cannot defer a class without properties, so the factory runs now rather than never.
        $this->assertSame(1, $calls);
        $this->assertInstanceOf(Stateless::class, $service);
        $this->assertNotLazy($service);
        $this->assertSame($service, $this->container->get(Stateless::class));
    }

    public function testResetDuringStatelessLazyBuildPreventsCaching(): void
    {
        $this->container->lazy(Stateless::class);
        $this->container->set(Stateless::class, static function (Container $c): Stateless {
            $c->reset();

            return new Stateless();
        });

        $first = $this->container->get(Stateless::class);
        $this->assertNotSame($first, $this->container->get(Stateless::class));
    }

    public function testStatelessLazyServiceHasOnlyOneDestructorCall(): void
    {
        $this->container->lazy(StatelessWithDestructor::class);
        $this->container->get(StatelessWithDestructor::class);
        $this->assertSame(1, StatelessWithDestructor::$instances);

        $this->container->reset();
        $this->assertSame(0, StatelessWithDestructor::$instances);
    }

    public function testLazyServiceWithDestructorAndPrivateStateIsStillDeferred(): void
    {
        $service = new class {
            private string $value = 'ready';

            public function value(): string
            {
                return $this->value;
            }

            public function __destruct()
            {
                unset($this->value);
            }
        };
        $this->container->set($service::class, fn() => $service);
        $this->container->lazy($service::class);

        $proxy = $this->container->get($service::class);
        $this->assertLazyUninitialized($proxy);
        $this->assertSame('ready', $proxy->value());
    }

    public function testDeferredResolutionKeepsItsChainAndCanBeRetried(): void
    {
        $this->container->lazy(NeedsInterface::class);
        $proxy = $this->container->get(NeedsInterface::class);
        try {
            $this->fail('Unexpectedly resolved ' . $proxy->service::class);
        } catch (ContainerException $e) {
            $this->assertStringContainsString('Cannot resolve ' . NeedsInterface::class, $e->getMessage());
            $this->assertInstanceOf(NotFoundException::class, $e->getPrevious());
        }

        $this->container->bind(ServiceInterface::class, DefaultService::class);
        $this->assertSame($this->container->get(DefaultService::class), $proxy->service);
        $this->assertSame($proxy, $this->container->get(NeedsInterface::class));
    }

    public function testLazyFactoryCannotReturnItsOwnProxy(): void
    {
        $this->container->set(DefaultService::class, fn(Container $c) => $c->get(DefaultService::class));
        $this->container->lazy(DefaultService::class);
        $proxy = $this->container->get(DefaultService::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $this->assertSame('default', $proxy->name);
    }

    public function testLazyFactoryReturningItsLazyAliasReportsTheCycle(): void
    {
        $id = DefaultService::class;
        $this->container->bind('alias', $id);
        $this->container->set($id, static fn(Container $c) => $c->get('alias'));
        $this->container->lazy('alias');
        $this->container->lazy($id);
        $alias = $this->container->get('alias');
        $this->assertInstanceOf(DefaultService::class, $alias);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Circular dependency detected: alias -> $id -> alias");
        $this->assertSame('default', $alias->name);
    }

    public function testLazyAliasForwardsToTheSharedLazyService(): void
    {
        $this->container->bind('alias', DefaultService::class);
        $this->container->lazy('alias');
        $this->container->lazy(DefaultService::class);

        $alias = $this->container->get('alias');
        $this->assertInstanceOf(DefaultService::class, $alias);
        $alias->name = 'changed';
        $this->assertSame('changed', $this->container->get(DefaultService::class)->name);
    }

    public function testReplacementFactoryCannotReturnTheEvictedProxy(): void
    {
        $this->container->lazy(DefaultService::class);
        $old = $this->container->get(DefaultService::class);
        $this->container->set(DefaultService::class, static fn() => $old);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $this->assertSame('default', $old->name);
    }

    public function testLazyFactoryCannotReturnItsOwnReplacementProxyAfterReset(): void
    {
        $calls = 0;
        $this->container->set(DefaultService::class, static function (Container $c) use (&$calls): DefaultService {
            self::assertSame(1, ++$calls, 'The replacement proxy must not restart the factory.');
            $c->reset();

            return $c->get(DefaultService::class);
        });
        $this->container->lazy(DefaultService::class);
        $proxy = $this->container->get(DefaultService::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $this->assertSame('default', $proxy->name);
    }

    public function testLazyFactoryReturningASubclassFailsOnFirstUse(): void
    {
        $this->container->set(ClassWithDependency::class, fn() => new ClassWithDependencySubclass(new stdClass()));
        $this->container->lazy(ClassWithDependency::class);
        $proxy = $this->container->get(ClassWithDependency::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            "Cannot initialize the lazy proxy for '" . ClassWithDependency::class . "': it resolved to "
            . ClassWithDependencySubclass::class
        );

        $this->assertInstanceOf(stdClass::class, $proxy->dependency);
    }

    public function testConstructorRegistersFactoriesThroughSet(): void
    {
        // @phpstan-ignore argument.type (PHP turns the numeric-string key into an int)
        $container = new Container(['1' => fn() => 'one']);

        $this->assertSame('one', $container->get('1'));

        $this->expectException(TypeError::class);
        // @phpstan-ignore argument.type (not a callable)
        new Container(['bad' => 'not a callable']);
    }

    #[DataProvider('ownIds')]
    public function testResolvesToItselfUnderItsOwnIds(string $id): void
    {
        $this->assertTrue($this->container->has($id));
        $this->assertSame($this->container, $this->container->get($id));

        // The container is not one of its cached instances, so reset() cannot drop it.
        $this->container->reset();
        $this->assertSame($this->container, $this->container->get($id));
    }

    /** @return iterable<string, array{string}> */
    public static function ownIds(): iterable
    {
        yield 'its class' => [Container::class];
        yield 'the PSR-11 interface' => [ContainerInterface::class];
        yield 'the writable interface' => [WritableContainerInterface::class];
    }

    public function testInjectsItselfIntoConstructors(): void
    {
        $resolved = $this->container->get(NeedsContainers::class);

        $this->assertSame($this->container, $resolved->container);
        $this->assertSame($this->container, $resolved->psr);
        $this->assertSame($this->container, $resolved->writable);
    }

    public function testOptionalContainerParameterTakesTheContainerNotItsDefault(): void
    {
        $resolved = $this->container->get(NeedsOptionalContainer::class);

        $this->assertSame($this->container, $resolved->nullable);
        $this->assertSame($this->container, $resolved->withDefault);
    }

    public function testConstructorMetadataRetainsNeitherContainerNorLazyDependency(): void
    {
        $container = new Container();
        $reference = WeakReference::create($container);
        $dependency = WeakReference::create($container->get(NeedsLazyDependency::class)->dependency);

        $container->reset();
        unset($container);

        $this->assertNull($dependency->get());
        $this->assertNull($reference->get());
    }

    public function testResolvingItselfLeavesNoReferenceToItself(): void
    {
        $container = new Container();
        $container->get(Container::class);
        $container->get(ContainerInterface::class);
        $reference = WeakReference::create($container);

        unset($container);

        // Freed by its reference count alone: the container is not in its own cache.
        $this->assertNull($reference->get());
    }

    #[DataProvider('ownIds')]
    public function testFactoryReplacesTheContainerUnderItsId(string $id): void
    {
        $other = new Container();
        $this->container->set($id, fn() => $other);

        $this->assertSame($other, $this->container->get($id));

        $this->container->reset();
        $this->assertSame($other, $this->container->get($id));
    }

    public function testRegisteredContainerIdsAreInjectedAsRegistered(): void
    {
        $psr = new Container();
        $this->container->set(ContainerInterface::class, fn() => $psr);

        $resolved = $this->container->get(NeedsContainers::class);

        $this->assertSame($psr, $resolved->psr);
        // The ids are independent: the others still resolve to the container.
        $this->assertSame($this->container, $resolved->container);
        $this->assertSame($this->container, $resolved->writable);
    }

    #[DataProvider('ownIds')]
    public function testBindingReplacesTheContainerUnderItsId(string $id): void
    {
        $this->container->bind($id, stdClass::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage("Service '$id' is stdClass, not an instance of $id.");

        $this->container->get($id);
    }

    public function testInterfaceBoundToARegisteredContainerClassResolvesThroughTheBinding(): void
    {
        $other = new Container();
        $this->container->set(Container::class, fn() => $other);
        $this->container->bind(ContainerInterface::class, Container::class);

        $this->assertSame($other, $this->container->get(ContainerInterface::class));
    }

    public function testIdBoundToTheContainerClassResolvesToTheContainer(): void
    {
        $this->container->bind('app', Container::class);

        $this->assertSame($this->container, $this->container->get('app'));
    }

    #[DataProvider('ownIds')]
    public function testLazyIdOfTheContainerIsTheContainerItself(string $id): void
    {
        $this->container->lazy($id);

        // The container is already built: there is nothing to defer, so no proxy stands in for it.
        $this->assertSame($this->container, $this->container->get($id));
    }

    public function testLazyAttributeOnAContainerParameterInjectsTheContainerItself(): void
    {
        $resolved = $this->container->get(NeedsLazyContainers::class);

        $this->assertSame($this->container, $resolved->container);
        $this->assertSame($this->container, $resolved->psr);
        $this->assertSame($this->container, $resolved->writable);
    }

    public function testLazyAppliesToAContainerIdOnceItIsRegistered(): void
    {
        $other = new Container();
        $other->set('marker', fn() => 'other');
        $this->container->set(Container::class, fn() => $other);
        $this->container->lazy(Container::class);

        $proxy = $this->container->get(Container::class);

        $this->assertLazyUninitialized($proxy);
        $this->assertSame('other', $proxy->get('marker'));
    }

    public function testInjectOnAContainerParameterTakesTheEntryOfItsId(): void
    {
        $inner = new Container();
        $this->container->set('container', fn() => $inner);

        $this->assertSame($inner, $this->container->get(NeedsInjectedContainer::class)->container);
    }

    public function testInjectOnAContainerParameterDoesNotFallBackToTheContainer(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage(
            'Cannot resolve ' . NeedsInjectedContainer::class . ": Service 'container' not found in container."
        );

        $this->container->get(NeedsInjectedContainer::class);
    }

    public function testInjectWithLazyOnAContainerParameterProxiesTheEntryOfItsId(): void
    {
        $inner = new Container();
        $inner->set('marker', fn() => 'inner');
        $this->container->set('container', fn() => $inner);

        $resolved = $this->container->get(NeedsLazyInjectedContainer::class);

        // With no binding, the interface resolves to the container, so the proxy is of its class.
        $this->assertInstanceOf(Container::class, $resolved->container);
        $this->assertLazyUninitialized($resolved->container);
        $this->assertSame('inner', $resolved->container->get('marker'));
    }
}
