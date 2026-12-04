<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Discord;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * A Discord request is one embed: the title linking to the app, the escaped sentence, the
 * facts as fields, the tone's color and the app and moment, within Discord's embed limits and
 * with mentions off.
 */
final class DiscordTargetSenderTest extends TestCase
{
    private const string WEBHOOK = 'https://discord.com/api/webhooks/123456789012345678/AbC-dEf_123';

    public function testTheRequestMatchesTheRecordedFixture(): void
    {
        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $built = $request->getValue();
        self::assertSame(self::WEBHOOK, $built->url);
        self::assertContains('Content-Type: application/json', $built->headers);
        self::assertSame(ChatDeliveryFactory::fixture('discord-task-failed.json'), json_decode($built->body, true));
    }

    public function testNoAppAddressLeavesTheLinkOut(): void
    {
        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), ''), new FixedPosters()))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::envelope('update.available', 'Tabularr 0.2.0 is available.', [
                'currentVersion' => '0.1.0', 'latestVersion' => '0.2.0', 'channel' => 'beta', 'notesUrl' => null,
            ])),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $embed = $this->embed($request->getValue()->body);
        self::assertArrayNotHasKey('url', $embed);
        self::assertSame('Update Available: 0.2.0', $embed['title']);
        self::assertSame('Tabularr 0.2.0 is available.', $embed['description']);
        self::assertSame(
            [['name' => 'Running', 'value' => '0.1.0', 'inline' => true], ['name' => 'Channel', 'value' => 'Beta', 'inline' => true]],
            $embed['fields'],
            'Latest repeats the title and is left out.',
        );
    }

    /**
     * Discord refuses the whole message when an embed's url names a host of one name, as the
     * lab webhook answered 400 to `http://tabularr:7676/`, so that link moves to the Links field.
     */
    public function testAnAppAddressDiscordRefusesAsAUrlMovesToTheLinksField(): void
    {
        $cases = [
            'http://tabularr:7676'          => false,
            'http://my-nas:7676'            => false,
            'http://tabularr.:7676'         => false,
            'http://tabularr.local:7676'    => true,
            'http://192.168.1.20:7676'      => true,
            'http://[fd00::1]:7676'         => true,
            'http://localhost:7676'         => true,
            'https://tabularr.example.com'  => true,
        ];
        foreach ($cases as $address => $takenAsUrl) {
            $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class), $address), new FixedPosters()))->request(
                ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
                ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
                1,
            );

            self::assertTrue($request->isSuccess(), $request->getMessage());
            $embed = $this->embed($request->getValue()->body);
            self::assertIsArray($embed['fields']);
            $last = end($embed['fields']);
            self::assertIsArray($last);
            if ($takenAsUrl) {
                self::assertIsString($embed['url'] ?? null, $address);
                self::assertStringStartsWith($address . '/', $embed['url'], $address);
                self::assertNotSame('Links', $last['name'], $address);
                continue;
            }
            self::assertArrayNotHasKey('url', $embed, $address);
            self::assertSame('Links', $last['name'], $address);
            self::assertIsString($last['value']);
            self::assertStringStartsWith('[Open in Tabularr](' . $address . '/', $last['value'], $address);
        }
    }

    public function testALongSentenceIsCutToFitTheDescription(): void
    {
        $message = str_repeat('_', 3500) . str_repeat('😀', 1200);

        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed($message)),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $description = $this->embed($request->getValue()->body)['description'];
        self::assertIsString($description);
        self::assertLessThanOrEqual(DiscordTargetSender::DESCRIPTION_MAX_LENGTH, $this->units($description));
        self::assertGreaterThan(DiscordTargetSender::DESCRIPTION_MAX_LENGTH - 10, $this->units($description));
        self::assertStringEndsWith('…', $description);
        self::assertStringNotContainsString('\\…', $description, 'The cut left a lone backslash before the ellipsis.');
    }

    /** Each value is cut to its own limit, and then the description gives way to the embed's total. */
    public function testTheEmbedStaysWithinDiscordsLimits(): void
    {
        $envelope = ChatDeliveryFactory::taskFailed(str_repeat('a', 5000));
        $data = $envelope['data'];
        self::assertInstanceOf(\stdClass::class, $data);
        self::assertIsArray($data->job);
        $data->job = ['errorMessage' => str_repeat('b', 3000), 'taskName' => str_repeat('c', 400)] + $data->job;
        $data->targetPathsAfterRun = ['/media/' . str_repeat('d', 3000) . '.mkv'];

        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
            ChatDeliveryFactory::delivery($envelope),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $embed = $this->embed($request->getValue()->body);
        self::assertIsString($embed['title']);
        self::assertIsString($embed['description']);
        self::assertIsArray($embed['fields']);
        self::assertSame(DiscordTargetSender::TITLE_MAX_LENGTH, $this->units($embed['title']));
        $total = $this->units($embed['title']) + $this->units($embed['description']) + $this->units('Tabularr 0.1.0-beta');
        foreach ($embed['fields'] as $field) {
            self::assertIsArray($field);
            self::assertIsString($field['name']);
            self::assertIsString($field['value']);
            self::assertLessThanOrEqual(DiscordTargetSender::FIELD_VALUE_MAX_LENGTH, $this->units($field['value']));
            $total += $this->units($field['name']) + $this->units($field['value']);
        }
        self::assertLessThanOrEqual(DiscordTargetSender::EMBED_MAX_LENGTH, $total);
        self::assertGreaterThan(DiscordTargetSender::EMBED_MAX_LENGTH - 10, $total, 'The description gave way only as far as the total needed.');
    }

    /** A name holding Markdown or a mention reads as itself and pings nobody. */
    public function testUserTextIsInert(): void
    {
        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request(
            ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]),
            ChatDeliveryFactory::delivery(ChatDeliveryFactory::envelope('file.changed', "'Rename' renamed @everyone [x](https://evil.test).mkv.", [
                'jobId'    => 9,
                'change'   => 'renamed',
                'taskName' => '**Rename**',
                'files'    => [],
                'title'    => ['id' => 1, 'kind' => 'movie', 'name' => '_Heat_', 'year' => 1995],
                'entries'  => [],
                'library'  => ['id' => 1, 'name' => 'Movies <3'],
            ])),
            1,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $decoded = json_decode($request->getValue()->body, true);
        self::assertIsArray($decoded);
        self::assertSame(['parse' => []], $decoded['allowed_mentions']);
        $embed = $this->embed($request->getValue()->body);
        self::assertSame('File Changed by Task: \\_Heat\\_ (1995)', $embed['title']);
        self::assertSame("'Rename' renamed @everyone \\[x\\]\\(https://evil.test\\).mkv.", $embed['description']);
        self::assertSame([
            ['name' => 'Task', 'value' => '\\*\\*Rename\\*\\*', 'inline' => true],
            ['name' => 'Change', 'value' => 'Renamed', 'inline' => true],
            ['name' => 'Library', 'value' => 'Movies \\<3', 'inline' => true],
        ], $embed['fields']);
    }

    /** Each tone has its color, and the footer and timestamp name the app and the moment. */
    public function testTheColorFollowsTheTone(): void
    {
        $sender = new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        $target = ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK]);
        $cases = [
            0x2E9E6B => ChatDeliveryFactory::envelope('task.finished', 'Done.'),
            0xE0A030 => ChatDeliveryFactory::envelope('health.alert', 'A tool is missing.', ['issue' => ['severity' => 'warning']]),
            0xD64545 => ChatDeliveryFactory::taskFailed(),
            0x2E8FB8 => ChatDeliveryFactory::envelope('test', 'A test from Tabularr.'),
        ];
        foreach ($cases as $color => $envelope) {
            $embed = $this->embed($sender->request($target, ChatDeliveryFactory::delivery($envelope), 1)->getValue()->body);

            self::assertSame($color, $embed['color']);
            self::assertSame(['text' => 'Tabularr 0.1.0-beta'], $embed['footer']);
            self::assertSame('2026-11-03T14:22:05Z', $embed['timestamp']);
        }
    }

    public function testAnAddressThatIsNoDiscordWebhookIsRefusedWithoutNamingIt(): void
    {
        $sender = new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        foreach (['', 'https://discord.com/channels/1/2', 'ftp://discord.com/api/webhooks/1/abc', 'https://user:pass@discord.com/api/webhooks/1/abc'] as $url) {
            $refusal = $sender->refusal(ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => $url]));

            self::assertNotNull($refusal, $url);
            self::assertStringContainsString('Alerts', $refusal);
            self::assertStringNotContainsString('discord.com', $refusal);
        }
        self::assertNull($sender->refusal(ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => 'https://discord.com/api/v10/webhooks/1/abc?thread_id=9'])));
    }

    public function testPostAsNamesTheMessageAndABlankOneLeavesTheWebhooksOwn(): void
    {
        $sender = new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        foreach (['' => null, '  ' => null, ' Tabularr ' => 'Tabularr'] as $stored => $sent) {
            $request = $sender->request(
                ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK], [DiscordTargetSender::SETTING_POST_AS => $stored]),
                ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()),
                1,
            );

            self::assertTrue($request->isSuccess(), $request->getMessage());
            $body = json_decode($request->getValue()->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            self::assertSame($sent, $body['username'] ?? null, '"' . $stored . '"');
            self::assertSame($sent !== null, array_key_exists('username', $body));
        }
    }

    /** Discord answers 400 to a name it refuses, so the save refuses it first. */
    public function testANameDiscordRefusesIsRefused(): void
    {
        $sender = new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());
        $target = static fn(string $name) => ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => self::WEBHOOK], [DiscordTargetSender::SETTING_POST_AS => $name]);

        foreach (['My Discord Bot', 'CLYDE', "two\nlines", str_repeat('a', DiscordTargetSender::POST_AS_MAX_LENGTH + 1)] as $name) {
            self::assertNotNull($sender->refusal($target($name)), $name);
        }
        self::assertNull($sender->refusal($target(str_repeat('a', DiscordTargetSender::POST_AS_MAX_LENGTH))));
    }

    /** The claim holds for the request and the round's poster budget, so the posters are found inside it. */
    public function testItsTimeLimitIsTheWebhookTimeoutAndThePosterBudget(): void
    {
        $sender = new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters());

        self::assertSame(
            SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS + SettingsRegistry::NOTIFICATIONS_POSTER_BUDGET_SECONDS,
            $sender->timeLimitSeconds(ChatDeliveryFactory::target(DiscordTargetModule::KIND, [])),
        );
    }

    /** @return array<string, mixed> */
    private function embed(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayNotHasKey('content', $decoded);
        self::assertIsArray($decoded['embeds'] ?? null);
        self::assertCount(1, $decoded['embeds']);
        self::assertIsArray($decoded['embeds'][0]);

        /** @var array<string, mixed> $embed */
        $embed = $decoded['embeds'][0];
        return $embed;
    }

    private function units(string $text): int
    {
        return intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
