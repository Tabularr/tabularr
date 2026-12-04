<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\MountTable;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFolderLister;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RecordingUnreachableRootGuard;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleFolderListerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testListsEntryNamesWithoutTheDotEntries(): void
    {
        $folder = $this->createTemporaryDirectory('lister');
        touch($folder . '/Show.mkv');
        touch($folder . '/Show.en.srt');
        mkdir($folder . '/Subs');

        $entries = (new SubtitleFolderLister(ProbeGuardFactory::probesEverything(), new SpyLogger()))->entries($folder);

        self::assertNotNull($entries);
        sort($entries);
        self::assertSame(['Show.en.srt', 'Show.mkv', 'Subs'], $entries);
    }

    public function testAMissingFolderIsNotListed(): void
    {
        $lister = new SubtitleFolderLister(ProbeGuardFactory::probesEverything(), new SpyLogger());

        self::assertNull($lister->entries($this->createTemporaryDirectory('lister') . '/gone'));
    }

    public function testAFolderOnAnUnreachableRootIsNotTouched(): void
    {
        $folder = $this->createTemporaryDirectory('lister');
        touch($folder . '/Show.en.srt');
        $lister = new SubtitleFolderLister(ProbeGuardFactory::skipping($folder), new SpyLogger());

        self::assertNull($lister->entries($folder));
    }

    public function testTheGuardTimesTheFolderCheckNotTheListing(): void
    {
        $folder = $this->createTemporaryDirectory('lister');
        $guard = new RecordingUnreachableRootGuard(new SpyLogger(), new SettableMonotonicClock(), new MountTable(sys_get_temp_dir() . '/tabularr-no-such-mounts-file'));

        (new SubtitleFolderLister($guard, new SpyLogger()))->entries($folder);

        self::assertSame([$folder], $guard->recordedPaths());
    }
}
