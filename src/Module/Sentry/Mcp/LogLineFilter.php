<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Mcp;

use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\Tool\TextSearch;
use Buggregator\Trap\Module\Mcp\Tool\Time;
use Buggregator\Trap\Module\Mcp\Tool\TimeRange;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogFilter;
use Buggregator\Trap\Module\Sentry\Frontend\Api\LogLine;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;

/**
 * Which log lines `logs_list` and `logs_wait` take: the log filter of the MCP contract. A condition that takes
 * nothing, as an empty string or an empty list, fails.
 *
 * @internal
 */
final class LogLineFilter
{
    /** The arguments of the filter, in the order of the input schema. */
    public const ARGUMENTS = [
        'source', 'level', 'channel', 'service', 'trace_id', 'span_id', 'project', 'from', 'to', 'search', 'regex',
    ];

    /**
     * @param list<non-empty-string> $sources Any source when empty.
     * @param list<non-empty-string> $levels Any level when empty.
     * @param non-empty-string|null $traceId In lower case.
     * @param list<non-empty-string> $projects Any project when empty.
     */
    private function __construct(
        private readonly array $sources,
        private readonly array $levels,
        private readonly ?string $channel,
        private readonly ?string $service,
        private readonly ?string $traceId,
        private readonly ?string $spanId,
        private readonly array $projects,
        private readonly TimeRange $time,
        private readonly ?TextMatch $search,
    ) {}

    /**
     * @return array<non-empty-string, array<non-empty-string, mixed>> Properties of the input schema.
     */
    public static function schema(): array
    {
        $list = static fn(array $values, string $description): array => [
            'description' => $description,
            'anyOf' => [
                ['type' => 'string', 'minLength' => 1],
                ['type' => 'array', 'items' => ['type' => 'string', 'enum' => $values], 'minItems' => 1],
            ],
        ];
        $string = ['type' => 'string', 'minLength' => 1];

        return [
            'source' => $list(
                LogFilter::SOURCES,
                'Only the lines of this source or of any of these: `monolog`, `sentry`, `otel`, in any case; a list '
                . 'or a comma list.',
            ),
            'level' => $list(
                LogLine::LEVELS,
                'Only the lines of this level or of any of these: `trace`, `debug`, `info`, `warn`, `error`, `fatal`, '
                . 'in any case; a list or a comma list.',
            ),
            'channel' => $string + ['description' => 'Only the Monolog records of this channel, as sent.'],
            'service' => $string + ['description' => 'Only the Sentry and OpenTelemetry logs of this service, as sent.'],
            'trace_id' => $string + [
                'description' => 'Only the lines of this trace, the logs of one request; the ID in any case.',
            ],
            'span_id' => $string + [
                'description' => 'Only the lines of this span; it leaves out Monolog records, which have no span.',
            ],
            'project' => [
                'description' => \sprintf(
                    'Only the lines of this project or of any of these; data sent without one belongs to `%s`.',
                    Event::DEFAULT_PROJECT,
                ),
                'anyOf' => [
                    ['type' => 'string', 'minLength' => 1],
                    ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'minItems' => 1],
                ],
            ],
            'from' => Time::schema('Only the lines made at this time or later; a line without a time is left out.'),
            'to' => Time::schema('Only the lines made at this time or earlier; a line without a time is left out.'),
            ...TextSearch::schema(
                'lines with, in the message or in a string or number value of the attributes (not a key),',
            ),
        ];
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @param float $now Unix time in seconds the durations of `from` and `to` count back from.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArguments(array $arguments, float $now): self
    {
        $traceId = self::string($arguments, 'trace_id');
        /** @var list<non-empty-string> $projects */
        $projects = Arguments::strings($arguments, 'project', nonEmpty: true);

        return new self(
            sources: self::list($arguments, 'source', LogFilter::SOURCES),
            levels: self::list($arguments, 'level', LogLine::LEVELS),
            channel: self::string($arguments, 'channel', trim: true),
            service: self::string($arguments, 'service', trim: true),
            traceId: $traceId === null ? null : \strtolower($traceId),
            spanId: self::string($arguments, 'span_id'),
            projects: \array_values(\array_unique($projects)),
            time: Time::range($arguments, $now),
            search: TextSearch::fromArguments($arguments),
        );
    }

    /**
     * Whether a line of this source may pass, before the line is read.
     */
    public function wants(string $source): bool
    {
        return ($this->sources === [] || \in_array($source, $this->sources, true))
            && ($source !== LogLine::MONOLOG || ($this->spanId === null && $this->service === null))
            && ($source === LogLine::MONOLOG || $this->channel === null);
    }

    /**
     * @param float|null $time The time of the line, null when it has none in the years 1970 to 9999.
     *
     * @throws PatternFailed When the regular expression of the search fails on the line.
     */
    public function matches(LogLine $line, ?float $time): bool
    {
        return $this->wants($line->source)
            && ($this->projects === [] || \in_array($line->project, $this->projects, true))
            && ($this->levels === [] || \in_array($line->level, $this->levels, true))
            && ($this->channel === null || $line->channel === $this->channel)
            && ($this->service === null || $line->service === $this->service)
            && ($this->traceId === null || ($line->traceId !== null && \strtolower($line->traceId) === $this->traceId))
            && ($this->spanId === null || $line->spanId === $this->spanId)
            && ($this->time->isUnbounded() || ($time !== null && $this->time->contains($time)))
            && ($this->search === null || $this->search->matches(...$line->texts()));
    }

    /**
     * Reads `source` or `level`: a value, a comma list or a list of values, in any case.
     *
     * @param array<array-key, mixed> $arguments
     * @param non-empty-list<non-empty-string> $choices
     *
     * @return list<non-empty-string> In lower case; empty when the argument is missing.
     *
     * @throws \InvalidArgumentException
     */
    private static function list(array $arguments, string $name, array $choices): array
    {
        if (!isset($arguments[$name])) {
            return [];
        }

        $values = [];
        foreach (Arguments::strings($arguments, $name, nonEmpty: true) as $item) {
            foreach (\explode(',', $item) as $value) {
                $value = \strtolower(\trim($value));
                $value === '' or $values[] = $value;
            }
        }

        $unknown = \array_diff($values, $choices);
        $values !== [] && $unknown === [] or throw new \InvalidArgumentException(\sprintf(
            '`%s` must name one or more of: %s%s.',
            $name,
            \implode(', ', $choices),
            $unknown === [] ? '' : '; got `' . \implode('`, `', $unknown) . '`',
        ));

        return \array_values(\array_unique($values));
    }

    /**
     * @param array<array-key, mixed> $arguments
     * @param bool $trim Whether the spaces at either end are dropped.
     *
     * @return non-empty-string|null Null when the argument is missing.
     *
     * @throws \InvalidArgumentException
     */
    private static function string(array $arguments, string $name, bool $trim = false): ?string
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? null;
        if ($value === null) {
            return null;
        }

        \is_string($value) or throw new \InvalidArgumentException("`$name` must be a string.");
        $trim and $value = \trim($value);
        $value === '' and throw new \InvalidArgumentException(
            "`$name` is an empty string, which takes nothing: leave the argument out to take any.",
        );

        return $value;
    }
}
