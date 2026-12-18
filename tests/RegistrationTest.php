<?php

declare(strict_types=1);

namespace Solo\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Solo\Container\Container;
use Solo\Container\Exceptions\ContainerException;
use Solo\Tests\Fixtures\ClassWithDependency;
use Solo\Tests\Fixtures\ClassWithDependencySubclass;
use Solo\Tests\Fixtures\DefaultService;
use Solo\Tests\Fixtures\NeedsInterface;
use Solo\Tests\Fixtures\ServiceInterface;
use stdClass;

final class RegistrationTest extends TestCase
{
    public function testReplacingAFactoryUpdatesBindingsButKeepsExistingConsumers(): void
    {
        $container = new Container();
        $container->bind('alias', ServiceInterface::class);
        $container->bind(ServiceInterface::class, DefaultService::class);
        $first = $container->get('alias');
        $consumer = $container->get(NeedsInterface::class);

        $replacement = new DefaultService('new');
        $container->set(DefaultService::class, fn() => $replacement);

        self::assertSame($replacement, $container->get('alias'));
        self::assertSame($replacement, $container->get(ServiceInterface::class));
        self::assertSame($consumer, $container->get(NeedsInterface::class));
        self::assertSame($first, $consumer->service);
    }

    public function testReplacingAnIntermediateBindingUpdatesAnUninitializedLazyAlias(): void
    {
        $container = new Container();
        $container->bind('alias', ClassWithDependency::class);
        $container->lazy('alias');
        $before = $container->get('alias');

        $container->bind(ClassWithDependency::class, ClassWithDependencySubclass::class);
        $after = $container->get('alias');

        self::assertNotSame($before, $after);
        self::assertInstanceOf(ClassWithDependencySubclass::class, $after);
        self::assertSame($container->get(stdClass::class), $after->dependency);
    }

    public function testMakingTheTargetLazyUpdatesItsAliasesOnly(): void
    {
        $container = new Container();
        $container->bind('alias', DefaultService::class);
        $container->bind('other', ClassWithDependency::class);
        $container->lazy('other');
        $other = $container->get('other');
        $first = $container->get('alias');

        $container->lazy(DefaultService::class);

        $proxy = $container->get(DefaultService::class);
        self::assertNotSame($first, $proxy);
        self::assertTrue((new ReflectionClass($proxy))->isUninitializedLazyObject($proxy));
        self::assertSame($proxy, $container->get('alias'));
        self::assertSame($other, $container->get('other'));
    }

    public function testLazyAliasesFollowAReplacementThroughAnUnresolvedInterface(): void
    {
        $container = new Container();
        $container->bind(ServiceInterface::class, DefaultService::class);
        $container->bind('first', ServiceInterface::class);
        $container->bind('second', ServiceInterface::class);
        $container->lazy('first');
        $container->lazy('second');

        $first = $container->get('first');
        $second = $container->get('second');
        $container->set(DefaultService::class, static fn() => new DefaultService('replacement'));

        foreach (['first' => $first, 'second' => $second] as $id => $oldProxy) {
            $proxy = $container->get($id);
            self::assertNotSame($oldProxy, $proxy);
            self::assertInstanceOf(DefaultService::class, $proxy);
            self::assertSame('replacement', $proxy->name);
        }
    }

    public function testABindingCycleCannotReuseAnEarlierInstance(): void
    {
        $container = new Container();
        $container->bind(ClassWithDependency::class, ClassWithDependencySubclass::class);
        $container->get(ClassWithDependency::class);
        $container->bind(ClassWithDependencySubclass::class, ClassWithDependency::class);

        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $container->get(ClassWithDependency::class);
    }

    public function testAFactoryCanReplaceItselfForTheNextLookup(): void
    {
        $container = new Container();
        $container->bind('alias', DefaultService::class);
        $container->set(DefaultService::class, static function (Container $c): DefaultService {
            $c->set(DefaultService::class, static fn() => new DefaultService('replacement'));

            return new DefaultService('first');
        });

        self::assertEquals(new DefaultService('first'), $container->get('alias'));
        self::assertEquals(new DefaultService('replacement'), $container->get('alias'));
        self::assertSame($container->get(DefaultService::class), $container->get('alias'));
    }

    public function testResetDuringResolutionDiscardsTheWholePendingChain(): void
    {
        $container = new Container();
        $container->set('inner', static function (Container $c): stdClass {
            $c->reset();

            return new stdClass();
        });
        $container->set('outer', static fn(Container $c) => $c->get('inner'));

        $first = $container->get('outer');
        self::assertNotSame($first, $container->get('outer'));
        self::assertNotSame($first, $container->get('inner'));
    }

    public function testAFactoryMayRegisterAnotherServiceWithoutLosingItsOwnInstance(): void
    {
        $container = new Container();
        $container->set('outer', static function (Container $c): stdClass {
            $c->set('inner', static fn() => new stdClass());

            return new stdClass();
        });

        self::assertSame($container->get('outer'), $container->get('outer'));
    }
}
