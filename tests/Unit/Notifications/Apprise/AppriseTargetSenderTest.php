<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Apprise;

use App\Config\Config;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\ChatMessageChoices;
use App\Notifications\NotificationTarget;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * An Apprise request posts the title, the sentence with the facts and the app link, the event's
 * tone and the target's tag, when it has one, to a saved configuration's `/notify/{key}`.
 */
final class AppriseTargetSenderTest extends TestCase
{
    public function testTheRequestMatchesTheRecordedFixture(): void
    {
        $request = (new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'https://admin:pw@apprise.example.test/notify/media']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $built = $request->getValue();
        self::assertSame('https://apprise.example.test/notify/media', $built->url);
        self::assertContains('Authorization: Basic ' . base64_encode('admin:pw'), $built->headers);
        self::assertSame(ChatDeliveryFactory::fixture('apprise-task-failed.json'), json_decode($built->body, true));
    }

    public function testEachEventCarriesItsTone(): void
    {
        $sender = new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), ''), new FixedPosters());
        $target = ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/apprise']);
        $cases = [
            'success' => ChatDeliveryFactory::envelope('task.finished', 'Done.'),
            'warning' => ChatDeliveryFactory::envelope('health.alert', 'A tool is missing.', ['issue' => ['severity' => 'warning']]),
            'failure' => ChatDeliveryFactory::envelope('health.alert', 'The database is read-only.', ['issue' => ['severity' => 'error']]),
            'info'    => ChatDeliveryFactory::envelope('test', 'A test from Tabularr.'),
        ];
        foreach ($cases as $type => $envelope) {
            $request = $sender->request($target, ChatDeliveryFactory::delivery($envelope), 1);

            self::assertTrue($request->isSuccess(), $request->getMessage());
            $decoded = json_decode($request->getValue()->body, true);
            self::assertIsArray($decoded);
            self::assertSame($type, $decoded['type'], $type);
            self::assertIsString($decoded['body']);
            self::assertIsString($envelope['message']);
            self::assertSame(0, strpos($decoded['body'], $envelope['message']), 'The body opens with the sentence.');
            self::assertStringNotContainsString('http', $decoded['body'], 'No Tabularr Address means no link in the body.');
        }
    }

    /**
     * Apprise's Discord service sends the text as content that pings, as the lab showed for a
     * title named "@everyone test", so each `@` and `<` in user text carries a zero-width
     * space. The app link keeps its own characters.
     */
    public function testAMentionInUserTextPingsNobody(): void
    {
        $request = (new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/apprise']),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::envelope('title.added', 'Added @everyone test (2026) to Movies.', [
                'title'   => ['id' => 1, 'kind' => 'movie', 'name' => '@everyone test', 'year' => 2026, 'genres' => ['<@&123> role', '@here']],
                'library' => ['id' => 1, 'name' => 'Movies'],
            ])),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertSame("Title Added: @\u{200B}everyone test (2026)", $decoded['title']);
        self::assertSame(
            "Added @\u{200B}everyone test (2026) to Movies.\n\nKind: Movie\nGenres: <\u{200B}@\u{200B}&123> role, @\u{200B}here\nLibrary: Movies\n\nhttps://media.example.test/tabularr/media/title/1/everyone-test",
            $decoded['body'],
        );
    }

    /** A template's own words reach Apprise as plain text, with the same zero-width spaces. */
    public function testACustomTemplateIsSentAsPlainText(): void
    {
        $request = (new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), ''), new FixedPosters()))->request(
            ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/apprise'], [ChatMessageChoices::SETTING => [
                'task.failed' => [ChatMessageChoices::TEMPLATE => "**{subject}** @here\n1. {error}", ChatMessageChoices::HIDDEN_FACTS => ['duration', 'target', 'files', 'error']],
            ]]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertSame("**Convert *VTT* Subtitles_v2** @\u{200B}here\n1. The disk holding the library is full.\n\nStarted By: Sonarr", $decoded['body']);
    }

    /** A long template cannot flood every service Apprise names: the sentence gives way and the facts stay. */
    public function testTheBodyStaysWithinItsBound(): void
    {
        $request = (new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/apprise'], [ChatMessageChoices::SETTING => [
                'task.failed' => [ChatMessageChoices::TEMPLATE => str_repeat('{message}', 55)],
            ]]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed(str_repeat('s', 1050))),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertIsString($decoded['body']);
        self::assertSame(AppriseTargetSender::BODY_MAX_LENGTH, mb_strlen($decoded['body']));
        self::assertStringContainsString("s…\n\nStarted By: Sonarr\n", $decoded['body']);
        self::assertStringEndsWith("Error: The disk holding the library is full.\n\nhttps://media.example.test/tabularr/tasks?job=43880", $decoded['body']);
    }

    public function testATagIsSentOnlyWhenTheTargetSetsOne(): void
    {
        $sender = new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        $delivery = ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed());
        $untagged = ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/apprise']);
        $tagged = new NotificationTarget(7, 'Alerts', AppriseTargetModule::KIND, true, [AppriseTargetSender::SETTING_TAG => ' devops, admin '], $untagged->secrets, [], null, null, '', '');

        $plain = json_decode($sender->request($untagged, $delivery, 1)->getValue()->body, true);
        $withTag = json_decode($sender->request($tagged, $delivery, 1)->getValue()->body, true);

        self::assertIsArray($plain);
        self::assertArrayNotHasKey('tag', $plain);
        self::assertIsArray($withTag);
        self::assertSame('devops, admin', $withTag['tag']);
    }

    public function testATagWithALineBreakOrPastTheLimitIsRefused(): void
    {
        $sender = new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        foreach (["devops\nadmin", "devops\xe9", "devops\n\xe9", str_repeat('a', AppriseTargetSender::TAG_MAX_LENGTH + 1)] as $tag) {
            $target = new NotificationTarget(7, 'Alerts', AppriseTargetModule::KIND, true, [AppriseTargetSender::SETTING_TAG => $tag], ['url' => 'http://apprise:8000/notify/apprise'], [], null, null, '', '');
            self::assertNotNull($sender->refusal($target), $tag);
        }
    }

    public function testAnAddressThatIsNoNotifyEndpointIsRefused(): void
    {
        $sender = new AppriseTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        foreach (['', 'http://apprise:8000/', 'http://apprise:8000/notify', 'http://apprise:8000/notify/', 'http://apprise:8000/notify/a b', 'http://apprise:8000/notify/key?tag=x'] as $url) {
            self::assertNotNull($sender->refusal(ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => $url])), $url);
        }
        self::assertNull($sender->refusal(ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/api/notify/my_key-1/'])));
    }
}
