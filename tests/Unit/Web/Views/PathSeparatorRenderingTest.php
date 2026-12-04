<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Library\Files\DeleteReason;
use App\Library\Files\TrashRemovalReason;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Presenters\FolderBreadcrumb;
use App\Web\Presenters\PathDisplay;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * No user-facing path is rendered with both separator styles in it.
 *
 * The app resolves its own directories by concatenating with '/'. The data root
 * plus "logs", plus "databases". So on Windows every one of them reaches a view
 * as `C:\ProgramData\Tabularr/logs`: a real path, spelled two ways at once.
 * It is invisible to a unit test of the resolver (the value is correct) and to a
 * view test that only checks the path is present (it is), which is how it survived
 * on two settings pages until a user reported it.
 *
 * So the assertion here is deliberately about the *rendering*, not about any one
 * call site: take a mixed-separator path, push it through each surface that shows
 * one, and fail if the output still mixes. A new surface that formats a path
 * itself instead of going through `$showPath`/`$showHostPath` fails the moment it
 * is added to this list. And the last test pins the one-way rule that keeps the
 * fix from corrupting POSIX filenames.
 *
 * @see \App\Core\Utils\PathNormalizer::forDisplay()
 */
final class PathSeparatorRenderingTest extends TestCase
{
    /** A host path as the app actually builds it on Windows. */
    private const string MIXED_HOST_PATH = 'C:\\ProgramData\\Tabularr/logs';

