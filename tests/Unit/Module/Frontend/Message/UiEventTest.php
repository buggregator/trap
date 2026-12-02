<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend\Message;

use Buggregator\Trap\Module\Frontend\Message\UiEvent;
use Buggregator\Trap\Server\Event\Event;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Covers(UiEvent::class)]
#[Test]
final class UiEventTest
{
    public function testEventWithReplaceKeyAndStickyCarriesThem(): void
    {
        $data = (new UiEvent(new Event('a', 'monolog', [], 1.0, replaceKey: 'health', sticky: true)))->jsonSerialize();

        Assert::same($data['replace_key'], 'health');
        Assert::same($data['is_sticky'], true);
    }

    public function testPlainEventHasNeither(): void
    {
        $data = (new UiEvent(new Event('a', 'monolog', [], 1.0)))->jsonSerialize();

        Assert::false(isset($data['replace_key']));
        Assert::false(isset($data['is_sticky']));
    }
}
