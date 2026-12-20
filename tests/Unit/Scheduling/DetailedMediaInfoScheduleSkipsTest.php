<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\SilentShares;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoMode;
use App\Scheduling\DetailedMediaInfoScheduleSkips;
use App\Scheduling\Models\Schedule;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Jobs\ActiveLibraryScans;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\FixedBackgroundRoom;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Read Detailed MediaInfo schedule runs only while the background read is on, a file still
 * holds a fast read, and no library scan runs or waits.
 */
final class DetailedMediaInfoScheduleSkipsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool, bool, string}> */
    public static function states(): iterable
    {
        yield 'files wait and nothing scans' => ['after', true, false, ''];
        yield 'detailed during the scan still reads what an earlier fast scan left' => ['scan', true, false, ''];
        yield 'the background read is off' => ['never', true, false, NameMark::fromStars('Skipped because *Detailed MediaInfo* is set to Fast Scan Only.')];
        yield 'no file waits' => ['after', false, false, NameMark::fromStars('Skipped because no file waits for its *Detailed MediaInfo*.')];
        yield 'a library scan is active' => ['after', true, true, 'Skipped while a library scan is active.'];
    }

    #[DataProvider('states')]
    public function testTheScheduleSkipsForEachReasonItHas(string $mode, bool $filesWait, bool $scanActive, string $sentence): void
    {
        $reason = $this->skips($mode, $filesWait, $scanActive)->reasonFor($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame($sentence, $reason->getValue());
    }

    /**
     * A share that a run gave up stays recorded as silent, and while every file that waits is on
     * such a share the schedule starts no run, so a NAS that is switched off costs no run of
     * 2 minutes and no Events row every 15 minutes. On guest 738 two runs one after the other
     * waited 122 and 130 s, read nothing, and added a warning each. A file elsewhere still starts
     * a run.
     */
    public function testTheScheduleSkipsWhileEveryWaitingFileIsOnAShareRecordedAsSilent(): void
    {
        $shares = new SilentShares($this->createTemporaryDirectory('silent-shares'));
        $shares->write('/media/share', 300.0, 0, ['stat', '/media/share']);
        $asked = [];
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('shouldProbe')->willReturnCallback(static function (string $root) use (&$asked): bool {
            $asked[] = $root;

            return false;
        });
        // The first run's question finds no file outside the share, and the second's finds one.
        $elsewhere = [false, true];
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('hasFastReadFiles')->willReturnCallback(static function (array $outside = []) use (&$elsewhere): Result {
            return Result::successWithBool($outside === [] || array_shift($elsewhere) === true);
        });

        $skipped = $this->skipsWith($repository, $shares, $guard)->reasonFor($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO));
        $runs = $this->skipsWith($repository, $shares, $guard)->reasonFor($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO));

        self::assertTrue($skipped->isSuccess(), $skipped->getMessage());
        self::assertTrue($runs->isSuccess(), $runs->getMessage());

        self::assertSame(NameMark::fromStars('Skipped because every file that waits for its *Detailed MediaInfo* is on /media/share, which does not answer.'), $skipped->getValue());
        self::assertSame('', $runs->getValue());
        self::assertSame(['/media/share', '/media/share'], $asked, 'The guard asks about the recorded share, which keeps it watched.');
    }

    /**
     * The guard records a Windows share by its host and share name in lower case, and the rows
     * keep the library path as it was configured, which a Windows user often spells with capitals,
     * as `\\NAS\Media`. The files of the library paths on a silent share count as on it in their
     * own spelling, so the schedule still skips while every waiting file is on the share.
     */
    public function testAShareConfiguredWithCapitalsIsSkippedByItsLibraryPathsSpelling(): void
    {
        $shares = new SilentShares($this->createTemporaryDirectory('silent-shares'));
        $shares->write('//nas/media', 300.0, 0, ['stat', '//nas/media']);
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('shouldProbe')->willReturn(false);
        $guard->method('rootOf')->willReturnCallback(static fn(string $path): string => str_starts_with($path, '//NAS/Media') ? '//nas/media' : 'C:');
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturn([
            new Library('films', 'Films', '', [new LibraryPath('//NAS/Media/Films', 'movie', 1, null, false)]),
            new Library('local', 'Local', '', [new LibraryPath('C:/Media/Local', 'movie', 1, null, false)]),
        ]);
        // Every waiting file is stored under //NAS/Media/Films, and the SQL compares the spelling as it is.
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('hasFastReadFiles')->willReturnCallback(
            static fn(array $outside = []): Result => Result::successWithBool(!in_array('//NAS/Media/Films', $outside, true)),
        );

        $reason = $this->skipsWith($repository, $shares, $guard, $libraries)->reasonFor($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO));

        self::assertTrue($reason->isSuccess(), $reason->getMessage());
        self::assertSame(NameMark::fromStars('Skipped because every file that waits for its *Detailed MediaInfo* is on //nas/media, which does not answer.'), $reason->getValue());
    }

    /** A recorded share that the guard finds answering again holds nothing back. */
    public function testARecordedShareThatAnswersAgainHoldsNothingBack(): void
    {
        $shares = new SilentShares($this->createTemporaryDirectory('silent-shares'));
        $shares->write('/media/share', 300.0, 0, ['stat', '/media/share']);
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('shouldProbe')->willReturn(true);
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('hasFastReadFiles')->willReturnCallback(static fn(array $outside = []): Result => Result::successWithBool($outside === []));

        self::assertSame('', $this->skipsWith($repository, $shares, $guard)->reasonFor($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO))->getValue());
    }

    /** Only the schedule of the detailed read asks for memory, and it waits while there is none. */
    public function testTheScheduleWaitsWhileThereIsNoMemoryForTheRead(): void
    {
        $this->room = new FixedBackgroundRoom(hasRoom: false);
        $skips = $this->skips(DetailedMediaInfoMode::Automatic->value, true, false);
        self::assertTrue($skips->waitsForMemory($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO)));
        self::assertFalse($skips->waitsForMemory($this->schedule('library-scan')));

        $this->room->hasRoom = true;
        self::assertFalse($skips->waitsForMemory($this->schedule(ScheduleSeeder::READ_DETAILED_MEDIAINFO)));
    }

    private ?FixedBackgroundRoom $room = null;

    private function skipsWith(MediaInfoRepository $repository, SilentShares $shares, UnreachableRootGuard $guard, ?LibraryRegistry $libraries = null): DetailedMediaInfoScheduleSkips
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn(DetailedMediaInfoMode::Automatic->value);
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturn(Result::successWithBool(false));

        return new DetailedMediaInfoScheduleSkips($config, $repository, $scans, $shares, $guard, $libraries ?? self::createStub(LibraryRegistry::class), $this->room ?? new FixedBackgroundRoom());
    }

    public function testAnotherScheduleIsNeverSkippedHere(): void
    {
        self::assertSame('', $this->skips('never', false, true)->reasonFor($this->schedule('library-scan'))->getValue());
    }

    private function skips(string $mode, bool $filesWait, bool $scanActive): DetailedMediaInfoScheduleSkips
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === DetailedMediaInfoMode::SETTING ? $mode : '');
        $repository = self::createStub(MediaInfoRepository::class);
        $repository->method('hasFastReadFiles')->willReturn(Result::successWithBool($filesWait));
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturn(Result::successWithBool($scanActive));

        return new DetailedMediaInfoScheduleSkips($config, $repository, $scans, new SilentShares($this->createTemporaryDirectory('no-silent-shares')), self::createStub(UnreachableRootGuard::class), self::createStub(LibraryRegistry::class), $this->room ?? new FixedBackgroundRoom());
    }

    private function schedule(string $systemKey): Schedule
    {
        $schedule = Schedule::fromRow(['id' => 1, 'kind' => 'system', 'system_key' => $systemKey, 'task_key' => 'a1b2c3d4']);
        self::assertTrue($schedule->isSuccess(), $schedule->getMessage());

        return $schedule->getValue();
    }
}
