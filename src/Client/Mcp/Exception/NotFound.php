<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Exception;

/**
 * No item of the given ID: deleted, pushed out by newer ones, or mistyped. Kind `not_found`, or JSON-RPC `-32002`
 * of `resources/read`.
 */
final class NotFound extends CallFailed {}
