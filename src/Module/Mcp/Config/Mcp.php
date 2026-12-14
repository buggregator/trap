<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Mcp\Config;

use Buggregator\Trap\Server\Application\Config\Internal\Attribute\Env;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InflectableConfig;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\InputOption;
use Buggregator\Trap\Server\Application\Config\Internal\Attribute\XPath;
use Buggregator\Trap\Server\Sender\HttpEndpoint;

/**
 * @internal
 */
#[InflectableConfig]
final class Mcp
{
    /** @var int<1, 65535> */
    #[Env('TRAP_MCP_PORT')]
    #[InputOption('mcp')]
    #[XPath('/trap/mcp/@port')]
    public int $port = 8000;

    /** @var non-empty-string|null Null when not set, see {@see HttpEndpoint::__construct()}. */
    #[Env('TRAP_MCP_HOST')]
    #[XPath('/trap/mcp/@host')]
    public ?string $host = null;

    /**
     * The Bearer token every request must carry; null or empty asks for none. No CLI option: a command
     * line shows in the process list.
     */
    #[Env('TRAP_MCP_TOKEN')]
    #[XPath('/trap/mcp/@token')]
    public ?string $token = null;

    /**
     * Repeat the structured result of a tool as JSON text in `content`, for clients that read only `content`.
     * A client of protocol 2025-03-26 gets it either way.
     */
    #[Env('TRAP_MCP_CONTENT_JSON')]
    #[XPath('/trap/mcp/@contentJson')]
    public bool $contentJson = false;
}
