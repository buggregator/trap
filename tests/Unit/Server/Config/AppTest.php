<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Server\Config;

use Buggregator\Trap\Server\Application\Config\Internal\ConfigInflector;
use Buggregator\Trap\Server\Config\App;
use Internal\Container\ObjectContainer;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(App::class)]
final class AppTest
{
    public function testHttpMaxBodySizeDefaultsTo128M(): void
    {
        $config = self::inflect([]);

        Assert::same($config->httpMaxBodySize, '128M');
    }

    public function testHttpMaxBodySizeIsReadFromEnv(): void
    {
        $config = self::inflect(['TRAP_HTTP_MAX_BODY_SIZE' => '1G']);

        Assert::same($config->httpMaxBodySize, '1G');
    }

    public function testHttpMaxBodySizeIsReadFromFormerEnvName(): void
    {
        $config = self::inflect(['TRAP_HTTP_MAX_INFLATED_SIZE' => '1G']);

        Assert::same($config->httpMaxBodySize, '1G');
    }

    /**
     * @param array<string, string> $env
     */
    private static function inflect(array $env): App
    {
        $config = new App();
        (new ConfigInflector(env: $env))->inflect($config, new ObjectContainer());

        return $config;
    }
}
