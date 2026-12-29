<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Sender;

use Buggregator\Trap\Module\Frontend\Config\Api as Config;
use Buggregator\Trap\Module\Frontend\Http\Api;
use Buggregator\Trap\Module\Frontend\Sender\ApiSender;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Bootstrap;
use Buggregator\Trap\Server\Logger;
use Internal\Container\Container;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ApiSender::class)]
final class ApiSenderTest
{
    public function testServesEveryPortByDefault(): void
    {
        $container = self::container();

        $endpoint = $container->get(ApiSender::class)->httpEndpoint();

        Assert::null($endpoint->port);
        Assert::null($endpoint->host);
        Assert::same($endpoint->middlewares, [$container->get(Api::class)]);
        Assert::same($endpoint->handlers, []);
    }

    #[DataSet([[], ['api' => '9000'], '', 9000], 'option')]
    #[DataSet([['TRAP_API_PORT' => '9001'], [], '', 9001], 'variable')]
    #[DataSet([[], [], '<trap><api port="9002"/></trap>', 9002], 'trap.xml')]
    #[DataSet([[], ['api' => '1'], '', 1], 'lowest')]
    #[DataSet([[], ['api' => '65535'], '', 65535], 'highest')]
    public function testServesTheOnePortItIsGiven(array $environment, array $options, string $xml, int $port): void
    {
        $sender = self::container($environment, $options, $xml)->get(ApiSender::class);

        Assert::same($sender->httpEndpoint()->port, $port);
    }

    #[DataSet([[], null], 'every port')]
    #[DataSet([['api' => '9000'], '0.0.0.0'], 'one port')]
    public function testTakesItsHostOnlyOnItsOwnPort(array $options, ?string $host): void
    {
        $sender = self::container(['TRAP_API_HOST' => '0.0.0.0'], $options)->get(ApiSender::class);

        Assert::same($sender->httpEndpoint()->host, $host);
    }

    public function testHostIsTakenFromTrapXml(): void
    {
        $sender = self::container([], ['api' => '9000'], '<trap><api host="::1"/></trap>')->get(ApiSender::class);

        Assert::same($sender->httpEndpoint()->host, '::1');
    }

    #[DataSet(['0'])]
    #[DataSet(['65536'])]
    #[DataSet(['-1'])]
    #[DataSet(['abc'])]
    #[DataSet(['8001x'])]
    #[DataSet(['1e3'])]
    #[DataSet(['08001'])]
    public function testRefusesWhatIsNoPort(string $port): never
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage("Invalid HTTP API port `$port`. It must be a number in range 1-65535.");

        $container = self::container(options: ['api' => $port]);

        new ApiSender($container->get(Api::class), $container->get(Config::class), $container->get(Logger::class));
    }

    #[DataSet([[], '0.0.0.0', 'HTTP API: each port of Trap on 0.0.0.0 listens beyond the loopback', true], 'every port')]
    #[DataSet([['api' => '9000'], '::', 'HTTP API: http://[::]:9000 listens beyond the loopback', false], 'one port')]
    public function testWarnsOfHostBeyondLoopback(array $options, string $host, string $warning, bool $advice): void
    {
        $output = new BufferedOutput();

        self::container(options: $options, output: $output)->get(ApiSender::class)->listensOn($host);

        $text = $output->fetch();

        Assert::string($text)->contains($warning)->contains('drive the Xdebug debugger');
        Assert::same(\str_contains($text, '`--api=<port>` keeps it to one port'), $advice);
    }

    #[DataSet(['127.0.0.1'], 'IPv4 loopback')]
    #[DataSet(['[::1]'], 'IPv6 loopback')]
    #[DataSet(['localhost'], 'localhost')]
    public function testDoesNotWarnOfLoopback(string $host): void
    {
        $output = new BufferedOutput();

        self::container(output: $output)->get(ApiSender::class)->listensOn($host);

        Assert::same($output->fetch(), '');
    }

    /**
     * @param array<non-empty-string, string> $environment
     * @param array<non-empty-string, string> $options
     */
    private static function container(
        array $environment = [],
        array $options = [],
        string $xml = '',
        ?BufferedOutput $output = null,
    ): Container {
        $container = Bootstrap::init()->withConfig(
            xml: $xml === '' ? null : "<?xml version=\"1.0\"?>$xml",
            inputOptions: $options,
            environment: $environment,
        )->finish();
        $container->set(new Modules($container));
        $container->set(new Logger($output));

        return $container;
    }
}