    /** The same path, spelled one way. */
    private const string SHOWN_HOST_PATH = 'C:\\ProgramData\\Tabularr\\logs';

    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $_SESSION['_csrf_token'] = 'view-test-token';
    }

    protected function tearDown(): void
    {
        unset($_SESSION['_csrf_token']);
    }

    public function testGeneralSettingsNoLongerShowsDomainDirectories(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getLogDir')->willReturn(self::MIXED_HOST_PATH);
        $config->method('getDbDir')->willReturn('C:\\ProgramData\\Tabularr/databases');
        $config->method('getTempDir')->willReturn('C:\\ProgramData\\Tabularr/temp');
        $config->method('getTranscodeDir')->willReturn('');
        $config->method('getMountMap')->willReturn(new MountMap([]));

        $html = $this->renderer->render('pages/settings/general.php', [
            'values'    => [],
            'defaults'  => [],
            'themes'    => [],
            'config'    => $config,
            'csrfToken' => 'view-test-token',
        ]);

        self::assertStringNotContainsString(self::MIXED_HOST_PATH, $html);
        self::assertStringNotContainsString('C:\\ProgramData\\Tabularr/databases', $html);
        self::assertStringNotContainsString('C:\\ProgramData\\Tabularr/temp', $html);
    }

    /*
     * There was a test here pinning the copy-to-clipboard payload on the Log Directory
     * row: the button had to hand over the STORED spelling, since display normalization
     * is lossy and that string left the page into support questions and config.json.
     *
     * The two read-only directory rows no longer carry a copy button. They are facts
     * about where this install keeps its files, and the path is selectable text like any
     * other. So no value leaves the page and there is nothing left to pin. The lossiness
     * that made the distinction matter is still covered: every remaining case above
     * asserts the DISPLAYED path, which is the half that is allowed to be normalized.
     */

    public function testBackupsPageOwnsTheBackupDirectoryInput(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbBackupDir')->willReturn('C:\\ProgramData\\Tabularr/backups');

        $html = $this->renderer->render('pages/settings/backups.php', [
            'values'   => ['db_backup_dir' => 'C:\\ProgramData\\Tabularr/backups'],
            'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
            'restoreReportHtml' => '',
        ]);

        self::assertStringContainsString('name="db_backup_dir"', $html);
        self::assertStringNotContainsString('name="db_backup_dir"', $this->renderer->render('pages/settings/database.php', [
            'values' => [], 'defaults' => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
        ]));
    }

    public function testStatusPageShowsTheDatabaseAndBackupPathsWithOneSeparator(): void
    {
        $html = $this->renderer->render('pages/settings/status.php', [
            'dbPath'    => 'C:\\ProgramData\\Tabularr/databases/tabularr.db',
            'backupDir' => 'C:\\ProgramData\\Tabularr/backups',
        ]);

        $this->assertShownWithOneSeparator(
            $html,
            'C:\\ProgramData\\Tabularr\\databases\\tabularr.db',
            'C:\\ProgramData\\Tabularr/databases/tabularr.db',
        );
        $this->assertShownWithOneSeparator(
            $html,
            'C:\\ProgramData\\Tabularr\\backups',
            'C:\\ProgramData\\Tabularr/backups',
        );
    }

    public function testLogsPageShowsTheLogDirectoryWithOneSeparator(): void
    {
        $html = $this->renderer->render('pages/settings/logs.php', [
            'logDirConfigured' => true,
            'logDir'           => self::MIXED_HOST_PATH,
            'fileRows'         => [],
        ]);

        $this->assertShownWithOneSeparator($html, self::SHOWN_HOST_PATH, self::MIXED_HOST_PATH);
    }

    /**
     * Each Settings to Trash row's original directory is a MEDIA path and takes the user's
     * chosen display mode (`$showPath`). Not the host treatment the app's own folders get.
     * Reading it the other way renders correctly on a box with no mount map and wrongly on
     * every install that has one.
     *
     * The configured trash ROOT is no longer asserted here, because the page no longer
     * displays it: it is the editable `trash_dir` field in the section above the list, and
     * an editable field shows the stored string verbatim so that saving it back cannot
     * rewrite what the user typed. The host-path rendering rule is still covered by the
     * Logs and Database cases either side of this one.
     */
    public function testTrashRowsShowEachRowsFolderWithOneSeparator(): void
    {
        $entry = new TrashLedgerEntry(
            mediaFileId: 1,
            trashedPath: '',
            removedAt: '2026-08-20 09:00:00',
            removedReason: TrashRemovalReason::EXPIRED,
            filename: 'Film.mkv',
            filePath: 'D:\\Media\\Movies/Film/Film.mkv',
            fileSize: 1024,
            deletedAt: '2026-08-01 10:00:00',
            deletedReason: DeleteReason::TRASHED,
        );

        $html = $this->renderer->render('pages/settings/trash.php', [
            'rows'          => [$entry],
            'total'         => 1,
            'ledgerTotal'   => 1,
            'page'          => 1,
            'perPage'       => 50,
            'totalPages'    => 1,
            'search'        => '',
            'state'         => '',
            'source'        => '',
            'filtered'      => false,
            'retentionDays' => 0,
            'values'        => [],
            'defaults'      => \App\Config\SettingsRegistry::SETTING_DEFAULTS,
            'trashDir'      => 'C:\\ProgramData\\Tabularr/trash',
            'pathDisplay'   => $this->pathDisplay('server'),
        ]);

        $this->assertShownWithOneSeparator($html, 'D:\\Media\\Movies\\Film', 'D:\\Media\\Movies/Film');
    }

    public function testDatabaseSizeCardShowsEachFilePathWithOneSeparator(): void
    {
        $html = $this->renderer->render('partials/settings-database-size.php', [
            'rows' => [[
                'label'  => 'Library',
                'path'   => 'C:\\ProgramData\\Tabularr/databases/tabularr.db',
                'exists' => true,
                'size'   => '1 MB',
                'wal'    => '',
            ]],
            'total' => '1 MB',
        ]);

        $this->assertShownWithOneSeparator(
            $html,
            'C:\\ProgramData\\Tabularr\\databases\\tabularr.db',
            'C:\\ProgramData\\Tabularr/databases/tabularr.db',
        );
    }

    /**
     * Media paths take the same rule, and reach it through a different door:
     * `$showPath`. The display-mode presenter. Rather than `$showHostPath`.
     */
    public function testMediaPathsAreShownWithOneSeparatorInServerMode(): void
    {
        $display = $this->pathDisplay('server');

        self::assertSame('D:\\Media\\Movies\\Film', $display->display('D:/Media/Movies/Film'));
        self::assertSame('D:\\Media\\Movies\\Film', $display->display('D:\\Media\\Movies/Film'));
    }

    /**
     * The breadcrumb rebuilds a path from segments rather than rewriting it whole,
     * so it needs the separator decision made the same way. Otherwise a Windows
     * path walks with POSIX joints.
     */
    public function testBreadcrumbJoinsWindowsSegmentsWithBackslashes(): void
    {
        $build = $this->breadcrumbBuilder($this->pathDisplay('server'));
        $html = $build('D:/Media/Movies', ['D:/Media']);

        self::assertStringContainsString('<span class="path-crumb path-sep">\\</span>', $html);
        self::assertStringNotContainsString('<span class="path-crumb path-sep">/</span>', $html);
        // Navigation still addresses the stored, forward-slash form.
        self::assertStringContainsString('data-path="D:/Media/Movies"', $html);
    }

    public function testPosixBreadcrumbStillJoinsWithForwardSlashes(): void
    {
        $build = $this->breadcrumbBuilder($this->pathDisplay('server'));
        $html = $build('/mnt/media/Movies', ['/mnt/media']);

        self::assertStringContainsString('<span class="path-crumb path-sep">/</span>', $html);
        self::assertStringNotContainsString('path-sep">\\<', $html);
    }

    /**
     * The rewrite is one-way on purpose. `\` is a legal character in a POSIX
     * filename, so a POSIX path that contains one is not a mixed rendering. It is
     * a file whose name has a backslash in it, and "fixing" it would name a
     * different file.
     */
    public function testAPosixPathContainingABackslashIsLeftAlone(): void
    {
        $awkward = '/mnt/media/Movies/AC\\DC Live.mkv';

        self::assertSame($awkward, $this->pathDisplay('server')->display($awkward));
    }

    /**
     * Fails on the exact defect this class exists for: the path is present, but
     * still spelled two ways.
     */
    private function assertShownWithOneSeparator(string $html, string $shown, string $mixed): void
    {
        self::assertStringContainsString(
            htmlspecialchars($shown, ENT_QUOTES, 'UTF-8'),
            $html,
            'expected the path to be shown with one separator style',
        );
        self::assertStringNotContainsString(
            htmlspecialchars($mixed, ENT_QUOTES, 'UTF-8'),
            $html,
            'the path is rendered with mixed separators — route it through $showPath/$showHostPath',
        );
    }

    /**
     * The folder breadcrumb the grid's folder rows draw, for a display mode.
     *
     * @return callable(string, string[]): string
     */
    private function breadcrumbBuilder(PathDisplay $pathDisplay): callable
    {
        return static fn(string $path, array $libraryPaths): string => FolderBreadcrumb::html($path, $libraryPaths, $pathDisplay);
    }

    private function pathDisplay(string $mode): PathDisplay
    {
        $config = $this->createMock(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->expects(self::atLeastOnce())->method('settingString')->with('ui.path_display')->willReturn($mode);

        return new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }
}
