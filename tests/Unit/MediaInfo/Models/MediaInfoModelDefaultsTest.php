<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Models;

use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoMusic;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use PHPUnit\Framework\TestCase;

/** Verifies identity defaults for records awaiting a file assignment. */
final class MediaInfoModelDefaultsTest extends TestCase
{
    public function testUnassignedTracksHaveZeroIdentityAndSourceMetadata(): void
    {
        foreach ([new MediaInfoAudio(), new MediaInfoGeneral(), new MediaInfoMusic(), new MediaInfoText(), new MediaInfoVideo()] as $model) {
            self::assertSame(0, $model->mediaFileId);
        }
        $general = new MediaInfoGeneral();
        self::assertSame(0, $general->sourceMtime);
        self::assertSame(0, $general->sourceSize);
    }
}
