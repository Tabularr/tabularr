<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\ChatMessageChoices;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationEventType;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Ntfy\NtfyTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\ChatDeliveryFactory;
use Tests\Support\Notifications\FixedPosters;

/**
 * Every event type, with every name and sentence far past each service's limits, still builds
 * a Discord, ntfy and Apprise request each service accepts, with the default message and with
 * a template that names every value.
 */
final class ChatMessageLimitsTest extends TestCase
{
    public function testEveryEventStaysWithinEachServicesLimits(): void
    {
        foreach ($this->requests([]) as $type => [, , $notify]) {
            self::assertIsString($notify['body'], $type);
            self::assertStringStartsWith(str_repeat('s', 100), $notify['body'], $type);
        }
    }

    public function testATemplateNamingEveryValueStaysWithinEachServicesLimits(): void
    {
        $messages = [];
        foreach (NotificationEventType::subscribable() as $type) {
            $template = implode(' ', array_map(static fn(string $name): string => '{' . $name . '}', ChatMessageChoices::names($type)));
            $messages[$type->value] = [ChatMessageChoices::TEMPLATE => mb_substr(str_repeat($template . ' ', 20), 0, ChatMessageChoices::TEMPLATE_MAX_LENGTH)];
        }

        foreach ($this->requests([ChatMessageChoices::SETTING => $messages]) as $type => [$embed, , $notify]) {
            self::assertIsString($embed['description'] ?? null, $type);
            self::assertNotSame('', trim((string) $embed['description']), $type);
            self::assertIsString($notify['body'], $type);
        }
    }

    /**
     * The Discord embed, the ntfy publish and the Apprise body of every envelope, for targets
     * with `$settings`, each checked against its service's limits.
     *
     * @param array<string, mixed> $settings
     * @return array<string, array{0: array<mixed>, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    private function requests(array $settings): array
    {
        $address = ChatDeliveryFactory::address(self::createStub(Config::class));
        $discord = new DiscordTargetSender($address, new FixedPosters());
        $ntfy = new NtfyTargetSender($address, new FixedPosters());
        $apprise = new AppriseTargetSender($address, new FixedPosters());
        $requests = [];
        foreach ($this->envelopes() as $type => $envelope) {
            $delivery = ChatDeliveryFactory::delivery($envelope);

            $embeds = $this->decoded($discord->request(ChatDeliveryFactory::target(DiscordTargetModule::KIND, ['url' => 'https://discord.com/api/webhooks/1/abc'], $settings), $delivery, 1)->getValue()->body)['embeds'];
            self::assertIsArray($embeds, $type);
            $embed = $embeds[0];
            self::assertIsArray($embed, $type);
            $this->assertWithinDiscordLimits($embed, $type);

            $publish = $this->decoded($ntfy->request(ChatDeliveryFactory::target(NtfyTargetModule::KIND, ['url' => 'https://ntfy.sh/alerts'], $settings), $delivery, 1)->getValue()->body);
            self::assertIsString($publish['message'], $type);
            self::assertLessThanOrEqual(NtfyTargetSender::MESSAGE_MAX_BYTES, strlen($publish['message']), $type);
            self::assertLessThanOrEqual(NtfyTargetSender::ACTIONS_MAX, count(is_array($publish['actions'] ?? null) ? $publish['actions'] : []), $type);

            $notify = $this->decoded($apprise->request(ChatDeliveryFactory::target(AppriseTargetModule::KIND, ['url' => 'http://apprise:8000/notify/home'], $settings), $delivery, 1)->getValue()->body);
            self::assertIsString($notify['title'], $type);
            self::assertIsString($notify['body'], $type);
            self::assertLessThanOrEqual(AppriseTargetSender::TITLE_MAX_LENGTH, mb_strlen($notify['title']), $type);
            self::assertLessThanOrEqual(AppriseTargetSender::BODY_MAX_LENGTH, mb_strlen($notify['body']), $type);
            $requests[$type] = [$embed, $publish, $notify];
        }

        return $requests;
    }

    /** @param array<mixed> $embed */
    private function assertWithinDiscordLimits(array $embed, string $type): void
    {
        $units = static fn(mixed $text): int => is_string($text) ? intdiv(strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2) : 0;
        $footer = is_array($embed['footer'] ?? null) ? $embed['footer'] : [];
        $fields = is_array($embed['fields'] ?? null) ? $embed['fields'] : [];
        self::assertLessThanOrEqual(DiscordTargetSender::TITLE_MAX_LENGTH, $units($embed['title'] ?? null), $type);
        self::assertLessThanOrEqual(DiscordTargetSender::DESCRIPTION_MAX_LENGTH, $units($embed['description'] ?? null), $type);
        self::assertLessThanOrEqual(DiscordTargetSender::FOOTER_MAX_LENGTH, $units($footer['text'] ?? null), $type);
        self::assertLessThanOrEqual(DiscordTargetSender::FIELDS_MAX, count($fields), $type);
        $total = $units($embed['title'] ?? null) + $units($embed['description'] ?? null) + $units($footer['text'] ?? null);
        foreach ($fields as $field) {
            self::assertIsArray($field, $type);
            self::assertNotSame('', $field['value'] ?? '', $type);
            self::assertLessThanOrEqual(DiscordTargetSender::FIELD_VALUE_MAX_LENGTH, $units($field['value'] ?? null), $type);
            $total += $units($field['name'] ?? null) + $units($field['value'] ?? null);
        }
        self::assertLessThanOrEqual(DiscordTargetSender::EMBED_MAX_LENGTH, $total, $type);
    }

