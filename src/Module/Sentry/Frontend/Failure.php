<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend;

use Buggregator\Trap\Module\Sentry\Frontend\Api\ErrorEvent;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\FailureDetector;

/**
 * A Sentry error of any level but `debug`, `info`, `log` and `warning`, as Buggregator Server reads it: no level is
 * `error`, an unknown one counts. Transactions and user feedback are no errors.
 *
 * @internal
 */
final class Failure implements FailureDetector
{
    private const CLEAN = ['debug', 'info', 'log', 'warning'];

    /**
     * @return non-empty-string|null The thrown exception as `Type: message`, else the message of the event.
     */
    #[\Override]
    public function failure(Event $event): ?string
    {
        $error = ErrorEvent::fromEvent($event);
        if ($error === null || \in_array(\strtolower($error->level), self::CLEAN, true)) {
            return null;
        }

        // Without an exception the value is the message
        $line = \trim("{$error->type}: {$error->value}", ': ');
        $line === '' and $line = $error->message;

        return $line === '' ? 'Sentry error without a message' : $line;
    }
}
