<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\ImageCache\CoverImage;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationHttpRequest;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Ntfy\NtfyTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * Each chat type attaches the poster of the title an event names as its service takes a file,
 * keeps the same message without it for a server that refuses the file, and sends a title
 * with no poster, or an event with no title, as the plain message alone.
 */
final class ChatPosterRequestsTest extends TestCase
{
    private const string DISCORD = 'https://discord.com/api/webhooks/123456789012345678/AbC-dEf_123';
    private const string NTFY = 'https://ntfy.example.test/alerts';
    private const string APPRISE = 'https://apprise.example.test/notify/lab';

    public function testDiscordSendsThePosterAsTheFileItsThumbnailNames(): void
    {
        $posters = new FixedPosters(FixedPosters::png(3000));

        $request = $this->discord($posters, $this->titleAdded());

        self::assertSame([501], $posters->asked);
        self::assertSame(self::DISCORD, $request->url);
        $parts = self::parts($request);
        self::assertSame(['payload_json', 'files[0]'], array_keys($parts));
        self::assertSame('application/json', $parts['payload_json']['type']);
        self::assertSame(FixedPosters::png(3000)->body, $parts['files[0]']['body']);
        self::assertSame('poster.png', $parts['files[0]']['filename']);
        self::assertSame('image/png', $parts['files[0]']['type']);
        $payload = self::object(json_decode($parts['payload_json']['body'], true));
        $embed = self::object(self::object($payload['embeds'] ?? null)[0] ?? null);
        self::assertSame(['url' => 'attachment://poster.png'], $embed['thumbnail'] ?? null);
        self::assertSame([['id' => 0, 'filename' => 'poster.png']], $payload['attachments'] ?? null);
        self::assertSame(['parse' => []], $payload['allowed_mentions'] ?? null);
        self::assertSame('Title Added: Lake George (2025)', $embed['title'] ?? null);

        $plain = $request->withoutPoster;
        self::assertNotNull($plain);
        self::assertSame(DiscordTargetSender::POSTER_REFUSALS, $request->refusalStatuses);
        self::assertContains('Content-Type: application/json', $plain->headers);
        $plainPayload = self::object(json_decode($plain->body, true));
        self::assertArrayNotHasKey('attachments', $plainPayload);
        unset($embed['thumbnail'], $payload['attachments']);
        $payload['embeds'] = [$embed];
        self::assertSame($plainPayload, $payload, 'The plain message is the same message without the poster.');
    }

    public function testNtfySendsThePosterAsTheBodyAndTheMessageInHeaders(): void
    {
        $request = $this->ntfy(new FixedPosters(FixedPosters::png(3000)), $this->titleAdded());

        self::assertSame(self::NTFY, $request->url, 'A file goes to the topic itself.');
        self::assertSame(FixedPosters::png(3000)->body, $request->body);
        $headers = self::headers($request);
        self::assertSame('poster.png', $headers['X-Filename']);
        self::assertSame('image/png', $headers['Content-Type']);
        self::assertSame('yes', $headers['X-Markdown']);
        self::assertSame('information_source', $headers['X-Tags']);
        self::assertSame('https://media.example.test/tabularr/media/title/501/lake-george', $headers['X-Click']);
        self::assertSame('Title Added: Lake George (2025)', $headers['X-Title'], 'Plain ASCII travels as it is.');

        $plain = $request->withoutPoster;
        self::assertNotNull($plain);
        self::assertSame('https://ntfy.example.test/', $plain->url);
        self::assertSame(NtfyTargetSender::POSTER_REFUSALS, $request->refusalStatuses);
        $publish = self::object(json_decode($plain->body, true));
        self::assertSame($publish['message'] ?? null, self::word($headers['X-Message']));
        self::assertSame($publish['actions'] ?? null, json_decode(self::word($headers['X-Actions']), true));
    }

    /** ntfy reads a backslash and an n in a header message as a line break, so the escaped backslash is written as an entity there. */
    public function testNtfyHeadersCarryUnicodeAsRfc2047AndNeverABackslashBeforeAnN(): void
    {
        $request = $this->ntfy(new FixedPosters(FixedPosters::png()), $this->titleAdded('Amélie', 'Added C:\\new\\name.mkv.', 2001));

        $headers = self::headers($request);
        self::assertStringStartsWith('=?UTF-8?B?', $headers['X-Title']);
        self::assertSame('Title Added: Amélie (2001)', self::word($headers['X-Title']));
        $message = self::word($headers['X-Message']);
        self::assertStringStartsWith('Added C:&#92;new&#92;name.mkv.', $message);
        self::assertStringNotContainsString('\\n', $message);
        $plain = $request->withoutPoster;
        self::assertNotNull($plain);
        $publish = self::object(json_decode($plain->body, true));
        self::assertIsString($publish['message'] ?? null);
        self::assertStringStartsWith('Added C:\\\\new\\\\name.mkv.', $publish['message'], 'The JSON publish keeps the Markdown escape.');
    }

