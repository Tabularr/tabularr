<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleLine;
use PHPUnit\Framework\TestCase;

final class CleanCueIdentityTest extends TestCase
{
    public function testIdentitySurvivesRenumberingButNotTextOrTimeChanges(): void
    {
        $line = new SubtitleLine(new SubtitleCleanerLineData());
        $line->setIndex(12);
        $line->setStartTime(1.234);
        $line->setText('Source text');
        $identity = CleanCueIdentity::forLine($line);

        $line->setIndex(1);
        self::assertSame($identity, CleanCueIdentity::forLine($line));

        $line->setText('Edited text');
        self::assertNotSame($identity, CleanCueIdentity::forLine($line));

        $line->setText('Source text');
        $line->setStartTime(1.235);
        self::assertNotSame($identity, CleanCueIdentity::forLine($line));
    }
}
