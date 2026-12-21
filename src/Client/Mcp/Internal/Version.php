<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Mcp\Internal;

use Buggregator\Trap\Client\Internal\Silently;

/**
 * The version of the Trap package, for `clientInfo`.
 *
 * @internal
 */
final class Version
{
    public static function get(): string
    {
        /** @var string|null $version */
        static $version = null;
        if ($version !== null) {
            return $version;
        }

        $file = \dirname(__DIR__, 4) . '/resources/version.json';
        $json = Silently::run(static fn(): string|false => \file_get_contents($file));
        /** @var mixed $data */
        $data = \is_string($json) ? \json_decode($json, true) : null;
        /** @var mixed $value */
        $value = \is_array($data) ? $data['.'] ?? null : null;

        return $version = \is_string($value) && $value !== '' ? $value : 'experimental';
    }
}
