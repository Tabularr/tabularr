<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\UploadSubtitlesPlan;
use PHPUnit\Framework\TestCase;

final class UploadSubtitlesPlanTest extends TestCase
{
    public function testPlanKeepsTheVideoAndReceivedFileIdentities(): void
    {
        $parsed = UploadSubtitlesPlan::fromArray(self::plan());
        self::assertTrue($parsed->isSuccess());
        $plan = $parsed->getValue();
        self::assertSame(['/library/Episode.en.srt'], $plan->targetPaths());
        self::assertSame(7, $plan->entries()[0]->videoId);
        self::assertSame('keep_both', $plan->entries()[0]->onConflict);
    }

    public function testPlanRefusesAPathOutsideTheVideosFolderAndAnUnsupportedConversion(): void
    {
        $outside = self::plan();
        $outside['entries'][0]['target_name'] = '../elsewhere.srt';
        self::assertTrue(UploadSubtitlesPlan::fromArray($outside)->isFailure());

        $unsupported = self::plan();
        $unsupported['entries'][0]['convert_to_srt'] = true;
        self::assertTrue(UploadSubtitlesPlan::fromArray($unsupported)->isFailure());
    }

    /** @return array{version: int, entries: list<array<string, int|string|bool>>} */
    private static function plan(): array
    {
        return [
            'version' => 1,
            'entries' => [[
                'received_id' => str_repeat('a', 32),
                'session_key' => str_repeat('b', 32),
                'source_name' => 'Episode.en.srt',
                'source_size' => 123,
                'source_sha256' => str_repeat('c', 64),
                'video_id' => 7,
                'video_path' => '/library/Episode.mkv',
                'target_name' => 'Episode.en.srt',
                'on_conflict' => 'keep_both',
            ]],
        ];
    }
    public function testLongNamesReachTheDestinationPolicyWhilePathsRemainValidated(): void
    {
        $raw = self::plan();
        $stem = str_repeat('é', 130);
        $raw['entries'][0]['source_name'] = $stem . '.srt';
        $raw['entries'][0]['video_path'] = '/library/' . $stem . '.mkv';
        $raw['entries'][0]['target_name'] = $stem . '.en.srt';
        $parsed = UploadSubtitlesPlan::fromArray($raw);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $plan = $parsed->getValue();
        self::assertInstanceOf(UploadSubtitlesPlan::class, $plan);
        self::assertSame('/library/' . $stem . '.en.srt', $plan->entries()[0]->targetPath());
        $raw['entries'][0]['source_name'] = '../' . $stem . '.srt';
        self::assertTrue(UploadSubtitlesPlan::fromArray($raw)->isFailure());
    }

}
