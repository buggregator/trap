<?php

declare(strict_types=1);

namespace Buggregator\Trap\Module\Frontend\Message;

/**
 * An error answer: `{message, code, kind}`, or the body of an API whose clients read errors of another shape. A body
 * with a `message` gets the `kind` too.
 *
 * @internal
 */
final class Error implements \JsonSerializable, HttpCode
{
    public readonly ErrorKind $kind;

    /**
     * @param array<non-empty-string, mixed>|null $body
     * @param ErrorKind|null $kind The kind of the status when null.
     */
    public function __construct(
        public readonly string $message,
        public readonly int $code = 404,
        private readonly ?array $body = null,
        ?ErrorKind $kind = null,
    ) {
        $this->kind = $kind ?? ErrorKind::ofStatus($code);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self($message, 404);
    }

    /**
     * A `400` of a request the server refused: `limit_exceeded` for a pattern that hit a PCRE limit, else
     * `invalid_argument`.
     */
    public static function refused(\Throwable $e): self
    {
        return new self($e->getMessage(), 400, kind: ErrorKind::ofRefusal($e));
    }

    /**
     * An error of the Xdebug pages, as `{error, code: "not_paused", state}`.
     *
     * @param array{error: string}&array<non-empty-string, mixed> $body
     */
    public static function withBody(int $code, array $body): self
    {
        return new self($body['error'], $code, $body);
    }

    #[\Override]
    public function httpCode(): int
    {
        return $this->code;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        $body = $this->body ?? [
            'message' => $this->message,
            'code' => $this->code,
        ];

        return \array_key_exists('message', $body)
            ? ['message' => $body['message'], 'code' => $this->code, 'kind' => $this->kind->value] + $body
            : $body;
    }
}
