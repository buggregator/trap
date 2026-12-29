<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Frontend;

use Buggregator\Trap\Module\Frontend\EventFiles;
use Buggregator\Trap\Module\Frontend\Http\EventAssets;
use Buggregator\Trap\Module\Mcp\Tool\GetEvent;
use Buggregator\Trap\Server\Application\Module\Modules;
use Buggregator\Trap\Server\Event\Asset;
use Buggregator\Trap\Server\Event\AssetFiles;
use Buggregator\Trap\Server\Event\AttachedFile;
use Buggregator\Trap\Server\Event\EmbeddedFile;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\EventStore;
use Buggregator\Trap\Server\Event\View\EventAnswer;
use Buggregator\Trap\Server\Event\View\EventText;
use Internal\Container\ObjectContainer;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Covers(EventFiles::class)]
#[Covers(EventText::class)]
#[Covers(EventAnswer::class)]
#[Covers(AssetFiles::class)]
#[Covers(EventAssets::class)]
#[Test]
final class EventFilesTest
{
    private const ASSET = '0b1b-a5e7';

    private EventStore $events;
    private ObjectContainer $container;
    private EventFiles $files;

    #[BeforeTest]
    public function createStore(): void
    {
        $this->events = new EventStore();
        $this->container = new ObjectContainer();
        $this->container->set($this->events);
        $this->files = $this->container->get(EventFiles::class);

        $assets = new \ArrayObject([
            self::ASSET => new AttachedFile(
                self::ASSET,
                new UploadedFile(Stream::create('%PDF-1.7'), 8, \UPLOAD_ERR_OK, 'invoice.pdf', 'application/pdf'),
            ),
            'logo' => new EmbeddedFile('logo', new UploadedFile(Stream::create('png'), 3, \UPLOAD_ERR_OK, null, 'image/png'), 'logo.png'),
        ]);
        $this->events->add(new Event('mail', 'smtp', [
            'subject' => 'Order confirmed',
            'attachments' => [['uri' => 'http://127.0.0.1:8000/api/smtp/attachments/mail/' . self::ASSET]],
        ], 1_000_000_000.0, assets: $assets));
    }

    public function testTextIsTheTextOfEventGet(): void
    {
        Assert::same($this->files->text('mail')->getStatusCode(), 200);
        $text = (string) $this->files->text('mail')->getBody();

        Assert::same($text, (string) $this->tool()->call(['uuid' => 'mail']));
        Assert::string($text)->contains('smtp event mail at 2001-09-09T01:46:40.000+00:00, project default');
        Assert::same($this->files->text('mail')->getHeaderLine('Content-Type'), 'text/plain; charset=utf-8');
        Assert::same($this->files->text('mail')->getHeaderLine('X-Content-Type-Options'), 'nosniff');
    }

    public function testTextIsCutAtMaxLength(): void
    {
        $this->events->add(new Event('long', 'monolog', ['message' => \str_repeat('word ', 200)], 2.0));

        $text = (string) $this->files->text('long', '100')->getBody();

        Assert::same(\mb_strlen(\strstr($text, "\n\n[Truncated", true)), 100);
        Assert::string($text)->contains('[Truncated: 100 of ');
    }

    #[DataSet(['99'])]
    #[DataSet(['ten'])]
    #[DataSet(['-100'])]
    #[DataSet(['1234567890123456789'])]
    public function testTextRefusesMaxLengthItCannotRead(string $maxLength): void
    {
        $response = $this->files->text('mail', $maxLength);

        Assert::same($response->getStatusCode(), 400);
        Assert::same(self::json($response), ['message' => 'max_length: a whole number from 100', 'code' => 400, 'kind' => 'invalid_argument']);
    }

