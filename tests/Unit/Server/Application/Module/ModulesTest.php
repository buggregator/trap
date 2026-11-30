<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Application\Module;

use Buggregator\Trap\Module\Csp\Http\CspTrap;
use Buggregator\Trap\Module\Html\Http\HtmlTrap;
use Buggregator\Trap\Module\HttpDump\Http\DebugPage;
use Buggregator\Trap\Module\HttpDump\Http\Dump;
use Buggregator\Trap\Module\Mailer\Traffic\Dispatcher as MailerDispatcher;
use Buggregator\Trap\Module\Mcp\Http\TokenGuard;
use Buggregator\Trap\Module\Monolog\Traffic\Dispatcher as MonologDispatcher;
use Buggregator\Trap\Module\Profiler\Config\Phpspy;
use Buggregator\Trap\Module\Profiler\Config\SPX;
use Buggregator\Trap\Module\Profiler\Config\XDebug;
use Buggregator\Trap\Module\Profiler\Config\XHProf;
use Buggregator\Trap\Module\Profiler\Http\PprofTrap;
use Buggregator\Trap\Module\Profiler\Http\SpeedscopeTrap;
use Buggregator\Trap\Module\Profiler\Http\SPXTrap;
use Buggregator\Trap\Module\Profiler\Http\StacksTrap;
use Buggregator\Trap\Module\Profiler\Http\XDebugTrap;
use Buggregator\Trap\Module\Profiler\Http\XHProfTrap;
use Buggregator\Trap\Module\Profiler\Module as ProfilerModule;
use Buggregator\Trap\Module\Profiler\Traffic\BlackfireDispatcher;
use Buggregator\Trap\Module\Ray\Http\RayTrap;
use Buggregator\Trap\Module\Sentry\Http\CronTrap;
use Buggregator\Trap\Module\Sentry\Http\SentryTrap;
use Buggregator\Trap\Module\Tracing\Http\OtlpTrap;
use Buggregator\Trap\Module\VarDumper\Traffic\Dispatcher as VarDumperDispatcher;
use Buggregator\Trap\Module\XDebug\Traffic\Dispatcher as XDebugDispatcher;
use Buggregator\Trap\Module\XDebugTrace\Config\TraceDirectory;
use Buggregator\Trap\Module\XDebugTrace\Http\TraceTrap;
use Buggregator\Trap\Server\Application\Module\Module;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Handler\Http\ProvidesHttpMiddlewares;
use Buggregator\Trap\Server\Service\FilesObserver\ProvidesFileObservers;
use Buggregator\Trap\Server\Traffic\ProvidesDispatchers;
use Buggregator\Trap\Tests\Unit\Server\Application\Module\Stub\Dispatching;
use Buggregator\Trap\Tests\Unit\Server\Application\Module\Stub\DispatchingAndHandling;
use Buggregator\Trap\Tests\Unit\Server\Application\Module\Stub\Handling;
use Buggregator\Trap\Tests\Unit\Server\Application\Module\Stub\Plain;
use Internal\Container\ObjectContainer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(Modules::class)]
#[Covers(ProfilerModule::class)]
#[Test]
final class ModulesTest
{
    public function testFiltersByInterfaceKeepingListOrder(): void
    {
        $modules = $this->modules([Handling::class, Plain::class, DispatchingAndHandling::class, Dispatching::class]);

        Assert::same(
            self::classes($modules->implementing(ProvidesDispatchers::class)),
            [DispatchingAndHandling::class, Dispatching::class],
        );
        Assert::same(
            self::classes($modules->implementing(ProvidesHttpMiddlewares::class)),
            [Handling::class, DispatchingAndHandling::class],
        );
        Assert::same(
            self::classes($modules->implementing(Module::class)),
            [Handling::class, Plain::class, DispatchingAndHandling::class, Dispatching::class],
        );
    }

    public function testOrderFollowsTheList(): void
    {
        $modules = $this->modules([Dispatching::class, DispatchingAndHandling::class]);
        $reversed = $this->modules([DispatchingAndHandling::class, Dispatching::class]);

        Assert::same(
            self::classes($modules->implementing(ProvidesDispatchers::class)),
            [Dispatching::class, DispatchingAndHandling::class],
        );
        Assert::same(
            self::classes($reversed->implementing(ProvidesDispatchers::class)),
            [DispatchingAndHandling::class, Dispatching::class],
        );
    }

    public function testNoModuleImplementsTheInterface(): void
    {
        Assert::same($this->modules([Plain::class])->implementing(ProvidesDispatchers::class), []);
    }

    public function testListAndManifestsAreContainerServices(): void
    {
        $container = new ObjectContainer();

        $modules = $container->get(Modules::class);

        Assert::same($container->get(Modules::class), $modules);
        Assert::same($modules->implementing(ProvidesDispatchers::class)[0], $container->get(\Buggregator\Trap\Module\VarDumper\Module::class));
    }

    /**
     * Pins the order the server applies the module contributions in.
     */
    public function testServerModulesProvideInOrder(): void
    {
        $modules = (new ObjectContainer())->get(Modules::class);

        $dispatchers = $middlewares = $configs = [];
        foreach ($modules->implementing(ProvidesDispatchers::class) as $module) {
            $dispatchers = [...$dispatchers, ...$module->dispatchers()];
        }
        foreach ($modules->implementing(ProvidesHttpMiddlewares::class) as $module) {
            $middlewares = [...$middlewares, ...$module->httpMiddlewares()];
        }
        foreach ($modules->implementing(ProvidesFileObservers::class) as $module) {
            $configs = [...$configs, ...$module->fileObserverConfigs()];
        }

        Assert::same($dispatchers, [VarDumperDispatcher::class, MailerDispatcher::class, MonologDispatcher::class, BlackfireDispatcher::class, XDebugDispatcher::class]);
        Assert::same(
            $middlewares,
            [
                TokenGuard::class,
                RayTrap::class,
                SentryTrap::class,
                CronTrap::class,
                XHProfTrap::class,
                XDebugTrap::class,
                SpeedscopeTrap::class,
                PprofTrap::class,
                SPXTrap::class,
                StacksTrap::class,
                TraceTrap::class,
                OtlpTrap::class,
                HtmlTrap::class,
                CspTrap::class,
                DebugPage::class,
                Dump::class,
            ],
        );
        Assert::same($configs, [XHProf::class, XDebug::class, SPX::class, Phpspy::class, TraceDirectory::class]);
    }

    /**
     * @param list<object> $objects
     * @return list<class-string>
     */
    private static function classes(array $objects): array
    {
        return \array_map(static fn(object $object): string => $object::class, $objects);
    }

    /**
     * @param list<class-string<Module>> $list
     */
    private function modules(array $list): Modules
    {
        return (new ObjectContainer())->make(Modules::class, ['list' => $list]);
    }
}
