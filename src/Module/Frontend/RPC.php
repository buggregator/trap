<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend;

use Buggregator\Trap\Module\Frontend\Message\Error;
use Buggregator\Trap\Module\Frontend\Message\HttpCode;
use Buggregator\Trap\Server\Handler\Router\Attribute\QueryParam;
use Buggregator\Trap\Server\Handler\Router\Method;
use Buggregator\Trap\Server\Handler\Router\Router;
use Buggregator\Trap\Server\Logger;

/**
 * Routes the RPC calls of the WebSocket clients, `{method: "delete:api/event/{uuid}", data}`, to the UI API.
 *
 * The reply data is `{code, data}`: the HTTP status and the body the same call over HTTP gets.
 * The UI takes a call for done only on a 2xx code.
 *
 * @internal
 */
final class RPC
{
    private readonly Router $router;

    public function __construct(
        private readonly Logger $logger,
        UiControllers $controllers,
    ) {
        $this->router = Router::compose(...$controllers->api());
    }

    /**
     * @param mixed $message Array is expected
     */
    public function handleMessage(mixed $message): ?Message\Rpc
    {
        if (!\is_array($message) || !\is_string($method = $message['method'] ?? null)) {
            return null;
        }

        /** @var mixed $data */
        $data = $message['data'] ?? [];
        [$verb, $path] = \explode(':', $method, 2) + [1 => ''];
        $httpMethod = Method::tryFrom(\strtoupper($verb));

        try {
            /** @var mixed $result */
            $result = match (true) {
                $httpMethod === null => new Error(\sprintf('RPC method `%s` is not `{verb}:{path}`.', $method), 400),
                // Not ignored: with its filters lost, a delete of some events deletes all
                !\is_array($data) || $data !== [] && \array_is_list($data) => new Error('RPC data must be a JSON object.', 400),
                default => $this->call($httpMethod, $path, $data),
            };
        } catch (\Throwable $e) {
            \assert($httpMethod !== null);
            if (BadRouteArgument::isOf($e, $this->router->resolve($httpMethod, $path))) {
                $result = new Error($e->getMessage(), 400);
            } else {
                $this->logger->exception($e);
                $result = new Error($e->getMessage(), 500);
            }
        }

        return new Message\Rpc(data: [
            'code' => $result instanceof HttpCode ? $result->httpCode() : 200,
            'data' => $result,
        ]);
    }

    /**
     * The arguments of the route, as an HTTP request gives them: the fields of its query and those of the data, as of a
     * body, a field in one of them only. Read as absent, a name the route does not take would widen the call: a delete of the events of a
     * filter would delete all.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException For a name of the query or of the data the route does not take.
     */
    private static function arguments(\ReflectionMethod $handler, string $path, array $data): array
    {
        $fields = [];
        $query = [];
        $request = false;
        foreach ($handler->getParameters() as $parameter) {
            $name = $parameter->getName();
            $attribute = ($parameter->getAttributes(QueryParam::class)[0] ?? null)?->newInstance();
            match (true) {
                $name === Http\Router::REQUEST => $request = true,
                // The router reads it from the query of the path
                $attribute !== null => $query[] = $attribute->name ?? $name,
                default => $fields[] = $name,
            };
        }

        // As the router reads the path: without its fragment
        [$route, $string] = \explode('?', \explode('#', $path)[0], 2) + [1 => ''];
        $values = [];
        foreach (\explode('&', $string) as $pair) {
            if ($pair === '') {
                continue;
            }

            // Each name as sent: `parse_str()` drops `0=` and turns `a.b` into `a_b`
            [$name, $value] = \array_map(\urldecode(...), \explode('=', $pair, 2) + [1 => '']);
            \in_array($name, [...$fields, ...$query], true) or throw new \InvalidArgumentException(
                \sprintf('%s: not a parameter of `%s` over RPC.', $name, $route),
            );
            if (\in_array($name, $fields, true)) {
                // Over HTTP a filter of the query, of a list or of no value, it would read as any
                $value === '' || isset($values[$name]) and throw new \InvalidArgumentException(
                    \sprintf('%s: empty or given twice in the query of `%s` over RPC.', $name, $route),
                );
                $values[$name] = $value;
            }
        }

        // The UI sends its project with every call: a route that reads a project of its own must get it as its field
        $ignored = $request || \in_array('project', $query, true) ? ['token'] : ['token', 'project'];
        foreach (\array_keys($data) as $key) {
            \is_string($key) && (\in_array($key, $fields, true) || \in_array($key, $ignored, true) || $handler->isVariadic())
                or throw new \InvalidArgumentException(\sprintf('%s: not a field of `%s` over RPC.', $key, $route));
        }

        // The `project: null` the UI sends with every call would drop the project of the query
        foreach (\array_keys(\array_intersect_key($values, $data)) as $name) {
            throw new \InvalidArgumentException(\sprintf('%s: given both in the query and in the data of `%s` over RPC.', $name, $route));
        }

        /** @var array<string, mixed> */
        return [...$values, ...$data];
    }

    private function call(Method $method, string $path, array $data): mixed
    {
        $handler = $this->router->resolve($method, $path);

        if ($handler === null) {
            $this->logger->error('RPC method `%s:%s` not found.', \strtolower($method->value), $path);
            return Error::notFound(\sprintf('RPC method `%s:%s` not found.', \strtolower($method->value), $path));
        }

        // A call over the socket has no HTTP request: a field of the name must not stand for one
        unset($data[Http\Router::REQUEST]);
        try {
            $arguments = self::arguments($handler, $path, $data);
        } catch (\InvalidArgumentException $e) {
            return Error::refused($e);
        }

        $route = $this->router->match($method, $path);
        \assert($route !== null, 'The route of the resolved method');

        return $route(...$arguments);
    }
}
