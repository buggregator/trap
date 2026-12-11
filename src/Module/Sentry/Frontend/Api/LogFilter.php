<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Sentry\Frontend\Api;

/**
 * The filters of the one {@see LogStream}, `/api/logs` with its facets and histogram, and the MCP tool `logs_list`,
 * as buggregator/server reads them.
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
            self::terms((string) $search),
        );
    }

    /**
     * The words of a search in ASCII lower case; text in double quotes stays one phrase, and an unclosed quote
     * runs to the end. Words part at any Unicode space, as the UI splits them.
     *
     * @return list<string>
     */
    public static function terms(string $search): array
    {
        // The spaces of JavaScript's \s; ASCII ones only in a search that isn't UTF-8
        [$space, $u] = \preg_match('//u', $search) === 1
            ? ['[\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]', 'u']
            : ['[\t\n\x0B\f\r ]', ''];
        $terms = [];
        foreach (\explode('"', \strtolower($search)) as $i => $part) {
            if ($i % 2 === 1) {
                // Past the backtrack limit, as with a megabyte of spaces, the ASCII ones go
                $phrase = \preg_replace("/^$space+|$space+$/$u", '', $part) ?? \trim($part);
                $phrase === '' or $terms[] = $phrase;
                continue;
            }

            $words = \preg_split("/$space+/$u", $part, flags: \PREG_SPLIT_NO_EMPTY);
            $words === false or \array_push($terms, ...$words);
        }

        return $terms;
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
     */
    public function matches(LogLine $line, ?string $skip = null): bool
    {
        if (!$this->wants($line->source, $skip)
            || !$this->scope->contains($line->project, $line->time)
            || ($skip !== self::FACET_LEVEL && $this->levels !== [] && !\in_array($line->level, $this->levels, true))
            || ($skip !== self::FACET_CHANNEL && $this->channel !== null && $line->channel !== $this->channel)
            || ($skip !== self::FACET_SERVICE && $this->service !== null && $line->service !== $this->service)
            || ($this->traceId !== null && $line->traceId !== $this->traceId)
            || ($this->spanId !== null && $line->spanId !== $this->spanId)
        ) {
            return false;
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
