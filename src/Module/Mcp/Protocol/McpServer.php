<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Protocol;

use Buggregator\Trap\Module\Mcp\Config\Mcp as Config;
use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\McpStatus;
use Buggregator\Trap\Module\Mcp\Resource\EventAssets;
use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\Tool\Arguments;
use Buggregator\Trap\Module\Mcp\ToolResult;
use Buggregator\Trap\Module\Mcp\Tools;
use Buggregator\Trap\Module\Mcp\WaitingTool;
use Buggregator\Trap\Server\Info;
use Buggregator\Trap\Server\Logger;
use Buggregator\Trap\Support\Json;

/**
 * The MCP methods of a stateless server with tools, and with the assets of the events as resources.
 *
 * @internal
 */
final class McpServer
{
    /** Supported protocol versions, the latest first. */
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /** The version of a request without `MCP-Protocol-Version`, as MCP has it; it has no structured content. */
    public const VERSION_WITHOUT_HEADER = '2025-03-26';

    /** The `_meta` key of the result of `initialize` with the version of the contract the tools follow. */
    public const CONTRACT = 'buggregator.dev/contract';

    private const INSTRUCTIONS = "Buggregator Trap is a local debug server. It catches what the developer's "
        . 'application sends while running: dumps, logs, exceptions, mails, HTTP requests and profiles as events, '
        . 'and OpenTelemetry traces, Sentry and OpenTelemetry logs, Sentry user feedback and cron check-ins. Use its tools to read them: the '
        . '`events_*` and `event_*` tools for events, `traces_list`, `traces_wait` and `trace_get` for traces, `service_map_get` for which '
        . 'services call which, `logs_list` and `logs_wait` for the logs '
        . 'of every source in one stream, `smtp_extract` for the links and one-time codes of a mail, '
        . '`list_feedback` for user feedback, '
        . '`list_crons` for cron jobs and their runs. With the `--xdebug` option on, the `xdebug_*` tools step through '
        . 'PHP code with Xdebug: breakpoints, stack, variables, eval; start with `xdebug_sessions`.';

    /** The `_meta` key of the result of a tool called by its old name. */
    public const DEPRECATED = 'buggregator.dev/deprecated';

    /** @var array<non-empty-string, true> The old names called in this run. */
    private array $calledOldNames = [];

    public function __construct(
        private readonly Tools $tools,
        private readonly McpStatus $status = new McpStatus(),
        private readonly ?Logger $logger = null,
        private readonly Config $config = new Config(),
        private readonly ?EventAssets $assets = null,
    ) {}

