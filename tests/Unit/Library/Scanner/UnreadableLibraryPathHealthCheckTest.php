<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Health\HealthSeverity;
use App\Core\Lifecycle\InstallShape;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\UnreadableLibraryPathHealthCheck;
use App\Library\Scanner\UnreadableScanPathRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * Settings / Status' answer to "is anything wrong?" for a library the app cannot read.
 *
 * On the TrueNAS install that found this the answer was "No problems detected" while
 * the entire library sat behind a directory mode 0750 under another uid. The scan had
 * stepped over it, logged a warning nobody reads, and reported "no files were found in
 * the selected location".
 */
final class UnreadableLibraryPathHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    /** The ordinary install says nothing. A status page that always speaks is ignored. */
    public function testNoRecordedPathsRaisesNothing(): void
    {
        self::assertSame([], $this->check([])->issues());
    }

    public function testARecordedPathIsNamedAsAWarning(): void
    {
        $issues = $this->check(['/mnt/tank/media' => '2026-08-29 10:00:00'])->issues();

        self::assertCount(1, $issues);
        self::assertSame(UnreadableLibraryPathHealthCheck::KEY, $issues[0]->key);
        // Warning, never error: the app starts, browses and scans exactly as before.
        // Over less than the whole library.
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A library folder could not be read', $issues[0]->title);
        self::assertStringContainsString('/mnt/tank/media', $issues[0]->message);
    }

    /**
     *  The fix, not just the symptom. `chmod` alone does not solve the container case,
     * which is the one this was found in. The app's process has to be a member of the
     * group that owns the files.
     */
    public function testTheMessageNamesBothHalvesOfTheFix(): void
    {
        $issues = $this->check(['/mnt/tank/media' => '2026-08-29 10:00:00'])->issues();

        self::assertStringContainsString('ownership', $issues[0]->message);
        self::assertStringContainsString('permissions', $issues[0]->message);
        self::assertStringContainsString('container', $issues[0]->message);
    }

    /** Sticky, not dismissable: the next scan of the same scope clears the record itself. */
    public function testTheIssueIsStickyAndPointsAtTheLibrarySettings(): void
    {
        $issues = $this->check(['/mnt/tank/media' => '2026-08-29 10:00:00'])->issues();

        self::assertFalse($issues[0]->dismissable);
        self::assertTrue($issues[0]->hasAction());
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    public function testSeveralPathsAreCountedInTheTitle(): void
    {
        $issues = $this->check([
            '/mnt/tank/movies' => '2026-08-29 10:00:00',
            '/mnt/tank/music'  => '2026-08-29 10:00:00',
        ])->issues();

        self::assertSame('2 library folders could not be read', $issues[0]->title);
    }

    /** One share with the wrong group is hundreds of folders; the count stays true. */
    public function testALongListIsCappedInTheMessage(): void
    {
        $recorded = [];
        for ($i = 1; $i <= 8; $i++) {
            $recorded['/mnt/tank/media/show-' . $i] = '2026-08-29 10:00:00';
        }

        $issues = $this->check($recorded)->issues();

        self::assertSame('8 library folders could not be read', $issues[0]->title);
        self::assertStringContainsString('/mnt/tank/media/show-1, /mnt/tank/media/show-2, /mnt/tank/media/show-3, and 5 more, so', $issues[0]->message);
        self::assertStringNotContainsString('/mnt/tank/media/show-4', $issues[0]->message);
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAFailedReadSaysTheFoldersWereNotChecked(): void
    {
        $repository = self::createStub(UnreadableScanPathRepository::class);
        $repository->method('listPaths')->willReturn(
            Result::databaseFailure('runtime.db is not attached.'),
        );

        $check = new UnreadableLibraryPathHealthCheck($repository, $this->resultHandler());

        self::assertNotChecked($check->issues(), UnreadableLibraryPathHealthCheck::KEY);
    }

    /** On the Windows service a local folder the scan could not open names Setup as the fix. */
    public function testOnTheWindowsServiceALocalFolderNamesSetup(): void
    {
        $original = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=service');
        try {
            $issues = $this->check(['C:/Users/owner/Videos/Movies' => '2026-11-20 03:00:00'])->issues();
            putenv(InstallShape::ENV . '=desktop');
            $desktop = $this->check(['C:/Users/owner/Videos/Movies' => '2026-11-20 03:00:00'])->issues();
        } finally {
            putenv(is_string($original) ? InstallShape::ENV . '=' . $original : InstallShape::ENV);
        }

        self::assertStringContainsString('Run Setup again', $issues[0]->message);
        self::assertStringNotContainsString('In a container', $issues[0]->message);
        self::assertStringNotContainsString('Setup', $desktop[0]->message);
    }

    /** @param array<string, string> $recorded path => first_seen_at */
    private function check(array $recorded): UnreadableLibraryPathHealthCheck
    {
        $repository = self::createStub(UnreadableScanPathRepository::class);
        $repository->method('listPaths')->willReturn(
            Result::successWithArray($recorded, 'loaded.', LogLevel::Debug),
        );

        return new UnreadableLibraryPathHealthCheck($repository, $this->resultHandler());
    }

    private function resultHandler(): ResultHandler
    {
        return new ResultHandler(self::createStub(LoggerInterface::class));
    }
}