    public function testAppriseSendsThePosterAsItsAttachmentBesideTheFields(): void
    {
        $request = $this->apprise(new FixedPosters(FixedPosters::png(3000)), $this->titleAdded());

        self::assertSame(self::APPRISE, $request->url);
        $parts = self::parts($request);
        self::assertSame(['title', 'body', 'type', 'format', 'attach'], array_keys($parts));
        self::assertSame('Title Added: Lake George (2025)', $parts['title']['body']);
        self::assertSame('info', $parts['type']['body']);
        self::assertSame('text', $parts['format']['body']);
        self::assertSame(FixedPosters::png(3000)->body, $parts['attach']['body']);
        self::assertSame('poster.png', $parts['attach']['filename']);

        $plain = $request->withoutPoster;
        self::assertNotNull($plain);
        self::assertSame(AppriseTargetSender::POSTER_REFUSALS, $request->refusalStatuses);
        self::assertNotContains(424, $request->refusalStatuses, 'A 424 means some services already received it.');
        $fields = self::object(json_decode($plain->body, true));
        self::assertSame($fields['body'] ?? null, $parts['body']['body']);
    }

    public function testATitleWithNoPosterSendsThePlainMessage(): void
    {
        $posters = new FixedPosters();
        $envelope = $this->titleAdded();

        foreach ([$this->discord($posters, $envelope), $this->ntfy($posters, $envelope), $this->apprise($posters, $envelope)] as $request) {
            self::assertNull($request->withoutPoster);
            self::assertSame([], $request->refusalStatuses);
            self::assertContains('Content-Type: application/json', $request->headers);
        }
        self::assertSame([501, 501, 501], $posters->asked);
    }

    public function testAFileChangeAttachesItsTitlesPosterAndATaskEventAsksForNone(): void
    {
        $posters = new FixedPosters(FixedPosters::png());
        $fileChanged = ChatDeliveryFactory::envelope('file.changed', 'Renamed.', [
            'jobId' => 77,
            'title' => ['id' => 9, 'kind' => 'series', 'name' => 'Mushi-Shi', 'year' => 2005],
        ]);

        self::assertNotNull($this->discord($posters, $fileChanged)->withoutPoster);
        self::assertNull($this->discord($posters, ChatDeliveryFactory::taskFailed())->withoutPoster);
        self::assertSame([9], $posters->asked);
    }

    public function testBytesThatAreNoImageSendThePlainMessage(): void
    {
        $request = $this->discord(new FixedPosters(new CoverImage('Not an image', 'image/jpeg')), $this->titleAdded());

        self::assertNull($request->withoutPoster);
        self::assertContains('Content-Type: application/json', $request->headers);
    }

    /** @return array<string, mixed> */
    private function titleAdded(string $name = 'Lake George', string $message = 'Lake George (2025) was added.', int $year = 2025): array
    {
        return ChatDeliveryFactory::envelope('title.added', $message, [
            'title'   => ['id' => 501, 'kind' => 'movie', 'name' => $name, 'year' => $year, 'externalIds' => []],
            'library' => ['id' => 2, 'name' => 'Movies'],
        ]);
    }

    /** @param array<string, mixed> $envelope */
    private function discord(FixedPosters $posters, array $envelope): NotificationHttpRequest
    {
        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), $posters))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::DISCORD]),
            ChatDeliveryFactory::delivery($envelope),
            1,
        );
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $request->getValue();
    }

    /** @param array<string, mixed> $envelope */
    private function ntfy(FixedPosters $posters, array $envelope): NotificationHttpRequest
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), $posters))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => self::NTFY]),
            ChatDeliveryFactory::delivery($envelope),
            1,
        );
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $request->getValue();
    }

    /** @param array<string, mixed> $envelope */
    private function apprise(FixedPosters $posters, array $envelope): NotificationHttpRequest
    {
        $request = (new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), $posters))->request(
            ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => self::APPRISE]),
            ChatDeliveryFactory::delivery($envelope),
            1,
        );
        self::assertTrue($request->isSuccess(), $request->getMessage());

        return $request->getValue();
    }

    /** @return array<string, string> each header's value by its name */
    private static function headers(NotificationHttpRequest $request): array
    {
        $headers = [];
        foreach ($request->headers as $header) {
            [$name, $value] = explode(': ', $header, 2);
            $headers[$name] = $value;
        }

        return $headers;
    }

    /** @return array<mixed> */
    private static function object(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /** The text of an RFC 2047 word, or the value itself when it is none. */
    private static function word(string $value): string
    {
        return preg_match('/^=\?UTF-8\?B\?(.*)\?=$/', $value, $match) === 1 ? (string) base64_decode($match[1], true) : $value;
    }

    /**
     * The parts of a multipart request by field name, read with the boundary its header names.
     *
     * @return array<string, array{body: string, filename: ?string, type: ?string}>
     */
    private static function parts(NotificationHttpRequest $request): array
    {
        $type = self::headers($request)['Content-Type'] ?? '';
        if (preg_match('/^multipart\/form-data; boundary=(\S+)$/', $type, $match) !== 1) {
            self::fail('No multipart boundary in "' . $type . '".');
        }
        $chunks = explode('--' . $match[1], $request->body);
        self::assertSame("--\r\n", end($chunks));
        $parts = [];
        foreach (array_slice($chunks, 1, -1) as $chunk) {
            [$head, $body] = explode("\r\n\r\n", substr($chunk, 2), 2);
            if (preg_match('/name="([^"]+)"/', $head, $name) !== 1) {
                self::fail('A part without a name: ' . $head);
            }
            $parts[$name[1]] = [
                'body'     => substr($body, 0, -2),
                'filename' => preg_match('/filename="([^"]+)"/', $head, $file) === 1 ? $file[1] : null,
                'type'     => preg_match('/Content-Type: (\S+)/', $head, $media) === 1 ? $media[1] : null,
            ];
        }

        return $parts;
    }
}
