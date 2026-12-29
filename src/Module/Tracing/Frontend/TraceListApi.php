<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Tracing\Frontend;

use Buggregator\Trap\Module\Frontend\EventQuery;
use Buggregator\Trap\Module\Frontend\LongPoll;
use Buggregator\Trap\Module\Frontend\Message\Answer;
use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Tracing\Mcp\ListTraces;
use Buggregator\Trap\Module\Tracing\Mcp\TraceFilterArguments;
use Buggregator\Trap\Server\Handler\Http\Middleware;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteFail as AssertFail;
use Buggregator\Trap\Server\Handler\Router\Attribute\AssertRouteSuccess as AssertSuccess;
use Buggregator\Trap\Server\Handler\Router\Attribute\StaticRoute;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Stream\Since;
use Buggregator\Trap\Server\Stream\Streams;
use Buggregator\Trap\Server\Telemetry\TelemetryStore;
use Buggregator\Trap\Server\Telemetry\Trace;
use Buggregator\Trap\Server\Telemetry\View\TraceFilter;
use Buggregator\Trap\Support\Match\PatternFailed;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Trap's own trace lists of the HTTP API, as the MCP tools `traces_list` and `traces_wait` give them: their filter
 * arguments by the same names and meaning, their rows, traces without a root included. The trace list of the web UI,
 * `/api/traces`, keeps the parameters of buggregator/server, some of the same names but of other meanings.
 *
 * A query value is read by the type the input schema of the tools gives the argument: `true` or `false` (`1`, `0`)
 * for a boolean, a number for a number, the argument repeated for a list, `spans` as JSON. A parameter it does not
 * know, an empty one, or one of a single value given twice is `400`: read as absent, it would widen the list.
 *
 * @internal
 */
final class TraceListApi
{
    private const LIST_PARAMETERS = ['since', 'order', 'limit'];
    private const WAIT_PARAMETERS = ['since', 'count', 'timeout'];

    public function __construct(
        private readonly ListTraces $list,
        private readonly Streams $streams,
        private readonly TelemetryStore $store,
    ) {}

