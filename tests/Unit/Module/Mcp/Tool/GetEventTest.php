<?php

declare(strict_types=1);

namespace Buggregator\Trap\Tests\Unit\Module\Mcp\Tool;

use Buggregator\Trap\Module\HttpDump\Frame as HttpFrame;
use Buggregator\Trap\Module\Mailer\Frame as SmtpFrame;
use Buggregator\Trap\Module\Mailer\Message as SmtpMessage;
use Buggregator\Trap\Module\Mcp\ErrorKind;
use Buggregator\Trap\Module\Mcp\Tool\GetEvent;
use Buggregator\Trap\Module\Mcp\ToolError;
use Buggregator\Trap\Module\Mcp\ToolResult;
use Buggregator\Trap\Server\Event\AssetFiles;
use Buggregator\Trap\Server\Event\Event;
use Buggregator\Trap\Server\Event\ReplaceKey;
use Buggregator\Trap\Server\Event\View\EventAnswer;
use Buggregator\Trap\Server\Event\View\EventText;
use Buggregator\Trap\Server\Proto\Frame\Binary;
use Buggregator\Trap\Server\Traffic\Message\Multipart\Field;
use Buggregator\Trap\Server\Traffic\Message\Multipart\File;
use Buggregator\Trap\Support\Json;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\ScriptedView;
use Buggregator\Trap\Tests\Unit\Module\Mcp\Stub\Trap;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataSet;
use Testo\Expect;
use Testo\Test;

