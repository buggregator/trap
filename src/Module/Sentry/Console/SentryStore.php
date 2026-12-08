<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Console;

use Buggregator\Trap\Module\Console\Renderer;
use Buggregator\Trap\Module\Console\Support\Common;
use Buggregator\Trap\Module\Sentry\Frame\SentryStore as SentryStoreFrame;
use Buggregator\Trap\Module\Sentry\Telemetry\ItemReader;
use Buggregator\Trap\Server\Proto\Frame;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @implements Renderer<SentryStoreFrame>
 *
 * @internal
 */
final class SentryStore implements Renderer
{
    #[\Override]
    public function isSupport(Frame $frame): bool
    {
        return $frame instanceof SentryStoreFrame;
    }

    #[\Override]
    public function render(OutputInterface $output, Frame $frame): void
    {
        \assert($frame instanceof SentryStoreFrame);

        Common::renderHeader1($output, 'SENTRY');

        try {
            Header::renderMessageHeader($output, $frame->message + ['timestamp' => $frame->time->format('U.u')]);
            if (!ItemReader::isTransaction($frame->message) || !TraceLine::render($output, 'transaction', $frame->message)) {
                Header::renderMessage($output, $frame->message);
                Exceptions::render($output, Exceptions::of($frame->message['exception'] ?? null));
            }
        } catch (\Throwable $e) {
            $output->writeln(['<fg=red>Render error</>', $e->getMessage()]);
        }
    }
}