    /**
     * The traces changed after `since` that match the filter, the least recently changed first, or the most recently
     * changed first with `order=newest`; `limit` 1 to 100, 20 by default. `meta.cursor` goes on after the last listed
     * trace when `meta.has_more` of the oldest first, else it is the cursor of the answer.
     */
    #[StaticRoute(Method::Get, 'api/traces/find')]
    #[AssertSuccess(Method::Get, 'api/traces/find?has_errors=true&project=shop&project=billing'),
        AssertFail(Method::Post, 'api/traces/find'),]
    public function find(?ServerRequestInterface $__request = null): Answer|Error
    {
        try {
            $params = $this->params($__request, self::LIST_PARAMETERS);
            $one = static fn(string $name): ?string => ($params[$name] ?? [])[0] ?? null;
            $since = $this->since($one('since'));
            $newest = match ($one('order') ?? 'oldest') {
                'oldest' => false,
                'newest' => true,
                default => throw new \InvalidArgumentException('order: oldest or newest'),
            };
            $limit = self::limit($one('limit'));
            $filter = $this->filter($params);
            [$from, $takes] = self::after($since, null);
            $page = $this->list->collect($from, $filter, $limit, $newest, takes: $takes);
        } catch (\InvalidArgumentException|PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

        // Of the walk: after the last listed trace, else at its start; a trace that changed during the walk comes next
        $cursor = $this->streams->cursorAfterTrace($page['cursor']);

        return new Answer([
            'data' => $page['traces'],
            'meta' => ['cursor' => $cursor->encode(), 'has_more' => $page['has_more']],
        ]);
    }

    /**
     * Waits for the first `count` traces (1 to 100, 1 by default) that change after `since` and match the filter, the
     * least recently changed first, as `traces_wait` does: without `since` only those that change from now on.
     * `timeout` is `15s` by default, `60s` at most; its `408` holds the traces that came too.
     */
    #[StaticRoute(Method::Get, 'api/traces/find/wait')]
    #[AssertSuccess(Method::Get, 'api/traces/find/wait?name=GET%20/orders*&count=2'),
        AssertFail(Method::Post, 'api/traces/find/wait'),]
    public function wait(?ServerRequestInterface $__request = null): Answer|Error
    {
        try {
            $params = $this->params($__request, self::WAIT_PARAMETERS);
            $one = static fn(string $name): ?string => ($params[$name] ?? [])[0] ?? null;
            $since = $this->since($one('since'));
            $count = LongPoll::count($one('count')) ?? 1;
            $timeout = LongPoll::timeout($one('timeout'));
            $filter = $this->filter($params);
        } catch (\InvalidArgumentException $e) {
            return new Error($e->getMessage(), 400);
        }

        // Without `since` only the traces that change from now on, as `traces_wait` takes them
        [$from, $takes] = self::after($since, $this->store->cursor());
        /** @var mixed $disconnected */
        $disconnected = $__request?->getAttribute(Middleware::DISCONNECTED);
        try {
            $page = $this->list->wait(
                $from,
                $filter,
                $count,
                $timeout,
                static fn(): bool => $disconnected instanceof \Closure && $disconnected() === true,
                $takes,
            );
        } catch (PatternFailed $e) {
            return new Error($e->getMessage(), 400);
        }

        // Of the pass, not of now: a trace that changed during the walk comes with the next `since`
        $cursor = $this->streams->cursorAfterTrace($page['cursor']);
        $body = [
            'data' => $page['traces'],
            'meta' => ['cursor' => $cursor->encode(), 'has_more' => $page['has_more']],
        ];
        if (\count($page['traces']) < $count) {
            $timedOut = LongPoll::timedOut(\count($page['traces']), $count, $timeout, 'traces');

            return new Error($timedOut->message, 408, ['message' => $timedOut->message, 'code' => 408, ...$body]);
        }

        return new Answer($body);
    }

    /**
     * @param int<0, max>|null $default Without `since`.
     *
     * @return array{int<0, max>|null, (\Closure(Trace): bool)|null} The sequence number to read after, null for all,
     *         and which of the traces after it a cursor of another process or a time takes.
     */
    private static function after(?Since $since, ?int $default): array
    {
        if ($since === null) {
            return [$default, null];
        }

        return $since->exact ? [$since->cursor->traces, null] : [null, $since->takesTrace(...)];
    }

    /**
     * @return int<1, 100>
     *
     * @throws \InvalidArgumentException
     */
    private static function limit(?string $value): int
    {
        $value ??= (string) ListTraces::DEFAULT_LIMIT;
        $limit = (int) $value;
        if (!\ctype_digit($value) || $limit < 1 || $limit > ListTraces::MAX_LIMIT) {
            throw new \InvalidArgumentException(\sprintf('limit: a number from 1 to %d', ListTraces::MAX_LIMIT));
        }

        /** @var int<1, 100> */
        return $limit;
    }

    /**
     * @return list<string> The filter arguments that take a list.
     */
    private static function lists(): array
    {
        $lists = [];
        foreach (TraceFilterArguments::schema() as $name => $property) {
            \in_array('array', self::types($property), true) && $name !== 'spans' and $lists[] = $name;
        }

        return $lists;
    }

    /**
     * @param array<array-key, mixed> $property Of the input schema.
     *
     * @return list<string> The JSON types the argument takes.
     */
    private static function types(array $property): array
    {
        /** @var mixed $anyOf */
        $anyOf = $property['anyOf'] ?? [];
        $types = [];
        /** @var mixed $schema */
        foreach ([$property, ...(\is_array($anyOf) ? $anyOf : [])] as $schema) {
            /** @var array<array-key, string>|string|null $type The schemas of the tools name their types */
            $type = \is_array($schema) ? $schema['type'] ?? null : null;
            foreach ((array) $type as $item) {
                $types[] = $item;
            }
        }

        return $types;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function boolean(string $name, string $value): bool
    {
        return match ($value) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw new \InvalidArgumentException("{$name}: true or false"),
        };
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private static function json(string $name, string $value): array
    {
        try {
            /** @var mixed $json */
            $json = \json_decode($value, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $json = null;
        }

        return \is_array($json) ? $json : throw new \InvalidArgumentException("{$name}: a JSON object or list");
    }

    /**
     * @param list<non-empty-string> $own The parameters of the route besides the filter.
     *
     * @return array<non-empty-string, list<string>>
     *
     * @throws \InvalidArgumentException
     */
    private function params(?ServerRequestInterface $request, array $own): array
    {
        $params = EventQuery::params($request?->getUri()->getQuery() ?? '');
        LongPoll::check($params, [...$own, ...TraceFilterArguments::ARGUMENTS]);
        $lists = self::lists();
        foreach ($params as $name => $values) {
            \count($values) === 1 || \in_array($name, $lists, true) or throw new \InvalidArgumentException("{$name}: given more than once");
        }

        return $params;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function since(?string $value): ?Since
    {
        return $value === null ? null : $this->streams->since($value);
    }

    /**
     * The filter of the tools, from the query values read by the types of their input schema.
     *
     * @param array<non-empty-string, list<string>> $params
     *
     * @throws \InvalidArgumentException
     */
    private function filter(array $params): TraceFilter
    {
        $schema = TraceFilterArguments::schema();
        /** @var array<non-empty-string, mixed> $arguments */
        $arguments = [];
        foreach (TraceFilterArguments::ARGUMENTS as $name) {
            $values = $params[$name] ?? null;
            if ($values === null) {
                continue;
            }

            $types = self::types($schema[$name] ?? []);
            $value = match (true) {
                $name === 'spans' => self::json($name, $values[0]),
                \in_array('boolean', $types, true) => self::boolean($name, $values[0]),
                \in_array('array', $types, true) => $values,
                // A longer one is no int: the tools refuse it as a string
                \in_array('integer', $types, true) && \ctype_digit($values[0]) && \strlen($values[0]) < 19 => (int) $values[0],
                \in_array('number', $types, true) && \is_numeric($values[0]) => (float) $values[0],
                default => $values[0],
            };
            $arguments[$name] = $value;
        }

        return TraceFilterArguments::fromArguments($arguments, \microtime(true));
    }
}
