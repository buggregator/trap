<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mailer\Mcp;

use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Pattern;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Server\Event\EventStore;

/**
 * The links and codes of one caught mail, by {@see MailText}.
 *
 * @internal
 */
final class ExtractFromMail implements Tool
{
    public function __construct(
        private readonly EventStore $store,
    ) {}

    #[\Override]
    public function name(): string
    {
        return 'smtp_extract';
    }

    #[\Override]
    public function title(): string
    {
        return 'Extract links and codes from a mail';
    }

    #[\Override]
    public function description(): string
    {
        return 'Every link and every code (one-time password, confirmation number) of one caught mail, such as the '
            . 'link that confirms an address. Links come from the HTML with their text, then from the plain text, '
            . 'each URL once. Codes are what `code_pattern` matches in the plain text and in the text the HTML '
            . 'shows, without its title, styles, scripts, comments and URLs; by default 4 to 8 digits in a row, so a year or a '
            . 'price of 4 digits is found too: narrow the pattern for such a mail. Take the UUID from `events_list` '
            . 'or `events_wait` with `type: smtp`.';
    }

    #[\Override]
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'uuid' => [
                    'type' => 'string',
                    'minLength' => 1,
                    'description' => 'The UUID of the mail event.',
                ],
                'code_pattern' => [
                    'type' => 'string',
                    'default' => MailText::CODE_PATTERN,
                    'description' => 'A PCRE regular expression without delimiters for the codes, such as '
                        . '`[A-Z0-9]{6}`; each whole match is a code. Empty takes the default.',
                ],
            ],
            'required' => ['uuid'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function outputSchema(): ?array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'properties' => [
                'uuid' => $string,
                'subject' => $string,
                'links' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'url' => $string,
                            'text' => $string + ['description' => 'The text of an HTML link; left out when empty.'],
                            'source' => ['type' => 'string', 'enum' => ['html', 'text']],
                        ],
                        'required' => ['url', 'source'],
                        'additionalProperties' => false,
                    ],
                ],
                'codes' => ['type' => 'array', 'items' => $string],
            ],
            'required' => ['uuid', 'subject', 'links', 'codes'],
            'additionalProperties' => false,
        ];
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * @return array{uuid: non-empty-string, subject: string, links: list<array>, codes: list<string>}
     */
    #[\Override]
    public function call(array $arguments): array
    {
        /** @var mixed $uuid */
        $uuid = $arguments['uuid'] ?? null;
        \is_string($uuid) && $uuid !== '' or throw new \InvalidArgumentException('`uuid` must be a non-empty string.');
        /** @var mixed $source */
        $source = $arguments['code_pattern'] ?? '';
        \is_string($source) or throw new \InvalidArgumentException('`code_pattern` must be a string.');
        $source === '' and $source = MailText::CODE_PATTERN;
        $pattern = Pattern::compile($source, 'code_pattern');

        $event = $this->store->record($uuid)?->event;
        $event !== null && $event->type === 'smtp' && \is_array($event->payload) or throw ToolError::notFound(
            "No mail with UUID `$uuid`: it may have been deleted, or the event is not a mail. Call `events_list` "
            . 'with `type: smtp` for the current UUIDs.',
        );
        $payload = $event->payload;
        $mail = new MailText(self::string($payload['text'] ?? null), self::string($payload['html'] ?? null));

        return [
            'uuid' => $event->uuid,
            'subject' => self::string($payload['subject'] ?? null),
            'links' => $mail->links(),
            'codes' => $mail->codes($pattern, 'code_pattern'),
        ];
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
