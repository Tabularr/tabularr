<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Exclusions;

use App\Library\Exclusions\AppFolder;
use App\Library\Exclusions\AppFolderPlace;
use App\Library\Exclusions\AppFolderRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A temp, trash, or transcode folder a person chose inside a library is left out by its path. */
final class AppFolderRuleTest extends TestCase
{
    private const array ROOTS = ['/media/Movies', '/media/TV', '/media/TV/Bin/Kids', '/work'];

    /** @return iterable<string, array{AppFolder, AppFolderPlace, string, bool}> */
    public static function paths(): iterable
    {
        $in = static fn(string ...$folders): AppFolderPlace => new AppFolderPlace(array_values($folders));
        $same = new AppFolderPlace(same: ['/media/Movies']);
        yield 'a trashed copy' => [AppFolder::Trash, $in('/media/Movies/Bin'), '/media/Movies/Bin/extract-audio/Heat (1995)/Heat.mkv.trashed', true];
        yield 'any file in the trash' => [AppFolder::Trash, $in('/media/Movies/Bin'), '/media/Movies/Bin/Heat.mkv', true];
        yield 'the trash itself' => [AppFolder::Trash, $in('/media/Movies/Bin'), '/media/Movies/Bin', true];
        yield 'the trash as a second library spells it' => [AppFolder::Trash, $in('/media/Movies/Bin', '/media/TV/Bin2'), '/media/TV/Bin2/Heat.mkv', true];
        yield 'an output in the temp folder' => [AppFolder::Temp, $in('/media/Movies/Work'), '/media/Movies/Work/.tmp/Heat.a1b2c3d4.mkv', true];
        yield 'a scratch file in the temp folder' => [AppFolder::Temp, $in('/media/Movies/Work'), '/media/Movies/Work/scratch-4711/vid-trunc-1.jpg', true];
        yield 'a stream in the transcode folder' => [AppFolder::Transcode, $in('/media/Movies/Streams'), '/media/Movies/Streams/transcode/hls/12_0_a_snone_bfull/seg_00000.ts', true];
        yield 'a name that only starts alike' => [AppFolder::Trash, $in('/media/Movies/Bin'), '/media/Movies/Bin 2/Heat.mkv', false];
        yield 'a title beside them' => [AppFolder::Trash, $in('/media/Movies/Bin'), '/media/Movies/Heat (1995)/Heat.mkv', false];
        yield 'inside a work folder' => [AppFolder::Temp, $in('/work/scratch'), '/work/scratch/Heat.a1b2c3d4.mkv', true];
        yield 'a library below the trash' => [AppFolder::Trash, $in('/media/TV/Bin'), '/media/TV/Bin/Kids/Show/ep.mkv', false];
        yield 'the trash around that library' => [AppFolder::Trash, $in('/media/TV/Bin'), '/media/TV/Bin/ep.mkv', true];
        yield 'the trash is a library folder itself' => [AppFolder::Trash, $same, '/media/Movies/Heat (1995)/Heat.mkv', false];
        yield 'the trash holds a library' => [AppFolder::Trash, new AppFolderPlace(holds: ['/media/Movies']), '/media/Movies/Heat (1995)/Heat.mkv', false];
        yield 'the temp folder is a library folder itself, a scratch folder' => [AppFolder::Temp, $same, '/media/Movies/scratch-4711/.Heat_track3_[en].srt', true];
        yield 'and that folder' => [AppFolder::Temp, $same, '/media/Movies/scratch-4711', true];
        yield 'and a scan folder' => [AppFolder::Temp, $same, '/media/Movies/scan-enrich-lanes-4711.6a1b2c3d4e5f6.12345678/lane.json', true];
        yield 'and a title folder of digits' => [AppFolder::Temp, $same, '/media/Movies/1917/1917.mkv', false];
        yield 'and a title with a date' => [AppFolder::Temp, $same, '/media/Movies/Home.20230115.mkv', false];
        yield 'and a title with a checksum' => [AppFolder::Temp, $same, '/media/Movies/Show.01.a1b2c3d4.mkv', false];
        yield 'and a folder of that name in a title' => [AppFolder::Temp, $same, '/media/Movies/Heat/scratch-4711/Heat.mkv', false];
        yield 'the transcode folder is a library folder itself, a stream' => [AppFolder::Transcode, $same, '/media/Movies/transcode/hls/12_0_a_snone_bfull/seg_00000.ts', true];
        yield 'and a title named transcode' => [AppFolder::Transcode, $same, '/media/Movies/transcode/transcode.mkv', false];
    }

    #[DataProvider('paths')]
    public function testItLeavesOutTheChosenFoldersAndNothingElse(AppFolder $folder, AppFolderPlace $place, string $path, bool $covered): void
    {
        $rule = AppFolderRule::of([$folder->value => $place], self::ROOTS);

        self::assertSame($covered, $rule !== null && $rule->covers($path));
    }

    /** The usual install costs no path comparison. */
    public function testThereIsNoRuleWhileNoFolderLiesAtOrInALibrary(): void
    {
        self::assertNull(AppFolderRule::of([], self::ROOTS));
        self::assertNull(AppFolderRule::of([AppFolder::Temp->value => new AppFolderPlace(holds: ['/media/Movies'])], self::ROOTS));
        self::assertNull(AppFolderRule::of([AppFolder::Trash->value => new AppFolderPlace(same: ['/media/Movies'])], self::ROOTS));
    }
}
