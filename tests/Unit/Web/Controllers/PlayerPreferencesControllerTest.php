<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\PlayerPreferencesController;
use App\Web\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** Pins the player's accepted values, rejected inputs, and persistence failures. */
final class PlayerPreferencesControllerTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'missing mode' => [[], 'mode'];
        foreach (['', 'sometimes', 'always\0', str_repeat('a', 1_048_576), ['always'], 1, null] as $index => $value) {
            yield 'invalid mode ' . $index => [['mode' => $value], 'mode'];
        }
        foreach (['2160p', str_repeat('p', 1_048_576), '720p\0', 720] as $index => $value) {
            yield 'invalid resolution ' . $index => [['mode' => 'always', 'resolution' => $value], 'resolution'];
        }
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidInputs')]
    public function testInvalidInputDoesNotWritePreferences(array $input, string $field): void
    {
        $writes = [];
        $logger = new SpyLogger();
        $response = $this->controller($writes, $logger)->saveVideoTranscode(new Request('POST', '/ui/player/video-transcode', body: $input));
        self::assertSame([400, [
            'ok' => false, 'error' => ['code' => 'validation_error', 'message' => 'Unknown ' . $field, 'meta' => ['field' => $field]],
        ], [], ['Refused a video transcode preference: unknown ' . $field]], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $writes, $logger->messagesAt(LogLevel::Notice),
        ]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptedInputs(): iterable
    {
        foreach (['ask', 'always', 'never'] as $mode) {
            foreach (['', 'source', '1080p', '720p', '480p'] as $resolution) {
                yield $mode . ' ' . $resolution => [$mode, $resolution];
            }
        }
    }

    /** Normalized inputs write the fixed preference keys in order. */
    #[DataProvider('acceptedInputs')]
    public function testAcceptedValuesNormalizeAndWriteOnlyFixedKeys(string $mode, string $resolution): void
    {
        $writes = [];
        $input = ['mode' => ' ' . strtoupper($mode) . ' ', 'key' => 'security.enabled', 'value' => 'false'];
        if ($resolution !== '') {
            $input['resolution'] = ' ' . strtoupper($resolution) . ' ';
        }
        $response = $this->controller($writes, new SpyLogger())->saveVideoTranscode(new Request('POST', '/ui/player/video-transcode', body: $input));
        $expectedWrites = [['ui.player_video_transcode', $mode]];
        if ($resolution !== '') {
            $expectedWrites[] = ['ui.player_transcode_resolution', $resolution];
        }
        self::assertSame([200, ['ok' => true, 'data' => ['mode' => $mode, 'resolution' => $resolution], 'error' => null], $expectedWrites], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $writes,
        ]);
    }

    /** @return iterable<string, array{int}> */
    public static function failedWrites(): iterable
    {
        yield 'mode write' => [1];
        yield 'resolution write' => [2];
    }

    /** A failed write stops persistence, answers with the shared sentence, and logs the reason. */
    #[DataProvider('failedWrites')]
    public function testPersistenceFailureStopsTheWritesAndLogsTheReason(int $failAt): void
    {
        $writes = [];
        $logger = new SpyLogger();
        $response = $this->controller($writes, $logger, $failAt)->saveVideoTranscode(new Request('POST', '/ui/player/video-transcode', body: ['mode' => 'always', 'resolution' => '720p']));
        self::assertSame([500, [
            'ok' => false, 'error' => ['code' => 'settings_save_failed', 'message' => ReaderMessage::DATABASE_ERROR, 'meta' => []],
        ], array_slice([['ui.player_video_transcode', 'always'], ['ui.player_transcode_resolution', '720p']], 0, $failAt), ['Preference write failed.']], [
            $response->getStatusCode(), json_decode($response->getBody(), true), $writes, $logger->messagesAt(LogLevel::Error),
        ]);
    }

    /** @param list<array{string, string}> $writes */
    private function controller(array &$writes, SpyLogger $logger, int $failAt = 0): PlayerPreferencesController
    {
        $repository = self::createStub(AppSettingsRepository::class);
        $repository->method('upsertRaw')->willReturnCallback(static function (string $key, string $value) use (&$writes, $failAt): Result {
            $writes[] = [$key, $value];
            return count($writes) === $failAt ? Result::databaseFailure('Preference write failed.') : Result::success('Saved.');
        });
        return new PlayerPreferencesController($repository, new ResultHandler($logger), $logger);
    }
}
