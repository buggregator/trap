<?php

/**
 * Accepts one connection on a free port, records the request, writes canned pieces of an answer and holds the
 * connection open for a while. Prints the port first.
 *
 * Argument: base64 of JSON `{"pieces": [string], "pause": seconds, "hold": seconds, "record": path}`.
 */

declare(strict_types=1);

/** @var array{pieces: list<string>, pause: float, hold: float, record: string} $spec */
$spec = \json_decode((string) \base64_decode($argv[1] ?? ''), true, 512, \JSON_THROW_ON_ERROR);
$server = \stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage) ?: exit(1);
$name = (string) \stream_socket_get_name($server, false);
echo \substr($name, \strrpos($name, ':') + 1), "\n";
\fflush(\STDOUT);

$connection = \stream_socket_accept($server, 10) ?: exit(2);
$data = '';
while (!\str_contains($data, "\r\n\r\n") && !\feof($connection)) {
    $data .= (string) \fread($connection, 8192);
}
[$head, $body] = \explode("\r\n\r\n", $data, 2) + [1 => ''];
$length = \preg_match('/^Content-Length: *(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
while (\strlen($body) < $length && !\feof($connection)) {
    $body .= (string) \fread($connection, 8192);
}
\file_put_contents($spec['record'], $head . "\r\n\r\n" . $body);

foreach ($spec['pieces'] as $piece) {
    \fwrite($connection, $piece);
    \fflush($connection);
    \usleep((int) ($spec['pause'] * 1_000_000));
}
\usleep((int) ($spec['hold'] * 1_000_000));
\fclose($connection);
