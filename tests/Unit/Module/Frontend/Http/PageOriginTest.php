<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Http;

use Buggregator\Trap\Module\Frontend\Http\PageOrigin;
use Nyholm\Psr7\ServerRequest;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Test;

#[Covers(PageOrigin::class)]
#[Test]
final class PageOriginTest
{
    /**
     * @param array<non-empty-string, string> $headers
     */
    #[DataSet([['Host' => '127.0.0.1:8000']], 'a client other than a browser')]
    #[DataSet([['Host' => '127.0.0.1:8000', 'Origin' => 'http://127.0.0.1:8000', 'Sec-Fetch-Site' => 'same-origin']], 'the UI')]
    #[DataSet([['Host' => 'trap:8000', 'Origin' => 'https://trap.example.com', 'Sec-Fetch-Site' => 'same-origin']], 'the UI behind a proxy that rewrites the Host')]
    #[DataSet([['Host' => '192.168.1.5:8000', 'Origin' => 'http://192.168.1.5:8000']], 'the UI on a LAN IP')]
    #[DataSet([['Host' => 'TRAP.local', 'Origin' => 'http://trap.local']], 'the UI on the default port')]
    #[DataSet([['Host' => '[::1]:8000', 'Origin' => 'http://[::1]:8000']], 'the UI on IPv6')]
    public function testAllows(array $headers): void
    {
        Assert::null(PageOrigin::refusal(new ServerRequest('GET', '/', $headers)));
    }

    /**
     * @param array<non-empty-string, string> $headers
     */
    #[DataSet([['Host' => '127.0.0.1:8000', 'Origin' => 'null', 'Sec-Fetch-Site' => 'cross-site'], 'origin_null'], 'a sandboxed frame')]
    #[DataSet([['Host' => '127.0.0.1:8000', 'Origin' => 'https://evil.test', 'Sec-Fetch-Site' => 'cross-site'], 'origin_foreign'], 'another site')]
    #[DataSet([['Host' => 'localhost:8000', 'Origin' => 'http://localhost:3000', 'Sec-Fetch-Site' => 'same-site'], 'origin_foreign'], 'another port of the host')]
    #[DataSet([['Host' => '192.168.1.5:8000', 'Origin' => 'http://evil.test'], 'origin_foreign'], 'another site to a LAN IP')]
    #[DataSet([['Host' => '192.168.1.5:8000', 'Origin' => 'http://192.168.1.5:3000'], 'origin_foreign'], 'another port of a LAN IP')]
    #[DataSet([['Host' => '192.168.1.5:8000', 'Origin' => 'http://192.168.1.5:8000.evil.test'], 'origin_foreign'], 'a host that starts as the UI')]
    #[DataSet([['Origin' => 'http://127.0.0.1:8000'], 'origin_foreign'], 'no Host')]
    public function testRefuses(array $headers, string $code): void
    {
        $response = PageOrigin::refusal(new ServerRequest('GET', '/', $headers));

        Assert::notNull($response);
        Assert::same($response->getStatusCode(), 403);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same(\json_decode((string) $response->getBody(), true)['code'], $code);
    }
}
