<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Ntfy;

use App\Config\Config;
use App\Notifications\ChatMessageChoices;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Ntfy\NtfyTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * An ntfy request is a JSON publish to the server's root, with the topic in the body, the
 * title, the sentence and its facts in Markdown, a tag for the tone, and the app link as the
 * click action and a button.
 */
final class NtfyTargetSenderTest extends TestCase
{
    public function testTheRequestMatchesTheRecordedFixture(): void
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.example.test/alerts', 'token' => 'tk_abc']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $built = $request->getValue();
        self::assertSame('https://ntfy.example.test/', $built->url);
        self::assertContains('Authorization: Bearer tk_abc', $built->headers);
        self::assertSame(ChatDeliveryFactory::fixture('ntfy-task-failed.json'), json_decode($built->body, true));
    }

    public function testAServerUnderAPathPublishesToThatPath(): void
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), ''), new FixedPosters()))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'http://ops:s%40fe@home.example.test:8080/ntfy/media-alerts/']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::envelope('task.finished', "'Update Library Statistics' finished.")),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $built = $request->getValue();
        self::assertSame('http://home.example.test:8080/ntfy/', $built->url);
        self::assertContains('Authorization: Basic ' . base64_encode('ops:s@fe'), $built->headers);
        self::assertSame(
            ['topic' => 'media-alerts', 'title' => 'Task Finished', 'message' => "'Update Library Statistics' finished.", 'markdown' => true, 'tags' => ['white_check_mark']],
            json_decode($built->body, true),
            'No Tabularr Address means no click and no button.',
        );
    }

    public function testAMessagePastTheTextLimitIsCutAtACharacter(): void
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.sh/alerts']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed(str_repeat('é', 3000))),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertIsString($decoded['message']);
        self::assertLessThanOrEqual(NtfyTargetSender::MESSAGE_MAX_BYTES, strlen($decoded['message']));
        self::assertGreaterThan(NtfyTargetSender::MESSAGE_MAX_BYTES - 10, strlen($decoded['message']));
        self::assertStringContainsString("é…\n\n- **Started By:** Sonarr\n", $decoded['message'], 'The sentence gives way and the facts stay.');
        self::assertStringEndsWith('- **Error:** The disk holding the library is full.', $decoded['message']);
    }

    /**
     * A template written over several lines formats nothing: a number, a dash, a plus or an
     * equals sign that opens a line is escaped, and a version number stays as it is.
     */
    public function testACustomTemplateOverSeveralLinesFormatsNothing(): void
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), ''), new FixedPosters()))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.sh/alerts'], [ChatMessageChoices::SETTING => [
                'task.failed' => [ChatMessageChoices::TEMPLATE => "1. {subject}\n- {error}\n+ more\n===\n2) 0.1.0", ChatMessageChoices::HIDDEN_FACTS => ['duration', 'target', 'files', 'error']],
            ]]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertSame(
            "1\\. Convert \\*VTT\\* Subtitles\\_v2\n\\- The disk holding the library is full.\n\\+ more\n\\===\n2\\) 0.1.0\n\n- **Started By:** Sonarr",
            $decoded['message'],
        );
    }

    /** A title and an update offer view buttons beside Open in Tabularr, at most three. */
    public function testTheExtraLinksBecomeViewButtons(): void
    {
        $request = (new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.sh/alerts']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::envelope('title.added', 'Added Lake George to Videos.', [
                'title' => ['id' => 69774, 'kind' => 'movie', 'name' => 'Lake George', 'year' => 2025, 'imdbId' => 'tt30954182', 'tmdbId' => 1291487],
            ])),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertSame('Title Added: Lake George (2025)', $decoded['title']);
        self::assertSame(['information_source'], $decoded['tags']);
        self::assertSame([
            ['action' => 'view', 'label' => 'Open in Tabularr', 'url' => 'https://media.example.test/tabularr/media/title/69774/lake-george'],
            ['action' => 'view', 'label' => 'IMDb', 'url' => 'https://www.imdb.com/title/tt30954182/'],
            ['action' => 'view', 'label' => 'TMDB', 'url' => 'https://www.themoviedb.org/movie/1291487'],
        ], $decoded['actions']);
    }

    public function testAnAddressWithNoTopicIsRefusedWithoutNamingIt(): void
    {
        $sender = new NtfyTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        foreach (['', 'https://ntfy.sh', 'https://ntfy.sh/', 'https://ntfy.sh/bad.topic', 'https://ntfy.sh/alerts?auth=x', 'mailto:ntfy.sh/alerts'] as $url) {
            $refusal = $sender->refusal(ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => $url]));

            self::assertNotNull($refusal, $url);
            self::assertStringNotContainsString('alerts', $refusal);
        }
        self::assertNotNull($sender->refusal(ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.sh/alerts', 'token' => "tk\r\nX-Injected: 1"])));
    }
}
