<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Client\Api\Stub;

/**
 * A PHP process that answers one HTTP request with canned bytes: the transport blocks on its socket, so the server
 * can't run in the test process.
 */
final class CannedServer
{
    public readonly int $port;

    /** @var resource */
    private $process;

    private readonly string $record;

    /**
     * @param list<string> $pieces Written one by one, `$pause` seconds apart.
     * @param float $hold Seconds to keep the connection open after the last piece.
     */
    public function __construct(array $pieces, float $pause = 0.0, float $hold = 0.0)
    {
        $this->record = (string) \tempnam(\sys_get_temp_dir(), 'trap-api-request-');
        $spec = \base64_encode(\json_encode(
            ['pieces' => $pieces, 'pause' => $pause, 'hold' => $hold, 'record' => $this->record],
            \JSON_THROW_ON_ERROR,
        ));
        $this->process = \proc_open(
            [\PHP_BINARY, __DIR__ . '/canned-server.inc', $spec],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        ) ?: throw new \RuntimeException('Unable to start the canned server.');
        \fclose($pipes[0]);
        $port = (int) \fgets($pipes[1]);
        $port > 0 or throw new \RuntimeException('The canned server did not start: ' . \stream_get_contents($pipes[2]));
        $this->port = $port;
    }

    public function url(string $path = '/api/settings'): string
    {
        return "http://127.0.0.1:{$this->port}{$path}";
    }

    /**
     * The request as the server read it, once it has answered.
     */
    public function request(): string
    {
        return (string) \file_get_contents($this->record);
    }

    public function __destruct()
    {
        $status = \proc_get_status($this->process);
        if ($status['running']) {
            \PHP_OS_FAMILY === 'Windows'
                ? \exec("taskkill /F /T /PID {$status['pid']} 2>NUL")
                : \proc_terminate($this->process, 9);
        }
        \proc_close($this->process);
        @\unlink($this->record);
    }
}
