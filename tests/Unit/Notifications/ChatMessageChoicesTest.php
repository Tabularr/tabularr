<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Notifications\ChatFact;
use App\Notifications\ChatMessageChoices;
use App\Notifications\ChatNotification;
use App\Notifications\ChatNotificationFacts;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationEventType;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * A target's message choices: the default template sends the event's own sentence, a
 * template writes the values it names, a name the event does not carry is refused, a hidden
 * fact is left out, and a template's words stay plain text.
 */
final class ChatMessageChoicesTest extends TestCase
{
    public function testTheDefaultTemplateReproducesTheSentence(): void
    {
        $address = ChatDeliveryFactory::address(self::createStub(Config::class));
        $written = [];
        foreach (NotificationEventType::subscribable() as $type) {
            $written[$type->value] = [ChatMessageChoices::TEMPLATE => ChatMessageChoices::DEFAULT_TEMPLATE];
        }
        $target = ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => $written]);

        foreach ($this->envelopes() as $kind => $envelope) {
            $body = (string) json_encode($envelope);
            $default = ChatNotification::fromEnvelope($body, $address);
            $chosen = ChatNotification::fromEnvelope($body, $address, null, ChatMessageChoices::of($target));

            self::assertNotNull($default, $kind);
            self::assertSame($envelope['message'], $default->message, $kind);
            self::assertEquals($default, $chosen, $kind);
        }
        $stored = ChatMessageChoices::normalize($written);
        self::assertTrue($stored->isSuccess(), $stored->getMessage());
        self::assertSame([], $stored->getValue(), 'An entry that holds only the defaults is not stored.');
    }

    public function testATemplateWritesTheValuesItNames(): void
    {
        $target = ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'task.failed' => [ChatMessageChoices::TEMPLATE => "{subject} from {started_by}: {files}\n  {error}  "],
        ]]);

        $chat = ChatNotification::fromEnvelope((string) json_encode(ChatDeliveryFactory::taskFailed()), ChatDeliveryFactory::address(self::createStub(Config::class)), null, ChatMessageChoices::of($target));

        self::assertNotNull($chat);
        self::assertSame("Convert *VTT* Subtitles_v2 from Sonarr: 1 changed of 2, 1 failed\nThe disk holding the library is full.", $chat->message);
        self::assertSame('Task Failed: Convert *VTT* Subtitles_v2', $chat->title, 'The title stays the option name and the subject.');
    }

    public function testATemplateThatWritesOnlyBlanksSendsTheSentence(): void
    {
        $choices = ChatMessageChoices::of(ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'task.failed' => [ChatMessageChoices::TEMPLATE => '{target} '],
        ]]));

        self::assertSame('It failed.', $choices->sentence(NotificationEventType::TaskFailed, ['message' => 'It failed.', 'target' => '']));
    }

    public function testANameTheEventDoesNotCarryIsRefused(): void
    {
        $cases = [
            "Task Finished's message names {title}, which this event does not carry." => ['task.finished' => [ChatMessageChoices::TEMPLATE => 'Done: {title}']],
            'Health Alert shows no fact named "duration".'                             => ['health.alert' => [ChatMessageChoices::HIDDEN_FACTS => ['duration']]],
            'A message cannot be chosen for "test".'                                    => ['test' => [ChatMessageChoices::TEMPLATE => '{message}']],
            "Title Added's message is at most 500 characters."                         => ['title.added' => [ChatMessageChoices::TEMPLATE => str_repeat('x', 501)]],
        ];
        foreach ($cases as $message => $raw) {
            $read = ChatMessageChoices::normalize($raw);

            self::assertTrue($read->isInvalidArgumentFailure(), $message);
            self::assertSame($message, $read->getMessage());
        }
        self::assertTrue(ChatMessageChoices::normalize(['task.finished' => [ChatMessageChoices::TEMPLATE => '{ not a name } {Message}']])->isSuccess(), 'Braces around anything but a name are plain text.');
    }

    public function testAStoredEntryThatNoLongerReadsSendsTheDefaults(): void
    {
        $choices = ChatMessageChoices::of(ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'task.failed'   => [ChatMessageChoices::TEMPLATE => '{gone}'],
            'task.finished' => [ChatMessageChoices::HIDDEN_FACTS => ['duration']],
        ]]));

        self::assertSame(ChatMessageChoices::DEFAULT_TEMPLATE, $choices->template(NotificationEventType::TaskFailed));
        self::assertSame(['duration'], $choices->hiddenFacts(NotificationEventType::TaskFinished));
    }

    public function testAHiddenFactIsLeftOut(): void
    {
        $target = ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'task.failed' => [ChatMessageChoices::HIDDEN_FACTS => ['duration', 'target', 'error']],
        ]]);

        $chat = ChatNotification::fromEnvelope((string) json_encode(ChatDeliveryFactory::taskFailed()), ChatDeliveryFactory::address(self::createStub(Config::class)), null, ChatMessageChoices::of($target));

        self::assertNotNull($chat);
        self::assertEquals([new ChatFact('Started By', 'Sonarr'), new ChatFact('Files', '1 changed of 2, 1 failed')], $chat->facts);
    }

    public function testATemplatesWordsStayPlainText(): void
    {
        $target = ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => 'https://discord.com/api/webhooks/1/abc'], [ChatMessageChoices::SETTING => [
            'task.failed' => [ChatMessageChoices::TEMPLATE => '**Alert** @everyone [link](https://evil.test) {subject}'],
        ]]);

        $request = (new DiscordTargetSender(ChatDeliveryFactory::address(self::createStub(Config::class)), new FixedPosters()))->request($target, ChatDeliveryFactory::delivery(ChatDeliveryFactory::taskFailed()), 1);

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $body = json_decode($request->getValue()->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(['parse' => []], $body['allowed_mentions']);
        $embeds = $body['embeds'];
        self::assertIsArray($embeds);
        self::assertIsArray($embeds[0]);
        self::assertSame('\*\*Alert\*\* @everyone \[link\]\(https://evil.test\) Convert \*VTT\* Subtitles\_v2', $embeds[0]['description']);
    }

    /** A value that holds a name is written once, so a task named "{message}" stays literal. */
    public function testAValueHoldingANameIsNotFilledAgain(): void
    {
        $choices = ChatMessageChoices::of(ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'task.failed' => [ChatMessageChoices::TEMPLATE => '{subject}: {message}'],
        ]]));

        self::assertSame(
            '{message} {error}: It failed.',
            $choices->sentence(NotificationEventType::TaskFailed, ['message' => 'It failed.', 'subject' => '{message} {error}', 'error' => 'The disk is full.']),
        );
    }

    /**
     * File Changed's template counts and names its files: one and its name for a single
     * change, and the run's count and first names for the summary a run sends.
     */
    public function testAFileChangeTemplateNamesTheRunsFiles(): void
    {
        $address = ChatDeliveryFactory::address(self::createStub(Config::class));
        $choices = ChatMessageChoices::of(ChatDeliveryFactory::target(DiscordTargetModule::KIND, [], [ChatMessageChoices::SETTING => [
            'file.changed' => [ChatMessageChoices::TEMPLATE => '{task}: {file_count} ({file_names})'],
        ]]));
        $single = ChatDeliveryFactory::envelope('file.changed', "'Replace Special Characters in Filenames' renamed a.mkv to b.mkv.", ['change' => 'renamed', 'taskName' => 'Replace Special Characters in Filenames', 'fileName' => 'b.mkv']);
        $summary = ChatDeliveryFactory::envelope('file.changed', "'Replace Special Characters in Filenames' changed 5 files: a.mkv, b.mkv, c.mkv, and 2 more.", [
            'taskName' => 'Replace Special Characters in Filenames',
            'summary'  => ['files' => 1200, 'fileNames' => ['a.mkv', 'b.mkv', 'c.mkv'], 'changes' => ['renamed' => 1200]],
        ]);

        self::assertContains('file_count', ChatMessageChoices::names(NotificationEventType::FileChanged));
        self::assertContains('file_names', ChatMessageChoices::names(NotificationEventType::FileChanged));
        self::assertNotContains('file_count', ChatMessageChoices::names(NotificationEventType::TaskFailed));
        self::assertSame('Replace Special Characters in Filenames: 1 (b.mkv)', ChatNotification::fromEnvelope((string) json_encode($single), $address, null, $choices)?->message);
        self::assertSame('Replace Special Characters in Filenames: 1,200 (a.mkv, b.mkv, c.mkv, and 1,197 more)', ChatNotification::fromEnvelope((string) json_encode($summary), $address, null, $choices)?->message);
    }

    public function testEveryEventNamesItsFactsAndEveryFactHasALabel(): void
    {
        $kinds = array_map(static fn(NotificationEventType $type): string => $type->value, NotificationEventType::subscribable());

        self::assertEqualsCanonicalizing($kinds, array_keys(ChatNotificationFacts::FACTS));
        foreach (ChatNotificationFacts::FACTS as $kind => $labels) {
            foreach ($labels as $name => $label) {
                self::assertMatchesRegularExpression('/^[a-z_]+$/', $name, $kind);
                self::assertNotSame('', $label, $kind);
            }
        }
    }

    /** @return array<string, array<string, mixed>> one envelope per subscribable type */
    private function envelopes(): array
    {
        return [
            'task.failed'      => ChatDeliveryFactory::taskFailed(),
            'task.finished'    => ChatDeliveryFactory::envelope('task.finished', "'Remux' changed 1 file.", ['job' => ['id' => 1, 'taskName' => 'Remux', 'origin' => 'manual', 'triggerSource' => 'manual']]),
            'file.changed'     => ChatDeliveryFactory::envelope('file.changed', "'Remux' rewrote a.mkv.", ['jobId' => 1, 'change' => 'content_replaced', 'taskName' => 'Remux']),
            'title.added'      => ChatDeliveryFactory::envelope('title.added', 'Added Lake George (2025) to Movies.', ['title' => ['name' => 'Lake George', 'year' => 2025]]),
            'scan.finished'    => ChatDeliveryFactory::envelope('scan.finished', 'Scanned 47 files.', ['job' => ['id' => 2, 'taskName' => 'Library Scan'], 'counts' => ['filesScanned' => 47]]),
            'health.alert'     => ChatDeliveryFactory::envelope('health.alert', 'Settings → Status lists an issue: A tool is missing.', ['issue' => ['severity' => 'warning', 'title' => 'A tool is missing']]),
            'update.available' => ChatDeliveryFactory::envelope('update.available', 'Tabularr 0.2.0 is available. This install runs 0.1.0.', ['latestVersion' => '0.2.0', 'currentVersion' => '0.1.0']),
        ];
    }
}
