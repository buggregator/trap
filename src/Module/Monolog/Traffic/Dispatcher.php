<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Monolog\Traffic;

use Buggregator\Trap\Module\Monolog\Frame;
use Buggregator\Trap\Server\Traffic\Dispatcher as DispatcherInterface;
use Buggregator\Trap\Server\Traffic\StreamClient;

/**
 * @internal
 * @psalm-internal Buggregator\Trap
 */
final class Dispatcher implements DispatcherInterface
{
    /**
     * @throws \JsonException
     */
    #[\Override]
    public function dispatch(StreamClient $stream): iterable
    {
        while (!$stream->isFinished()) {
            $line = \trim($stream->fetchLine());
            if ($line === '') {
                continue;
            }

            // The time of the record, not of the connection: a worker keeps one open for hours
            yield new Frame((array) \json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        }
    }

    #[\Override]
    public function detect(string $data, float $silence): ?bool
    {
        $prefix = '{"message":';
        if (\strlen($data) < \strlen($prefix) && \substr($prefix, 0, \strlen($data)) === $data) {
            return null;
        }

        return \str_starts_with($data, $prefix);
    }
}
