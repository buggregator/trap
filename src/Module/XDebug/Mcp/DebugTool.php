<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\XDebug\Mcp;

use Buggregator\Trap\Module\Mcp\Caller;
use Buggregator\Trap\Module\Mcp\McpStatus;
use Buggregator\Trap\Module\Mcp\Tool;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\XDebug\Debugger;
use Buggregator\Trap\Module\XDebug\DebuggerError;
use Buggregator\Trap\Module\XDebug\Session;

/**
 * A tool on an Xdebug session. Each call on a session is in its agent log: the UI shows what the agent read
 * and who stepped.
 *
 * @internal
 */
abstract class DebugTool implements Tool
{
    protected const SESSION_ID = [
        'type' => 'string',
        'description' => 'Session ID from `xdebug_sessions`; omit for the only paused session.',
    ];

    public function __construct(
        protected readonly Debugger $debugger,
        private readonly McpStatus $mcp,
        protected readonly Caller $caller = new Caller(),
    ) {}

    #[\Override]
    public function outputSchema(): ?array
    {
        return null;
    }

    #[\Override]
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /**
     * The session as the list shows it, with the exception it is paused at.
     *
     * @return array<array-key, mixed>
     */
    protected static function info(Session $session): array
    {
        return $session->info() + self::exception($session);
    }

    /**
     * @return array{exception?: array{class: string, message: string, code?: string}}
     */
    protected static function exception(Session $session): array
    {
        $exception = $session->exception();

        return $exception === null ? [] : ['exception' => $exception];
    }

    /**
     * Where a paused session is: file, line, function, the source line and the exception. A read that fails
     * leaves its field out: the location is the answer.
     *
     * @return array<array-key, mixed>
     */
    protected static function pause(Session $session): array
    {
        [$file, $line] = $session->location();
        $pause = ['file' => $file, 'line' => $line];
        $where = [];
        try {
            $where = self::where($session, $file, $line);
            $pause['where'] = $where['where'] ?? '';
            $pause['source_line'] = \trim($session->source($file, $line, $line));
        } catch (DebuggerError) {
        }

        $returned = $session->returnValue();

        return $pause + self::exception($session) + ($returned === null ? [] : ['return_value' => $returned])
            + \array_intersect_key($where, ['returned_from' => true]);
    }

    /**
     * The function of the paused line. After a step out Xdebug keeps the function that returned on top of the
     * stack, at its own line, until the next step: the paused line is in a frame below, the caller's.
     *
     * @return array{where?: string, returned_from?: string}
     *
     * @throws DebuggerError
     */
    protected static function where(Session $session, string $file, int $line): array
    {
        $stack = $session->read('stack_get')->stack();
        foreach ($stack as $i => $frame) {
            if ($frame['file'] === $file && $frame['line'] === $line) {
                return ['where' => $frame['where']] + ($i > 0 ? ['returned_from' => $stack[0]['where']] : []);
            }
        }

        return $stack === [] ? [] : ['where' => $stack[0]['where']];
    }

    protected static function int(array $arguments, string $name, int $default): int
    {
        /** @var mixed $value */
        $value = $arguments[$name] ?? $default;
        \is_int($value) && $value >= 0 or throw new \InvalidArgumentException("`$name` must be a whole number.");

        return $value;
    }

    /**
     * A debugger error as a failed tool call of its kind.
     */
    protected static function failure(DebuggerError $e): \Exception
    {
        return match ($e->errorCode) {
            'not_found' => ToolError::notFound($e->getMessage(), $e),
            'bad_request', 'eval_error' => new \InvalidArgumentException($e->getMessage(), 0, $e),
            'eval_disabled', 'control_disabled' => ToolError::unavailable($e->getMessage(), $e),
            default => new \RuntimeException($e->getMessage(), 0, $e),
        };
    }

    /**
     * Runs the action on the session the arguments name, as an agent call of it.
     *
     * @param \Closure(Session): array{array<array-key, mixed>, string} $action The result and its summary for the log.
     *
     * @return array<array-key, mixed>
     */
    protected function onSession(array $arguments, \Closure $action): array
    {
        $this->assertEnabled();
        /** @var mixed $id */
        $id = $arguments['session_id'] ?? null;
        $session = $this->session(\is_string($id) ? $id : null);

        $args = $arguments;
        unset($args['session_id']);
        $args = $args === [] ? '' : \substr((string) \json_encode($args, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 0, 120);
        $started = \microtime(true);
        $session->agentStarted($this->name(), $args);
        try {
            [$result, $summary] = $action($session);
            $session->agentDone($this->name(), $args, $started, true, $summary);

            return $result;
        } catch (DebuggerError $e) {
            $session->agentDone($this->name(), $args, $started, false, $e->getMessage());
            throw self::failure($e);
        }
    }

    protected function agent(): string
    {
        return $this->mcp->clientName() ?: 'agent';
    }

    /**
     * @throws ToolError
     */
    protected function assertEnabled(): void
    {
        $this->debugger->isEnabled() or throw ToolError::unavailable(DebuggerError::off()->getMessage());
    }

    /**
     * @throws ToolError
     */
    protected function assertControl(): void
    {
        $this->debugger->config->allowControl or throw ToolError::unavailable(DebuggerError::controlDisabled()->getMessage());
    }

    /**
     * @throws \Exception
     */
    private function session(?string $id): Session
    {
        try {
            return $this->debugger->pick($id);
        } catch (DebuggerError $e) {
            throw self::failure($e);
        }
    }
}