    public function testPayloadIsTheAnswerOfEventGetWithThePathsOfTheAssets(): void
    {
        Assert::same($this->files->payload('mail')->getStatusCode(), 200);
        $answer = self::json($this->files->payload('mail'));
        $path = '/api/event/mail/assets/' . self::ASSET;

        Assert::same($answer['payload']['attachments'][0]['uri'], $path);
        Assert::same($answer['assets'], [
            ['uri' => $path, 'name' => 'invoice.pdf', 'mime_type' => 'application/pdf', 'size' => 8],
            ['uri' => '/api/event/mail/assets/logo', 'name' => 'logo.png', 'mime_type' => 'image/png', 'size' => 3],
        ]);

        $mcp = $this->tool()->call(['uuid' => 'mail', 'format' => 'payload'])->structured;
        Assert::same(
            \json_encode($answer, \JSON_UNESCAPED_SLASHES),
            \str_replace('buggregator://events/mail/assets/', '/api/event/mail/assets/', \json_encode($mcp, \JSON_UNESCAPED_SLASHES)),
        );
    }

    public function testPayloadHasTheStateOfTheEventAndLeavesOutWhatItHasNot(): void
    {
        $this->events->add(new Event('dump', 'var-dump', ['empty' => new \stdClass()], 2.0, replaceKey: 'live', sticky: true));
        $this->events->pin('dump');

        $response = $this->files->payload('dump');
        $answer = self::json($response);

        Assert::same(\array_keys($answer), [
            'uuid', 'type', 'project', 'timestamp', 'is_pinned', 'is_sticky', 'replace_key', 'summary', 'payload',
        ]);
        Assert::same(
            [$answer['uuid'], $answer['type'], $answer['project'], $answer['timestamp'], $answer['is_pinned']],
            ['dump', 'var-dump', 'default', 2, true],
        );
        Assert::same([$answer['is_sticky'], $answer['replace_key']], [true, 'live']);
        Assert::string((string) $response->getBody())->contains('"payload":{"empty":{}}');
    }

    public function testPayloadUpToTheLimitIsKept(): void
    {
        // `{"value":""}` takes 12 bytes
        $this->events->add(new Event('full', 'var-dump', ['value' => \str_repeat('x', EventAnswer::MAX_PAYLOAD_BYTES - 12)], 2.0));

        Assert::same(\strlen(self::json($this->files->payload('full'))['payload']['value']), EventAnswer::MAX_PAYLOAD_BYTES - 12);
    }

    public function testAssetsAreTheFilesOfTheEventAndTheLinksOnlyTheirs(): void
    {
        $other = new class('note') extends Asset {};
        $this->events->add(new Event('e1', 'http-dump', [
            'links' => ['/api/x/e1/note', '/api/x/e1/a+b', '/api/x/e1/aab', '/api/x/e1/42'],
        ], 2.0, assets: new \ArrayObject([
            'note' => $other,
            'a+b' => new AttachedFile('a+b', new UploadedFile(Stream::create(''), 0, \UPLOAD_ERR_OK, 'empty.txt', 'text/plain')),
            '42' => new AttachedFile('42', new UploadedFile(Stream::create('four'), 99, \UPLOAD_ERR_OK, null, null)),
        ])));
        $this->events->add(new Event('e2', 'http-dump', ['links' => ['/api/x/e2/note', '/api/x/e2/']], 3.0, assets: new \ArrayObject(['note' => $other])));

        $answer = self::json($this->files->payload('e1'));

        Assert::same($answer['payload']['links'], [
            '/api/x/e1/note',
            '/api/event/e1/assets/a%2Bb',
            '/api/x/e1/aab',
            '/api/event/e1/assets/42',
        ]);
        Assert::same($answer['assets'], [
            ['uri' => '/api/event/e1/assets/a%2Bb', 'name' => 'empty.txt', 'mime_type' => 'text/plain', 'size' => 0],
            ['uri' => '/api/event/e1/assets/42', 'name' => '42', 'mime_type' => null, 'size' => 4],
        ]);
        Assert::same(self::json($this->files->payload('e2'))['payload']['links'], ['/api/x/e2/note', '/api/x/e2/']);
        Assert::false(isset(self::json($this->files->payload('e2'))['assets']));
        Assert::same($this->files->asset('e1', 'note')->getStatusCode(), 404);
    }

