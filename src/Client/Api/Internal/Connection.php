<?php

declare(strict_types=1);

namespace Buggregator\Trap\Client\Api\Internal;

use Buggregator\Trap\Client\Api\Exception\ConnectionFailed;
use Buggregator\Trap\Client\Api\Exception\ProtocolError;
use Buggregator\Trap\Client\Api\Exception\UnsupportedServer;
use Buggregator\Trap\Client\Api\Internal\Transport\Request;
use Buggregator\Trap\Client\Api\Internal\Transport\Response;
use Buggregator\Trap\Client\Api\Internal\Transport\Transport;

/**
 * HTTP requests to one Trap, with the state a client and its `withTimeout()` copies share: the settings that told
 * the version of the API.
 *
 * Every request but the one of the settings waits for them: a path the server has not would be an HTTP dump there.
 *
 * @internal
 */
final class Connection
{
    /** The versions of the HTTP API the client reads: `api.version` of `GET /api/settings`. */
    public const API_VERSIONS = ['1'];

    public const SETTINGS = '/api/settings';
    private const JSON = \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION;

    /** Only settings of a version the client reads are kept. */
    private ?Settings $settings = null;

    /**
     * @param non-empty-string $url The root of the server, without a trailing slash, as `http://127.0.0.1:8000`.
     */
    public function __construct(
        public readonly string $url,
        private readonly Transport $transport,
    ) {}

    /**
     * The query string of the parameters: a list repeats the name, an array of names gives `name[key]`, a boolean is
     * `true` or `false`.
     *
     * @param array<non-empty-string, mixed> $parameters
     */
    public static function query(array $parameters): string
    {
        $pairs = [];
        /** @var mixed $value */
        foreach ($parameters as $name => $value) {
            $named = \is_array($value) && !\array_is_list($value) ? $value : [$name => $value];
            /** @var mixed $item */
            foreach ($named as $key => $item) {
                $key = $key === $name ? $name : "{$name}[{$key}]";
                /** @var list<mixed> $items */
                $items = \is_array($item) ? $item : [$item];
                /** @var mixed $one */
                foreach ($items as $one) {
                    $pairs[] = \rawurlencode($key) . '=' . \rawurlencode(self::scalar($one));
                }
            }
        }

        return \implode('&', $pairs);
    }

    /**
     * Reads the settings anew.
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function settings(float $timeout): Settings
    {
        $this->settings = null;
        $response = $this->transport->send($this->request('GET', self::SETTINGS, [], null, $timeout));
        $response->status === 404 and throw new UnsupportedServer(
            "{$this->url} answered `404` to `GET " . self::SETTINGS . '`: no Trap HTTP API is there. A Trap before'
            . ' 1.31 serves it only with `--ui`, Trap 1.31 and later on every port unless `--api` keeps it to one.',
        );
        $response->status === 200 or throw $this->unexpected($response);

        $data = $this->decode($response, 'GET ' . self::SETTINGS);
        $version = Data::optionalString($data, 'version', 'the settings');
        /** @var mixed $api */
        $api = Data::array($data, 'api', 'the settings')['version'] ?? null;
        $server = \sprintf('%s %s at %s', 'The server', $version ?? '(no version)', $this->url);
        \is_string($api) && \in_array($api, self::API_VERSIONS, true) or throw new UnsupportedServer(\sprintf(
            '%s %s; the client reads %s. Use a Trap that implements it.',
            $server,
            \is_string($api) ? "implements version {$api} of the HTTP API" : 'tells no version of the HTTP API',
            \implode(', ', self::API_VERSIONS),
        ));

        return $this->settings = new Settings($version ?? '', $api);
    }

    /**
     * The kept settings, or new ones.
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function ready(float $timeout): Settings
    {
        return $this->settings ?? $this->settings($timeout);
    }

    /**
     * Sends a request once the server told a version of the API the client reads.
     *
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path As `/api/events`.
     * @param array<non-empty-string, mixed> $query See {@see self::query()}.
     * @param array<non-empty-string, mixed>|null $body Sent as a JSON object; null for none.
     *
     * @throws ConnectionFailed
     * @throws ProtocolError
     * @throws UnsupportedServer
     */
    public function send(string $method, string $path, array $query, ?array $body, float $timeout): Response
    {
        $this->ready($timeout);

        return $this->transport->send($this->request($method, $path, $query, $body, $timeout));
    }

    /**
     * The JSON object of an answer.
     *
     * @return array<array-key, mixed>
     *
     * @throws ProtocolError
     */
    public function decode(Response $response, string $what): array
    {
        try {
            /** @var mixed $data */
            $data = \json_decode($response->body, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }

        return \is_array($data) ? $data : throw new ProtocolError(
            "{$this->url} answered `{$what}` with no JSON object: " . self::start($response->body),
        );
    }

    /**
     * A status the client does not read, with the start of the body.
     */
    public function unexpected(Response $response): ConnectionFailed
    {
        $body = \trim($response->body);

        return new ConnectionFailed(
            "{$this->url} answered HTTP {$response->status}" . ($body === '' ? '.' : ': ' . self::start($body)),
            $response->status,
        );
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            \is_bool($value) => $value ? 'true' : 'false',
            // A whole number as the server writes it: a field is matched as text
            \is_float($value) => \fmod($value, 1.0) === 0.0 && \abs($value) < 1e15 ? (string) (int) $value : \json_encode($value, self::JSON),
            \is_int($value) => (string) $value,
            \is_string($value) => $value,
            default => throw new \InvalidArgumentException('A parameter of a query is a string, a number or a boolean.'),
        };
    }

    private static function start(string $body): string
    {
        return \strlen($body) > 200 ? \substr($body, 0, 200) . '...' : $body;
    }

    /**
     * The path and the query of a request, after the root: a path of an answer, as of an asset, names no other host.
     *
     * @param non-empty-string $path
     *
     * @return non-empty-string
     *
     * @psalm-taint-escape ssrf
     */
    private static function target(string $path, string $query): string
    {
        $path[0] === '/' or throw new \InvalidArgumentException("A path of the API starts with `/`, got `{$path}`.");

        return $path . ($query === '' ? '' : "?{$query}");
    }

    /**
     * @param 'GET'|'POST'|'DELETE' $method
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $query
     * @param array<non-empty-string, mixed>|null $body
     */
    private function request(string $method, string $path, array $query, ?array $body, float $timeout): Request
    {
        $headers = ['Accept' => 'application/json'];
        $content = '';
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $content = \json_encode($body === [] ? new \stdClass() : $body, self::JSON);
        }

        return new Request($method, $this->url . self::target($path, self::query($query)), $headers, $content, $timeout);
    }
}
