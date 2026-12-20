<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Subtitles;

use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleFile;
use App\Web\Services\Subtitles\ReceivedSubtitlePreviewFactory;
use PHPUnit\Framework\TestCase;

final class ReceivedSubtitlePreviewFactoryTest extends TestCase
{
    public function testAStagedAssFileKeepsItsNameAndVideoForThePreview(): void
    {
        $video = new VideoSubtitles(8, '/tv/Show/Show - S01E04.mkv', 'Show', [[1, 4]], 'The Tide', 3000.0, new SourceFingerprint(1, 1), []);
        $file = new ReceivedSubtitleFile(str_repeat('a', 32), str_repeat('b', 32), 'Incoming.en.ass', 120, null, time());

        $located = (new ReceivedSubtitlePreviewFactory())->create($video, $file, '/data/.tmp/uploaded.upload');

        self::assertSame($video, $located->video);
        self::assertSame(SubtitleFormat::Ass, $located->source->format);
        self::assertSame('Incoming.en.ass', $located->source->fileName);
        self::assertSame('/data/.tmp/uploaded.upload', $located->source->path);
    }
}