    /**
     * @param array<array-key, mixed> $params
     * @param bool $batch Whether the request comes in a JSON-RPC batch: a wait for events fails there.
     * @param string $protocol The protocol version of the request, by its `MCP-Protocol-Version` header.
     *
     * @return array<non-empty-string, mixed>|\stdClass The result; a `\stdClass` for an empty JSON object.
     *
     * @throws RpcError
     */
    public function request(
        string $method,
        array $params,
        bool $batch = false,
        string $protocol = self::VERSION_WITHOUT_HEADER,
    ): array|\stdClass {
        return match ($method) {
            'initialize' => $this->initialize($params),
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => \array_map(self::describe(...), $this->tools->all())],
            'tools/call' => $this->callTool($params, $batch, $protocol),
            'resources/list', 'resources/templates/list', 'resources/read' => $this->resources($method, $params),
            default => throw RpcError::methodNotFound($method),
        };
    }

    /**
     * Notifications, as `notifications/initialized`, need nothing from a stateless server.
     *
     * @param array<array-key, mixed> $params
     */
    public function notify(string $method, array $params): void {}

    /**
     * @return array<non-empty-string, mixed>
     */
    private static function describe(Tool $tool): array
    {
        $annotations = $tool->annotations();
        $outputSchema = $tool->outputSchema();

        return [
            'name' => $tool->name(),
            'title' => $tool->title(),
            'description' => $tool->description(),
            'inputSchema' => $tool->inputSchema(),
            ...($outputSchema === null ? [] : ['outputSchema' => $outputSchema]),
            ...($annotations === [] ? [] : ['annotations' => $annotations]),
        ];
    }

    /**
     * @return array{content: list<array{type: 'text', text: string}>, isError: bool}
     */
    private static function result(string $text, bool $isError = false): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $isError,
        ];
    }

    /**
     * Structured content must be a JSON object, which an empty PHP array is not encoded as.
     *
     * @param array<array-key, mixed> $result
     *
     * @return array<array-key, mixed>|\stdClass
     *
     * @throws \LogicException For a list.
     */
    private static function object(array $result, string $tool): array|\stdClass
    {
        if ($result === []) {
            return new \stdClass();
        }

        \array_is_list($result) and throw new \LogicException(
            "Tool $tool returned a list instead of an object.",
        );

        return $result;
    }

    /**
     * @param array{_meta?: array<non-empty-string, string>} $meta The `_meta` of the call, as of a renamed tool.
     *
     * @return array<non-empty-string, mixed>
     */
    private static function error(string $text, ErrorKind $kind, array $meta): array
    {
        return self::result($text, isError: true)
            + ['_meta' => ($meta['_meta'] ?? []) + [ErrorKind::META => $kind->value]];
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<non-empty-string, mixed>
     *
     * @throws RpcError
     */
    private function resources(string $method, array $params): array
    {
        $assets = $this->assets ?? throw RpcError::methodNotFound($method);
        if ($method === 'resources/read') {
            /** @var mixed $uri */
            $uri = $params['uri'] ?? null;
            \is_string($uri) or throw RpcError::invalidParams('Resource URI must be a string.');

            return $assets->read($uri);
        }

        // Events come and go too often for a list of their assets: the template tells how to read one
        return $method === 'resources/list'
            ? ['resources' => []]
            : ['resourceTemplates' => [EventAssets::template()]];
    }

    /**
     * @param array<array-key, mixed> $params
     *
     * @return array<non-empty-string, mixed>
     */
    private function initialize(array $params): array
    {
        /** @var mixed $version */
        $version = $params['protocolVersion'] ?? null;
        /** @var mixed $client */
        $client = $params['clientInfo'] ?? null;
        /** @var mixed $name */
        $name = \is_array($client) ? $client['name'] ?? null : null;
        \is_string($name) and $this->status->clientNamed($name);

        return [
            'protocolVersion' => \in_array($version, self::VERSIONS, true) ? $version : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]]
                + ($this->assets === null ? [] : ['resources' => ['subscribe' => false, 'listChanged' => false]]),
            'serverInfo' => ['name' => Info::NAME, 'version' => Info::version()],
            'instructions' => self::INSTRUCTIONS,
            '_meta' => [self::CONTRACT => '1'],
        ];
    }

    /**
     * A failed tool is a result with `isError`, not a JSON-RPC error: the model sees what went wrong.
     *
     * A wait in a batch fails: the calls of a batch run one after another, so it would hold up the rest.
     *
     * @param array<array-key, mixed> $params
     *
     * @return array<non-empty-string, mixed>
     */
    private function callTool(array $params, bool $batch, string $protocol): array
    {
        $name = $params['name'] ?? null;
        \is_string($name) or throw RpcError::invalidParams('Tool name must be a string.');
        $tool = $this->tools->get($name);
        $old = $tool === null ? $this->tools->renamed($name) : null;
        $route = $old?->oldRoute();
        $tool ??= $old ?? throw RpcError::invalidParams("Unknown tool: $name");
        $meta = $route === null ? [] : ['_meta' => [self::DEPRECATED => "renamed to {$tool->name()}"]];
        if ($batch && $tool instanceof WaitingTool) {
            return self::error(
                "`$name` can't run in a JSON-RPC batch: the batch is answered once all its calls are done, "
                . 'so the wait would hold up the rest. Send it as a request of its own.',
                ErrorKind::InvalidArgument,
                $meta,
            );
        }

        $arguments = $params['arguments'] ?? [];
        \is_array($arguments) && ($arguments === [] || !\array_is_list($arguments)) or throw RpcError::invalidParams('Tool arguments must be an object.');

        $this->status->toolCalled();
        $route === null or $this->deprecated($route->name, $tool->name());
        try {
            if ($route === null) {
                Arguments::declared($arguments, $tool->inputSchema(), $name);
                $result = $tool->call($arguments);
            } else {
                Arguments::declared($arguments, $route->inputSchema($tool->inputSchema()), $name);
                try {
                    $result = $route->result($tool->call($route->arguments($arguments)));
                } catch (\Throwable $e) {
                    // The tool names its new arguments, which the old route refuses
                    return self::error($route->message($e->getMessage()), ErrorKind::of($e), $meta);
                }
            }

            if (\is_string($result)) {
                return self::result($result) + $meta;
            }

            // 2025-03-26 has no `resource_link`: the URIs in the JSON copy are all such a client gets
            $links = $result instanceof ToolResult && $protocol !== self::VERSION_WITHOUT_HEADER ? $result->content : [];
            $structured = self::object($result instanceof ToolResult ? $result->structured : $result, $name);
            // 2025-03-26 has no structured content; the copy would double the result for other clients
            $copy = $this->config->contentJson || $protocol === self::VERSION_WITHOUT_HEADER;
            $content = $copy ? [['type' => 'text', 'text' => Json::encode($structured)]] : [];

            return ['content' => [...$content, ...$links], 'isError' => false, 'structuredContent' => $structured] + $meta;
        } catch (\Throwable $e) {
            return self::error($e->getMessage(), ErrorKind::of($e), $meta);
        }
    }

    /**
     * Logs the first call of each old name in a run, so the user learns what to update.
     *
     * @param non-empty-string $old
     */
    private function deprecated(string $old, string $new): void
    {
        if (isset($this->calledOldNames[$old])) {
            return;
        }

        $this->calledOldNames[$old] = true;
        $this->logger?->warning(
            'MCP tool `%s` is called by its old name: it is renamed to `%s`, and a release may remove the old name.',
            $old,
            $new,
        );
    }
}
