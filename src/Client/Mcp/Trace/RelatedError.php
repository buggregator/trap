<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Trace;

use Buggregator\Trap\Client\Mcp\Exception\McpException;
use Buggregator\Trap\Client\Mcp\Exception\ProtocolError;
use Buggregator\Trap\Client\Mcp\Internal\Data;

/**
 * A Sentry error of a trace.
 */
final class RelatedError
{
    /**
     * @internal Built by the client.
     *
     * @param non-empty-string $uuid The event of the error, for {@see \Buggregator\Trap\Client\Mcp::event()}.
     * @param string|null $spanId The span it was raised in, when the SDK tells it.
     * @param ErrorFrame|null $frame The innermost frame of the application, else the innermost one; null without a
     *        stack trace.
     * @param float|null $timestamp Unix seconds, the microseconds as the fraction.
     */
    public function __construct(
        public readonly string $uuid,
        public readonly ?string $spanId,
        public readonly ?string $exceptionType,
        public readonly ?string $exceptionValue,
        public readonly ?ErrorFrame $frame,
        public readonly ?float $timestamp,
    ) {}

    /**
     * @internal
     *
     * @param array<array-key, mixed> $data
     *
     * @throws McpException
     */
    public static function fromArray(array $data): self
    {
        $where = 'a related error';
        $uuid = Data::string($data, 'uuid', $where);
        $uuid === '' and throw new ProtocolError('A related error has an empty `uuid`.');
        $frame = Data::optionalArray($data, 'frame', $where);

        return new self(
            $uuid,
            Data::optionalString($data, 'span_id', $where),
            Data::optionalString($data, 'exception_type', $where),
            Data::optionalString($data, 'exception_value', $where),
            $frame === null ? null : new ErrorFrame(
                Data::string($frame, 'file', 'the frame of an error'),
                Data::optionalInt($frame, 'line', 'the frame of an error'),
                Data::optionalString($frame, 'function', 'the frame of an error'),
            ),
            Data::optionalFloat($data, 'timestamp', $where),
        );
    }
}
