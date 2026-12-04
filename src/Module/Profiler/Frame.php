<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Profiler;

use Buggregator\Trap\Server\Event\Snapshot;
use Buggregator\Trap\Server\Proto\Frame as ProtoFrame;
use Buggregator\Trap\Support\Json;

/**
 * @psalm-import-type PayloadInput from Frame\Payload
 *
 * @internal
 * @psalm-internal Buggregator
 */
class Frame extends ProtoFrame implements Snapshot
{
    public const TYPE = 'profiler';

    final public function __construct(
        public readonly Frame\Payload $payload,
        \DateTimeImmutable $time = new \DateTimeImmutable(),
    ) {
        parent::__construct(self::TYPE, $time);
    }

    #[\Override]
    public static function fromString(string $payload, \DateTimeImmutable $time): static
    {
        /** @var PayloadInput $data */
        $data = Json::decode($payload);

        return new static(Frame\Payload::fromArray($data), $time);
    }

    /**
     * @throws \JsonException
     */
    public function __toString(): string
    {
        return Json::encode($this->payload->jsonSerialize() + ['']);
    }
}