    public function testPayloadPastTheLimitIsOmitted(): void
    {
        $this->events->add(new Event('huge', 'var-dump', ['value' => \str_repeat('x', EventAnswer::MAX_PAYLOAD_BYTES)], 2.0));

        $answer = self::json($this->files->payload('huge'));

        Assert::false(isset($answer['payload']));
        Assert::same($answer['payload_omitted']['reason'], 'too_large');
    }

    public function testAssetIsAFileThatRunsNothingInTheUi(): void
    {
        $this->files->asset('mail', self::ASSET)->getBody()->getContents();

        // A second read gets the bytes again
        $response = $this->files->asset('mail', self::ASSET);

        Assert::same($response->getStatusCode(), 200);
        Assert::same((string) $response->getBody(), '%PDF-1.7');
        Assert::same($response->getHeaderLine('Content-Type'), 'application/pdf');
        Assert::same($response->getHeaderLine('Content-Length'), '8');
        Assert::same($response->getHeaderLine('Content-Security-Policy'), 'sandbox');
        Assert::same($response->getHeaderLine('X-Content-Type-Options'), 'nosniff');
        Assert::string($response->getHeaderLine('Content-Disposition'))->contains('filename="invoice.pdf"');
    }

    #[DataSet(['text/plain; charset=utf-8', 'text/plain; charset=utf-8'])]
    #[DataSet([null, 'application/octet-stream'])]
    #[DataSet(['', 'application/octet-stream'])]
    #[DataSet(['text', 'application/octet-stream'], 'no subtype')]
    #[DataSet(["text/html\r\nX-Evil: 1", 'application/octet-stream'], 'a line break')]
    #[DataSet(['text/plain ', 'application/octet-stream'], 'a blank at the end')]
    #[DataSet([' text/plain', 'application/octet-stream'], 'a blank at the start')]
    #[DataSet(["text/plain\n", 'application/octet-stream'], 'a line break at the end')]
    public function testAssetHasTheMediaTypeOfTheSenderWhenAHeaderTakesIt(?string $sent, string $type): void
    {
        $this->events->add(new Event('file', 'http-dump', [], 2.0, assets: new \ArrayObject([
            'f1' => new AttachedFile('f1', new UploadedFile(Stream::create('x'), 1, \UPLOAD_ERR_OK, 'x', $sent)),
        ])));

        Assert::same($this->files->asset('file', 'f1')->getHeaderLine('Content-Type'), $type);
    }

    public function testAssetSizeIsOfItsBytes(): void
    {
        $this->events->add(new Event('file', 'http-dump', [], 2.0, assets: new \ArrayObject([
            'f1' => new AttachedFile('f1', new UploadedFile(Stream::create('four'), 99, \UPLOAD_ERR_OK, 'x', 'text/plain')),
        ])));

        Assert::same($this->files->asset('file', 'f1')->getHeaderLine('Content-Length'), '4');
    }

    public function testTextOfManyByteCharactersIsCutAtMaxLengthCharacters(): void
    {
        $this->events->add(new Event('ru', 'monolog', ['message' => \str_repeat('Ошибка ', 50)], 2.0, project: 'проект'));

        $text = (string) $this->files->text('ru', '150')->getBody();

        Assert::same(\mb_strlen(\strstr($text, "\n\n[Truncated", true)), 150);
        $length = \mb_strlen((string) $this->files->text('ru', '100000')->getBody());
        Assert::string($text)->contains("[Truncated: 150 of {$length} characters shown.");
    }