    /** @return array<string, array<string, mixed>> one envelope per type, every text 5,000 characters */
    private function envelopes(): array
    {
        $long = static fn(string $character): string => str_repeat($character, 5000);
        $sentence = $long('s');
        $job = [
            'id'            => 1,
            'taskName'      => $long('t'),
            'targetPaths'   => ['/media/' . $long('p')],
            'origin'        => 'sonarr',
            'triggerSource' => 'sonarr',
            'counts'        => ['total' => 2, 'changed' => 1, 'failed' => 1, 'skipped' => 0],
            'errorMessage'  => $long('e'),
            'startedAt'     => '2026-11-03T14:20:01Z',
            'finishedAt'    => '2026-11-03T14:22:05Z',
        ];
        $title = ['id' => 1, 'kind' => 'series', 'name' => $long('n'), 'year' => 2010, 'imdbId' => 'tt1', 'tmdbId' => 2, 'genres' => array_fill(0, 500, 'Drama'), 'certification' => $long('c'), 'durationSeconds' => 1980];
        $library = ['id' => 1, 'name' => $long('l')];

        return [
            NotificationEventType::TaskFinished->value    => ChatDeliveryFactory::envelope('task.finished', $sentence, ['job' => $job, 'targetPathsAfterRun' => $job['targetPaths']]),
            NotificationEventType::TaskFailed->value      => ChatDeliveryFactory::envelope('task.failed', $sentence, ['job' => $job, 'targetPathsAfterRun' => $job['targetPaths']]),
            NotificationEventType::FileChanged->value     => ChatDeliveryFactory::envelope('file.changed', $sentence, [
                'change'   => 'renamed',
                'jobId'    => 1,
                'taskName' => $long('t'),
                'files'    => [['sizeBytes' => 1024]],
                'title'    => $title,
                'entries'  => [['id' => 1, 'volumeNumber' => 1, 'number' => 2, 'name' => $long('x')]],
                'library'  => $library,
            ]),
            'file.changed summary'                        => ChatDeliveryFactory::envelope('file.changed', $sentence, [
                'jobId'    => 1,
                'taskKey'  => 'f00d',
                'taskName' => $long('t'),
                'summary'  => ['files' => 2000, 'fileNames' => [$long('a'), $long('b'), $long('c')], 'changes' => ['renamed' => 1997, 'moved' => 3]],
            ]),
            NotificationEventType::TitleAdded->value      => ChatDeliveryFactory::envelope('title.added', $sentence, ['title' => $title, 'library' => $library]),
            NotificationEventType::ScanFinished->value    => ChatDeliveryFactory::envelope('scan.finished', $sentence, [
                'job'       => $job,
                'libraries' => array_fill(0, 30, $library),
                'counts'    => ['filesScanned' => 47, 'filesAdded' => 1, 'filesChanged' => 2, 'filesRenamed' => 3, 'filesMoved' => 4, 'filesMissing' => 5, 'titlesAdded' => 6, 'titlesNotAnnounced' => 0],
            ]),
            NotificationEventType::HealthAlert->value     => ChatDeliveryFactory::envelope('health.alert', $sentence, ['issue' => ['severity' => 'error', 'title' => $long('h'), 'message' => $long('m')]]),
            NotificationEventType::UpdateAvailable->value => ChatDeliveryFactory::envelope('update.available', $sentence, ['currentVersion' => $long('1'), 'latestVersion' => $long('2'), 'channel' => $long('b'), 'notesUrl' => 'https://example.test/' . $long('u')]),
            NotificationEventType::Test->value            => ChatDeliveryFactory::envelope('test', $sentence, ['target' => ['id' => 1, 'name' => $long('a')]]),
        ];
    }

    /** @return array<string, mixed> */
    private function decoded(string $body): array
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
