<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\TaskCatalog;

/**
 * Holds three tasks' descriptions and help pages to the problem each one fixes, so a person
 * who reads them knows whether a file has it: the AAC layout that some encoders write in place
 * of 5.1, the audio start delay that some players never get past, and a subtitle much longer
 * than its video, which may be the wrong subtitle.
 */
final class TaskHelpExplainsTheProblemTest extends TestCase
{
    private const string SITE = __DIR__ . '/../../../site';

    private const string FIX_AAC = '44b898bb';

    private const string REPAIR_DURATION = '8721b91f';

    public function testFixAacSaysWhichEncodersWriteTheLayoutAndWhatItDoesToPlayback(): void
    {
        $description = self::task(self::FIX_AAC)['description'];
        self::assertIsString($description);
        self::assertStringStartsWith('6-channel AAC tracks are re-encoded as standard 5.1 when', $description, 'The description leads with what the task does.');
        self::assertStringContainsString('HandBrake or Tdarr', $description);
        self::assertStringContainsString('hexagonal layout', $description);
        self::assertStringContainsString('wrong speakers', $description);

        $page = self::section('audio-tasks/fix-aac-5-1-channel-layout.md', 'What it does');
        foreach (['HandBrake 1.2.0', 'Tdarr plugins', '`Front: L C R, Side: C, Back: L R`', 'Chromecast with Google TV', 'the bass channel is lost'] as $fact) {
            self::assertStringContainsString($fact, $page);
        }
    }

    public function testFixAudioSyncDelayNamesTheDelayAsEachToolShowsItAndThePlayersThatHang(): void
    {
        $page = self::section('audio-tasks/fix-audio-sync-delay.md', 'What it does');
        foreach (['`minimum_timestamp`', '`Delay relative to video`', '`start_time`', 'Plex web player', 'Plex dashboard shows the file as playing', 'when Plex transcodes it'] as $fact) {
            self::assertStringContainsString($fact, $page);
        }
        self::assertStringContainsString('keeps loading a file that the Plex dashboard shows as playing', self::section('audio-tasks/fix-audio-sync-delay.md', 'When to use it'));
    }

    public function testAutoTrimLimitSaysAMuchLongerSubtitleMayBeTheWrongOne(): void
    {
        $options = self::task(self::REPAIR_DURATION)['options'];
        self::assertIsArray($options);
        $descriptions = array_column($options, 'description', 'label');
        self::assertArrayHasKey('Auto-Trim Limit', $descriptions);
        self::assertIsString($descriptions['Auto-Trim Limit']);
        self::assertStringContainsString('a subtitle much longer than the video is the wrong subtitle', $descriptions['Auto-Trim Limit']);

        $page = self::section('fix-tasks/repair-duration-mismatch.md', 'Options');
        self::assertStringContainsString('may be the wrong subtitle', $page);
    }

    /** @return array<string, mixed> */
    private static function task(string $key): array
    {
        $task = TaskCatalog::fromFile(self::SITE . '/' . TaskCatalog::FILE)->task($key);
        self::assertIsArray($task, "The catalog has no task {$key}.");

        return $task;
    }

    /** One `##` section of a manual page, as its Markdown. */
    private static function section(string $page, string $heading): string
    {
        $markdown = (string) file_get_contents(self::SITE . '/content/manual/' . $page);
        self::assertSame(1, preg_match('/^## ' . preg_quote($heading, '/') . '\n(.*?)(?=^## |\z)/ms', $markdown, $match), "{$page} has no section {$heading}.");

        return $match[1] ?? '';
    }
}
