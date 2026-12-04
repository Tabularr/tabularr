<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\Config\Config;
use App\Core\AppAddress;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationTarget;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The targets, envelopes and Tabularr Address the chat and push sender tests share.
 *
 * {@see self::taskFailed()} is the envelope the request fixtures under
 * `tests/Fixtures/Notifications` were written for: job 43880, a sentence holding Markdown
 * characters, and the Tabularr Address {@see self::ADDRESS}.
 */
final class ChatDeliveryFactory
{
    public const string ADDRESS = 'https://media.example.test/tabularr/';

    /** A Tabularr Address that reads `$value` from config.json, through a stub the test made. */
    public static function address(Stub&Config $stub, string $value = self::ADDRESS): AppAddress
    {
        $stub->method('fileSettingString')->willReturnCallback(static fn(string $key): string => $key === AppAddress::KEY ? $value : '');

        return new AppAddress($stub);
    }

    /**
     * @param array<string, mixed> $secrets
     * @param array<string, mixed> $settings
     */
    public static function target(string $kind, array $secrets, array $settings = []): NotificationTarget
    {
        return new NotificationTarget(7, 'Alerts', $kind, true, $settings, $secrets, [], null, null, '2026-11-03 00:00:00', '2026-11-03 00:00:00');
    }


    /** @param array<string, mixed> $envelope */
    public static function delivery(array $envelope): NotificationDelivery
    {
        $type = is_string($envelope['type'] ?? null) ? $envelope['type'] : 'test';

        return new NotificationDelivery(42, 'event', $type, 7, (string) json_encode($envelope), NotificationDeliveryState::Claimed, 0, null, null, null, null, '2026-11-03 00:00:00', null);
    }

    /**
     * A job Sonarr started that changed one of two files, failed the other, and renamed the
     * file it changed, so `targetPathsAfterRun` names the new file.
     *
     * @return array<string, mixed>
     */
    public static function taskFailed(string $message = "'Convert *VTT* Subtitles_v2' failed."): array
    {
        return self::envelope('task.failed', $message, [
            'job' => [
                'id'            => 43880,
                'taskKey'       => '02abd637',
                'taskName'      => 'Convert *VTT* Subtitles_v2',
                'status'        => 'failed',
                'targetPaths'   => ['/media/series/Pioneer One/Season 01/Pioneer One - S01E01.mkv', '/media/series/Pioneer One/Season 01/Pioneer One - S01E02.mkv'],
                'origin'        => 'sonarr',
                'triggerSource' => 'sonarr',
                'dryRun'        => false,
                'counts'        => ['total' => 2, 'evaluated' => 2, 'changed' => 1, 'wouldChange' => 0, 'matched' => 0, 'skipped' => 0, 'deferred' => 0, 'failed' => 1],
                'errorMessage'  => 'The disk holding the library is full.',
                'startedAt'     => '2026-11-03T14:20:01Z',
                'finishedAt'    => '2026-11-03T14:22:05Z',
            ],
            'targetPathsAfterRun' => ['/media/series/Pioneer One/Season 01/Pioneer One - S01E01 [SRT].mkv', '/media/series/Pioneer One/Season 01/Pioneer One - S01E02.mkv'],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function envelope(string $type, string $message, array $data = []): array
    {
        return [
            'id'         => '01JC8Q2W7N4X5R6T8Y9Z0A1B2C',
            'type'       => $type,
            'apiVersion' => 'v1',
            'occurredAt' => '2026-11-03T14:22:05Z',
            'message'    => $message,
            'app'        => ['name' => 'Tabularr', 'version' => '0.1.0-beta'],
            'data'       => (object) $data,
        ];
    }

    /** @return array<string, mixed> the fixture's JSON */
    public static function fixture(string $name): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Notifications/' . $name), true, 512, JSON_THROW_ON_ERROR);
        TestCase::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