#[Covers(EventText::class)]
#[Covers(EventAnswer::class)]
#[Covers(AssetFiles::class)]
#[Test]
#[Covers(GetEvent::class)]
final class GetEventTest
{
    public function testHeaderThenText(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::dump(['order' => 'get-event'], ['project' => 'shop']));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)
            ->startsWith("var-dump event {$record->event->uuid} at 2023-11-14T22:13:20.500+00:00, project shop\n"
                . "array:1 [ \"order\" => \"get-event\" ]\n\nDUMP\n")
            ->contains("  \"order\" => \"get-event\"\n")
            ->notContains("\e[");
    }

    public function testHeaderTellsTheReplaceKeyAndPin(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('health', context: ['replace_key' => 'health']));
        $trap->store->pin($record->event->uuid);

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains(', updated in place by replace key `health`, pinned' . "\n");
    }

    public function testKeyWithLineBreaksKeepsTheHeaderOneLine(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('health', context: ['replace_key' => "a\nb`c"]));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains(', updated in place by replace key `a b c`' . "\n");
    }

    public function testLongTextIsTruncated(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::dump(\str_repeat('long ', 100)));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid, 'max_length' => 120]);

        [$kept, $notice] = \explode("\n\n[Truncated: ", $text);
        Assert::same(\mb_strlen($kept), 120);
        Assert::string($notice)->matchesRegex('/^120 of \d+ characters shown\. Call again with a larger `max_length` for more\.]$/');
    }

    public function testTextIsCutFromTheCache(): void
    {
        $trap = Trap::scripted();
        $record = $trap->store->add(ScriptedView::event('long', \str_repeat('x', 200_000)));
        $tool = $trap->get(GetEvent::class);
        $header = "scripted event long at 1970-01-01T00:00:01.000+00:00, project default\nscripted\n\n";
        $length = \strlen($header) + 200_000;

        $first = $tool->call(['uuid' => 'long', 'max_length' => 1_000]);
        $second = $tool->call(['uuid' => 'long']);

        Assert::same(
            $first,
            $header . \str_repeat('x', 1_000 - \strlen($header))
                . "\n\n[Truncated: 1000 of $length characters shown. Call again with a larger `max_length` for more.]",
        );
        Assert::string($second)->startsWith($header . 'xxx')->contains("[Truncated: 50000 of $length characters");
        Assert::same($trap->view()->renders, 1);
    }

    public function testWholeTextIsRendered(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('long', \str_repeat('x', 200_000)));
        $tool = $trap->get(GetEvent::class);
        $tool->call(['uuid' => 'long']);

        $text = $tool->call(['uuid' => 'long', 'max_length' => 1_000_000]);

        Assert::string($text)->endsWith(\str_repeat('x', 200_000))->notContains('[Truncated');
        Assert::same($trap->view()->renders, 2);
    }

    public function testShortTextIsKept(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('short'));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid, 'max_length' => 100_000]);

        Assert::string($text)->contains('MONOLOG')->notContains('[Truncated');
    }

    public function testLogContextKeepsItsKeys(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('m', context: ['n' => 1, 'addr' => '127.0.0.1:19999']));

        $text = $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);

        Assert::string($text)->contains("context:\n            n: 1\n            addr: 127.0.0.1:19999\n");
    }

    public function testUnknownEventFails(): void
    {
        try {
            (new Trap())->get(GetEvent::class)->call(['uuid' => 'missing']);
            Assert::fail('The call must fail.');
        } catch (ToolError $e) {
            Assert::same($e->kind, ErrorKind::NotFound);
            Assert::same($e->getMessage(), 'No event with UUID `missing`: it may have been deleted. Call `events_list` for the current UUIDs.');
        }
    }

    public function testDeletedEventFails(): never
    {
        $trap = new Trap();
        $record = $trap->add(Trap::log('deleted'));
        $trap->store->delete($record->event->uuid);

        Expect::exception(ToolError::class)->withMessageContaining('No event with UUID');

        $trap->get(GetEvent::class)->call(['uuid' => $record->event->uuid]);
    }

    #[DataSet([[], '`uuid` must be a non-empty string.'], 'no UUID')]
    #[DataSet([['uuid' => ''], '`uuid` must be a non-empty string.'], 'empty UUID')]
    #[DataSet([['uuid' => 1], '`uuid` must be a non-empty string.'], 'UUID number')]
    #[DataSet([['id' => 'x'], '`uuid` must be a non-empty string.'], 'old name')]
    #[DataSet([['uuid' => 'x', 'max_length' => 99], '`max_length` must be an integer from 100 to'], 'small limit')]
    public function testInvalidArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        (new Trap())->get(GetEvent::class)->call($arguments);
    }

    public function testDescription(): void
    {
        $tool = (new Trap())->get(GetEvent::class);

        Assert::same($tool->name(), 'event_get');
        Assert::same($tool->oldRoute()->name, 'get_event');
        Assert::same($tool->oldRoute()->arguments, ['id' => 'uuid']);
        Assert::same($tool->title(), 'Get event');
        Assert::string($tool->description())->contains('plain text')->contains('`format: payload`')->contains('`events_list`');
        Assert::same($tool->inputSchema()['required'], ['uuid']);
        Assert::same($tool->inputSchema()['properties']['format']['enum'], ['text', 'payload']);
        Assert::null($tool->outputSchema(), '`format: text` returns plain text, with no structured content.');
        Assert::same($tool->annotations(), ['readOnlyHint' => true, 'openWorldHint' => false]);
    }

    public function testOldRouteTakesNoFormat(): void
    {
        $tool = (new Trap())->get(GetEvent::class);

        Assert::same(\array_keys($tool->oldRoute()->inputSchema($tool->inputSchema())['properties']), ['id', 'max_length']);
    }

    public function testPayloadOfDump(): void
    {
        $trap = new Trap();
        $record = $trap->add(Trap::dump(['order' => 'get-event'], ['project' => 'shop']));
        $trap->store->pin($record->event->uuid);

        $result = self::payload($trap, $record->event->uuid);

        $object = $result->structured;
        Assert::same(
            \array_keys($object),
            ['uuid', 'type', 'project', 'timestamp', 'is_pinned', 'summary', 'fields', 'payload'],
        );
        Assert::same($object['uuid'], $record->event->uuid);
        Assert::same($object['type'], 'var-dump');
        Assert::same($object['project'], 'shop');
        Assert::same($object['timestamp'], 1_700_000_000.5);
        Assert::true($object['is_pinned']);
        Assert::same($object['summary'], 'array:1 [ "order" => "get-event" ]');
        Assert::equals(
            $object['payload'],
            \json_decode(Json::encode($record->event->payload), false),
            'The whole payload the web UI gets.',
        );
        Assert::same($result->content, []);
    }

    public function testPayloadKeepsAnEmptyObject(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(new Event('e1', 'scripted', ['text' => 'x', 'context' => new \stdClass()], 1.0, replaceKey: 'k', sticky: true));

        $object = self::payload($trap, 'e1')->structured;

        Assert::same(Json::encode($object['payload']), '{"text":"x","context":{}}');
        Assert::same($object['replace_key'], 'k');
        Assert::true($object['is_sticky']);
        Assert::false($object['is_pinned']);
    }

    public function testPayloadOfMailLinksItsAssets(): void
    {
        $trap = new Trap();
        $logo = new File(['Content-Disposition' => ['inline; name="logo"'], 'Content-Type' => ['image/png']], 'logo', 'logo.png');
        $logo->setStream(Stream::create('PNG-bytes'));
        $invoice = new File(['Content-Disposition' => ['attachment; filename="invoice.pdf"'], 'Content-Type' => ['application/pdf']], 'invoice', 'invoice.pdf');
        $invoice->setStream(Stream::create('%PDF-1.7'));
        $message = SmtpMessage::create(protocol: [], headers: [])
            ->withMessages([new Field(['Content-Type' => ['text/html']], value: '<p>Hi</p><img src="cid:logo">')])
            ->withAttachments([$logo, $invoice]);
        $record = $trap->add(new SmtpFrame($message));
        $uuid = $record->event->uuid;
        $ids = \array_keys(\iterator_to_array($record->event->assets ?? []));

        $result = self::payload($trap, $uuid);

        $logoUri = "buggregator://events/$uuid/assets/{$ids[0]}";
        $invoiceUri = "buggregator://events/$uuid/assets/{$ids[1]}";
        Assert::same($result->structured['payload']->html, "<p>Hi</p><img src=\"$logoUri\">");
        Assert::same($result->structured['assets'], [
            ['uri' => $logoUri, 'name' => 'logo.png', 'mime_type' => 'image/png', 'size' => 9],
            ['uri' => $invoiceUri, 'name' => 'invoice.pdf', 'mime_type' => 'application/pdf', 'size' => 8],
        ]);
        Assert::same($result->content, [
            ['type' => 'resource_link', 'uri' => $logoUri, 'name' => 'logo.png', 'mimeType' => 'image/png', 'size' => 9],
            ['type' => 'resource_link', 'uri' => $invoiceUri, 'name' => 'invoice.pdf', 'mimeType' => 'application/pdf', 'size' => 8],
        ]);
        Assert::string(Json::encode($result->structured))->notContains('/api/smtp/')->notContains('PNG-bytes');
    }

    public function testPayloadOfMailReplacedByItsKeyLinksItsAssets(): void
    {
        $trap = new Trap();
        $mail = static function (string $html, File ...$files): SmtpFrame {
            return new SmtpFrame(SmtpMessage::create(protocol: [], headers: [ReplaceKey::HEADER => ['digest']])
                ->withMessages([new Field(['Content-Type' => ['text/html']], value: $html)])
                ->withAttachments($files));
        };
        $logo = new File(['Content-Disposition' => ['inline; name="logo"'], 'Content-Type' => ['image/png']], 'logo', 'logo.png');
        $logo->setStream(Stream::create('PNG-bytes'));
        $first = $trap->add($mail('<p>Draft</p>'));
        $second = $trap->add($mail('<img src="cid:logo">', $logo));
        $uuid = $first->event->uuid;
        $id = \array_key_first(\iterator_to_array($second->event->assets ?? []));

        $result = self::payload($trap, $uuid);

        Assert::same($second->event->uuid, $uuid, 'Stored under the UUID of the first mail.');
        Assert::same($result->structured['payload']->html, "<img src=\"buggregator://events/$uuid/assets/$id\">");
    }

    public function testPayloadOfRequestLinksItsFiles(): void
    {
        $trap = new Trap();
        $request = (new ServerRequest('POST', 'http://localhost/upload'))
            ->withUploadedFiles(['doc' => new UploadedFile(Stream::create('abc'), 3, \UPLOAD_ERR_OK, 'doc.txt', 'text/plain')]);
        $record = $trap->add(new HttpFrame($request));
        $uuid = $record->event->uuid;
        $id = \array_key_first(\iterator_to_array($record->event->assets ?? []));

        $result = self::payload($trap, $uuid);

        $uri = "buggregator://events/$uuid/assets/$id";
        Assert::same($result->structured['payload']->request->files[0]->uri, $uri);
        Assert::same($result->structured['assets'], [['uri' => $uri, 'name' => 'doc.txt', 'mime_type' => 'text/plain', 'size' => 3]]);
        Assert::count($result->content, 1);
    }

    public function testPayloadOfBinaryDataHoldsNoBytes(): void
    {
        $trap = new Trap();
        $bytes = "\x1f\x8b\x08\x00" . \str_repeat("\xAB", 100);
        $record = $trap->add(new Binary(Stream::create($bytes)));
        $uuid = $record->event->uuid;
        $id = \array_key_first(\iterator_to_array($record->event->assets ?? []));

        $result = self::payload($trap, $uuid);

        $payload = (array) $result->structured['payload'];
        Assert::same(\array_keys($payload), ['title', 'size', 'format', 'entropy', 'entropy_bytes']);
        Assert::same($payload['title'], 'Binary data: gzip data');
        Assert::same($payload['size'], 104);
        Assert::same($payload['format']->id, 'gzip');
        Assert::same($payload['entropy_bytes'], 104);
        Assert::same($result->structured['assets'][0]['uri'], "buggregator://events/$uuid/assets/$id");
        Assert::same($result->structured['assets'][0]['size'], 104);
        Assert::same($result->structured['assets'][0]['mime_type'], 'application/octet-stream');
        Assert::string(Json::encode($result->structured))->notContains(\base64_encode($bytes))->notContains('/api/binary/');
    }

    public function testLargePayloadIsOmitted(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('big', \str_repeat('x', GetEvent::MAX_PAYLOAD_BYTES)));

        $object = self::payload($trap, 'big')->structured;

        Assert::false(\array_key_exists('payload', $object));
        Assert::same($object['payload_omitted'], [
            'reason' => 'too_large',
            'size' => GetEvent::MAX_PAYLOAD_BYTES + \strlen('{"text":""}'),
            'limit' => GetEvent::MAX_PAYLOAD_BYTES,
        ]);
        Assert::same($object['summary'], 'scripted');
    }

    public function testPayloadAtTheLimitIsKept(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('edge', \str_repeat('x', GetEvent::MAX_PAYLOAD_BYTES - \strlen('{"text":""}'))));

        $object = self::payload($trap, 'edge')->structured;

        Assert::true(\array_key_exists('payload', $object));
        Assert::false(\array_key_exists('payload_omitted', $object));
    }

    public function testDefaultMaxLengthWithPayloadIsNotSent(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('e1', 'x'));

        $result = $trap->get(GetEvent::class)->call(['uuid' => 'e1', 'format' => 'payload', 'max_length' => 50_000]);

        Assert::instanceOf($result, ToolResult::class);
    }

    public function testTextIsTheDefaultFormat(): void
    {
        $trap = Trap::scripted();
        $trap->store->add(ScriptedView::event('e1', 'x'));

        Assert::string($trap->get(GetEvent::class)->call(['uuid' => 'e1', 'format' => 'text']))->endsWith("\n\nx");
    }

    #[DataSet([['uuid' => 'x', 'format' => 'payload', 'max_length' => 1_000], '`max_length` is of `format: text` only'], 'limit of payload')]
    #[DataSet([['uuid' => 'x', 'format' => 'json'], '`format` must be one of: text, payload.'], 'unknown format')]
    public function testInvalidPayloadArguments(array $arguments, string $message): never
    {
        Expect::exception(\InvalidArgumentException::class)->withMessageContaining($message);

        (new Trap())->get(GetEvent::class)->call($arguments);
    }

    private static function payload(Trap $trap, string $uuid): ToolResult
    {
        $result = $trap->get(GetEvent::class)->call(['uuid' => $uuid, 'format' => 'payload']);
        \assert($result instanceof ToolResult);

        return $result;
    }
}