    public function testAssetOfAStreamOfNoKnownSizeHasTheSizeTheSenderTold(): void
    {
        $file = static fn(?int $size): UploadedFileInterface => new class($size) implements UploadedFileInterface {
            public function __construct(private readonly ?int $size) {}

            public function getStream(): StreamInterface
            {
                return new class implements StreamInterface {
                    private readonly StreamInterface $inner;

                    public function __construct()
                    {
                        $this->inner = Stream::create('bytes');
                    }

                    public function __toString(): string
                    {
                        return (string) $this->inner;
                    }

                    public function getSize(): ?int
                    {
                        return null;
                    }

                    public function close(): void {}

                    public function detach()
                    {
                        return null;
                    }

                    public function tell(): int
                    {
                        return $this->inner->tell();
                    }

                    public function eof(): bool
                    {
                        return $this->inner->eof();
                    }

                    public function isSeekable(): bool
                    {
                        return true;
                    }

                    public function seek(int $offset, int $whence = \SEEK_SET): void
                    {
                        $this->inner->seek($offset, $whence);
                    }

                    public function rewind(): void
                    {
                        $this->inner->rewind();
                    }

                    public function isWritable(): bool
                    {
                        return false;
                    }

                    public function write(string $string): int
                    {
                        return 0;
                    }

                    public function isReadable(): bool
                    {
                        return true;
                    }

                    public function read(int $length): string
                    {
                        return $this->inner->read($length);
                    }

                    public function getContents(): string
                    {
                        return $this->inner->getContents();
                    }

                    public function getMetadata(?string $key = null): mixed
                    {
                        return null;
                    }
                };
            }

            public function moveTo(string $targetPath): void {}

            public function getSize(): ?int
            {
                return $this->size;
            }

            public function getError(): int
            {
                return \UPLOAD_ERR_OK;
            }

            public function getClientFilename(): ?string
            {
                return 'b.bin';
            }

            public function getClientMediaType(): ?string
            {
                return null;
            }
        };
        $this->events->add(new Event('e3', 'http-dump', [], 2.0, assets: new \ArrayObject([
            'told' => new AttachedFile('told', $file(7)),
            'none' => new AttachedFile('none', $file(null)),
        ])));

        Assert::same(\array_column(self::json($this->files->payload('e3'))['assets'], 'size'), [7, 0]);
    }

    public function testTimeOfTheTextIsInMillisecondsOfTheNearestMicrosecond(): void
    {
        Assert::same(EventText::time(1.0009996), '1970-01-01T00:00:01.001+00:00');
        Assert::same(EventText::time(1.0009994), '1970-01-01T00:00:01.000+00:00');
    }

    public function testFileOfAFailedUploadIsNoAsset(): void
    {
        $this->events->add(new Event('e4', 'http-dump', [], 2.0, assets: new \ArrayObject([
            'f1' => new AttachedFile('f1', new UploadedFile(Stream::create(''), 0, \UPLOAD_ERR_NO_FILE, 'x', 'text/plain')),
        ])));

        Assert::false(isset(self::json($this->files->payload('e4'))['assets']));
        Assert::same($this->files->asset('e4', 'f1')->getStatusCode(), 404);
    }

    public function testAssetDownloadsUnderItsListedName(): void
    {
        Assert::string($this->files->asset('mail', 'logo')->getHeaderLine('Content-Disposition'))
            ->contains('filename="logo.png"');
    }

    public function testEventOrAssetThatIsNotThereIsNotFound(): void
    {
        foreach ([
            $this->files->text('gone'),
            $this->files->payload('gone'),
            $this->files->asset('gone', self::ASSET),
            $this->files->asset('mail', 'nothing'),
        ] as $response) {
            Assert::same($response->getStatusCode(), 404);
            Assert::same(self::json($response)['code'], 404);
        }
        Assert::string(self::json($this->files->asset('gone', self::ASSET))['message'])->contains('No such event');
    }

    public function testRouteOfTheFilesAnswersABadParameterWith400(): void
    {
        $this->container->set($this->container->make(Modules::class, ['list' => []]));
        $assets = $this->container->get(EventAssets::class);
        $next = static fn(): never => throw new \LogicException('Not routed');
        $this->events->add(new Event('a1b2', 'monolog', ['message' => 'Hello'], 2.0));

        $response = $assets->handle(new ServerRequest('GET', '/api/event/a1b2/text?max_length[]=1'), $next);

        Assert::same($response->getStatusCode(), 400);
        Assert::string(self::json($response)['message'])->contains('max_length');
        Assert::same(self::json($response)['code'], 400);
        Assert::same($assets->handle(new ServerRequest('GET', '/api/event/a1b2/text'), $next)->getStatusCode(), 200);
    }

    private static function json(ResponseInterface $response): array
    {
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');

        return \json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function tool(): GetEvent
    {
        return $this->container->get(GetEvent::class);
    }
}
