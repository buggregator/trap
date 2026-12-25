<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Message;

/**
 * A JSON answer with a status of its own, as `GET /api/assert/no-errors` gives `fail_status` with its report.
 *
 * @internal
 */
final class Answer implements \JsonSerializable, HttpCode
{
    /**
     * @param array<array-key, mixed> $body
     */
    public function __construct(
        public readonly array $body,
        public readonly int $code = 200,
    ) {}

    #[\Override]
    public function httpCode(): int
    {
        return $this->code;
    }

    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->body;
    }
}
