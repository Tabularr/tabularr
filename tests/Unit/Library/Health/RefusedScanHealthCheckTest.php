<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Config\AppSettingsRepository;
use App\Config\Model\LibraryPath;
use App\Core\Health\HealthSeverity;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\MissingFilesGuard;
use App\Library\Health\RefusedScanHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Health\AssertsNotChecked;

/** The Status row for a scan Bulk Delete Guard refused. */
final class RefusedScanHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testNothingIsReportedWhenNoScanWasRefused(): void
    {
        self::assertSame([], $this->check([])->issues());
        self::assertSame([], $this->check([], ['refused_at' => '2026-11-23 10:00:00', 'refused_files' => 4, 'reported' => true])->issues());
    }

    public function testAScanPastThePercentageNamesItsFolderTheShareAndBothWaysOut(): void
    {
        $issues = $this->check([self::refusal(['/data/movies'], 1642, 2008)])->issues();

        self::assertCount(1, $issues);
        self::assertSame(RefusedScanHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A scan stopped before marking files missing', $issues[0]->title);
        self::assertSame(
            'A scan of /data/movies stopped, because it would have marked 1,642 of 2,008 indexed files (81.8%) missing.'
            . ' Nothing was marked. If the files are there, check that every folder is mounted and spelled as this machine'
            . NameMark::fromStars(' sees it, and scan again. If they really are gone, raise *Bulk Delete Guard* on ') . NameMark::of(SettingsPath::Scanning->value) . ' and scan again.',
            $issues[0]->message,
        );
        self::assertTrue($issues[0]->hasAction());
        self::assertFalse($issues[0]->dismissable, 'it stays until a scan settles it');
    }

    /** A scan stopped by the ones before it passes when a person starts it. */
    public function testAScanStoppedByTheOnesBeforeItNamesBothNumbers(): void
    {
        $issues = $this->check([self::refusal(['/data/movies/Film'], 6, 30, 30)])->issues();

        self::assertCount(1, $issues);
        self::assertSame(
            'A scan of /data/movies/Film stopped, because it would have marked 6 files missing. With the 30 that automatic'
            . ' scans marked in the 24 hours before it, that is 60.0% of 60 indexed files. Nothing was marked. If the files'
            . ' are there, check that every folder is mounted and spelled as this machine sees it, and scan again. If they'
            . NameMark::fromStars(' really are gone, scan your libraries yourself, and raise *Bulk Delete Guard* on ') . NameMark::of(SettingsPath::Scanning->value) . ' if that'
            . ' scan stops too.',
            $issues[0]->message,
        );
    }

    public function testSeveralScansAreOneRow(): void
    {
        $issues = $this->check([
            self::refusal(['/data/movies/A', '/data/movies/B'], 6, 30, 30),
            self::refusal(['/data/movies/C', '/data/movies/D'], 1, 30, 30),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('2 scans stopped before marking files missing', $issues[0]->title);
        self::assertStringStartsWith(
            '2 scans of /data/movies/A, /data/movies/B, /data/movies/C, and 1 more stopped. The last would have marked 1 file missing.',
            $issues[0]->message,
        );
    }

    /** Raising the setting is named when one of several scans was past it by itself. */
    public function testOneScanPastThePercentageAmongSeveralNamesTheSetting(): void
    {
        $issues = $this->check([
            self::refusal(['/data/movies/A'], 42, 60),
            self::refusal(['/data/movies/C'], 1, 30, 30),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertStringEndsWith(NameMark::fromStars('raise *Bulk Delete Guard* on ') . NameMark::of(SettingsPath::Scanning->value) . ' and scan again.', $issues[0]->message);
    }

    public function testAScanOfEveryLibraryIsNamedAsOne(): void
    {
        $issues = $this->check([self::refusal([], 42, 60)])->issues();

        self::assertCount(1, $issues);
        self::assertStringStartsWith('A scan of your libraries stopped,', $issues[0]->message);
    }

    /** A library that was removed has no files left to settle. */
    public function testAFolderNoLibraryHoldsIsNotReported(): void
    {
        $issues = $this->check([
            self::refusal(['/old/movies'], 42, 60),
            self::refusal(['/old/music', '/data/movies/Film', '/data'], 6, 60),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertStringStartsWith('A scan of /data/movies/Film, /data stopped,', $issues[0]->message);
        self::assertSame([], $this->check([self::refusal(['/old/movies'], 42, 60)])->issues());
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAnUnreadableSettingsStoreSaysTheScansWereNotChecked(): void
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::databaseFailure('app_settings unreadable'));

        self::assertNotChecked($this->checkOver($settings)->issues(), RefusedScanHealthCheck::KEY);
    }

    /** It reads the one settings row the guard writes, and nothing else. */
    public function testItReadsOneSettingsRow(): void
    {
        $settings = $this->createMock(AppSettingsRepository::class);
        $settings->expects(self::once())->method('getByKey')->with(MissingFilesGuard::STATE_KEY)->willReturn(Result::successWithArray([]));

        self::assertSame([], $this->checkOver($settings)->issues());
    }

    /**
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    private static function refusal(array $paths, int $files, int $liveTotal, int $earlier = 0): array
    {
        return ['at' => '2026-11-23 10:00:00', 'paths' => $paths, 'files' => $files, 'live_total' => $liveTotal, 'earlier' => $earlier];
    }

    /**
     * @param list<array<string, mixed>> $refusals
     * @param array<string, mixed> $state
     */
    private function check(array $refusals, array $state = []): RefusedScanHealthCheck
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(
            Result::successWithArray(['value' => [...$state, 'refusals' => $refusals]], '', LogLevel::Debug),
        );

        return $this->checkOver($settings);
    }

    private function checkOver(AppSettingsRepository $settings): RefusedScanHealthCheck
    {
        return new RefusedScanHealthCheck(
            $settings,
            FixedLibraryRegistry::withPaths([new LibraryPath('/data/movies', 'movie', 1, null, false)]),
            self::createStub(ResultHandler::class),
        );
    }
}
