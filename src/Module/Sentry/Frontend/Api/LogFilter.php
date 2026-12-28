<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

use Buggregator\Trap\Support\Match\PatternFailed;
use Buggregator\Trap\Support\Match\TextMatch;
use Buggregator\Trap\Support\SearchWords;

/**
 * The filters of the one {@see LogStream}, `/api/logs` with its facets and histogram, as buggregator/server reads
 * them.
 *
 * @internal
 */
final class LogFilter
{
    public const SOURCES = [LogLine::MONOLOG, 'sentry', 'otel'];
    public const FACET_SOURCE = 'source';
    public const FACET_LEVEL = 'level';
    public const FACET_CHANNEL = 'channel';
    public const FACET_SERVICE = 'service';

    /**
     * @param list<non-empty-string> $sources
     * @param list<non-empty-string> $levels
     * @param list<string> $terms Words and phrases of the search, in ASCII lower case.
     * @param list<non-empty-string> $projects Trap's own projects of any of which a line is; any when empty.
     * @param TextMatch|null $match Trap's own regular expression over the texts {@see self::$terms} look in.
     */
    private function __construct(
        public readonly Scope $scope,
        public readonly array $sources,
        public readonly array $levels,
        public readonly ?string $channel,
        public readonly ?string $service,
        public readonly ?string $traceId,
        public readonly ?string $spanId,
        public readonly array $terms,
        private readonly array $projects = [],
        private readonly ?TextMatch $match = null,
    ) {}

    /**
     * The filter of a query of the UI API, see {@see self::of()}.
     *
     * @return self|non-empty-string The filter, or why the query is wrong.
     */
    public static function fromQuery(
        ?string $project = null,
        ?string $window = null,
        ?string $from = null,
        ?string $to = null,
        ?string $source = null,
        ?string $level = null,
        ?string $channel = null,
        ?string $service = null,
        ?string $traceId = null,
        ?string $spanId = null,
        ?string $search = null,
    ): self|string {
        return self::of(
            Scope::fromQuery($project, $window, $from, $to),
            $source,
            $level,
            $channel,
            $service,
            $traceId,
            $spanId,
            $search,
        );
    }

    /**
     * @param string|null $source Comma list of `monolog`, `sentry`, `otel`.
     * @param string|null $level Comma list of {@see LogLine::LEVELS}.
     * @param string|null $search Words that must all occur in the message or in a value of the attributes;
     *        `"quoted text"` is one phrase.
     * @return self|non-empty-string The filter, or why the query is wrong, as `level: unknown value warning`.
     */
    public static function of(
        Scope $scope,
        ?string $source = null,
        ?string $level = null,
        ?string $channel = null,
        ?string $service = null,
        ?string $traceId = null,
        ?string $spanId = null,
        ?string $search = null,
    ): self|string {
        $sources = self::list($source);
        foreach ($sources as $value) {
            if (!\in_array($value, self::SOURCES, true)) {
                return "source: unknown value $value";
            }
        }

        $levels = self::list($level);
        foreach ($levels as $value) {
            if (!\in_array($value, LogLine::LEVELS, true)) {
                return "level: unknown value $value";
            }
        }

        return new self(
            $scope,
            $sources,
            $levels,
            self::text($channel),
            self::text($service),
            self::text($traceId),
            self::text($spanId),
            SearchWords::parse((string) $search),
        );
    }

    /**
     * The same filter for the lines of any of the projects, Trap's own repeated `project`, in place of the one
     * project of the scope.
     *
     * @param list<non-empty-string> $projects Any project when empty: the filter stays as it is.
     */
    public function inProjects(array $projects): self
    {
        if ($projects === []) {
            return $this;
        }

        return new self(
            new Scope(null, $this->scope->from, $this->scope->to),
            $this->sources,
            $this->levels,
            $this->channel,
            $this->service,
            $this->traceId,
            $this->spanId,
            $this->terms,
            $projects,
            $this->match,
        );
    }

    /**
     * The same filter with Trap's own `match`: a regular expression one of the texts of a line matches.
     */
    public function matching(TextMatch $match): self
    {
        return new self(
            $this->scope,
            $this->sources,
            $this->levels,
            $this->channel,
            $this->service,
            $this->traceId,
            $this->spanId,
            $this->terms,
            $this->projects,
            $match,
        );
    }

    /**
     * Whether a line of this source may pass, before the line is read: by its source, and by the span filter,
     * which no Monolog record carries.
     *
     * @param self::FACET_*|null $skip The facet whose own filter is left out.
     */
    public function wants(string $source, ?string $skip = null): bool
    {
        if ($skip !== self::FACET_SOURCE && $this->sources !== [] && !\in_array($source, $this->sources, true)) {
            return false;
        }

        return $source !== LogLine::MONOLOG || $this->spanId === null;
    }

    /**
     * @param self::FACET_*|null $skip The facet whose own filter is left out: its counts list the other values too.
     *
     * @throws PatternFailed When the regular expression of `match` hits a PCRE limit on the line.
     */
    public function matches(LogLine $line, ?string $skip = null): bool
    {
        if (!$this->wants($line->source, $skip)
            || !$this->scope->contains($line->project, $line->time)
            || ($this->projects !== [] && !\in_array($line->project, $this->projects, true))
            || ($skip !== self::FACET_LEVEL && $this->levels !== [] && !\in_array($line->level, $this->levels, true))
            || ($skip !== self::FACET_CHANNEL && $this->channel !== null && $line->channel !== $this->channel)
            || ($skip !== self::FACET_SERVICE && $this->service !== null && $line->service !== $this->service)
            // Trace IDs are hexadecimal: case tells nothing apart
            || ($this->traceId !== null && \strcasecmp((string) $line->traceId, $this->traceId) !== 0)
            || ($this->spanId !== null && $line->spanId !== $this->spanId)
        ) {
            return false;
        }

        if ($this->match !== null) {
            return $this->match->matches(...$line->texts());
        }

        if ($this->terms === []) {
            return true;
        }

        $texts = \array_map(\strtolower(...), $line->texts());
        foreach ($this->terms as $term) {
            foreach ($texts as $text) {
                if (\str_contains($text, $term)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @return list<non-empty-string> Trimmed values in lower case.
     */
    private static function list(?string $value): array
    {
        $values = [];
        foreach (\explode(',', (string) $value) as $item) {
            $item = \strtolower(\trim($item));
            $item === '' or $values[] = $item;
        }

        return $values;
    }

    /**
     * @return non-empty-string|null
     */
    private static function text(?string $value): ?string
    {
        $value = \trim((string) $value);
        return $value === '' ? null : $value;
    }
}
