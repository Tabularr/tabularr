<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\IntegrityTrackScope;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckVideoIntegrity;
use PHPUnit\Framework\TestCase;

/** The ffmpeg mapping each track choice turns into. */
final class IntegrityTrackScopeTest extends TestCase
{
    public function testAllDecodesEveryVideoAndAudioTrack(): void
    {
        self::assertSame(['-map', '0:V?', '-map', '0:a?'], IntegrityTrackScope::All->ffmpegArgs());
    }

    /**
     * A mapped subtitle track holds ffmpeg's progress time where its last line is, so a forced
     * track ending at 5:23 made a clean 27:20 episode fail the duration check.
     */
    public function testNoScopeMapsSubtitles(): void
    {
        foreach (IntegrityTrackScope::cases() as $scope) {
            foreach ($scope->ffmpegArgs() as $arg) {
                self::assertStringNotContainsString(':s', $arg, $scope->name);
            }
        }
    }

    public function testFirstVideoAndAudioMapsOneOfEach(): void
    {
        self::assertSame(['-map', '0:V:0?', '-map', '0:a:0?'], IntegrityTrackScope::FirstVideoAndAudio->ffmpegArgs());
    }

    public function testVideoOnlyMapsTheVideoTracks(): void
    {
        self::assertSame(['-map', '0:V?'], IntegrityTrackScope::VideoOnly->ffmpegArgs());
    }

    public function testTheIntegrityCheckOffersEveryScopeAndNothingElse(): void
    {
        $task = (new \ReflectionClass(CheckVideoIntegrity::class))->getAttributes(Task::class)[0]->newInstance();
        $offered = [];
        foreach ($task->optionsSchema as $field) {
            if (is_array($field) && ($field['key'] ?? null) === 'decoded_tracks' && is_array($field['options'] ?? null)) {
                $offered = array_column($field['options'], 'value');
            }
        }

        self::assertSame(array_map(static fn(IntegrityTrackScope $s): string => $s->value, IntegrityTrackScope::cases()), $offered);
    }
}
