<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Backup\SetAsideFiles;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Lifecycle\DesktopServer;
use App\Core\Lifecycle\InstallShape;
use App\Tasks\Scripts\ScriptTaskMasterSwitch;
use App\Web\Models\SettingsSearchEntry;
use App\Web\Services\SettingsSearchScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Which entries of the settings search an install draws.
 *
 * `SettingsSearchWalkTest` holds each rule against the page it speaks for. These tests hold
 * both answers of each rule, because the walk renders one install.
 */
final class SettingsSearchScopeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<string, string|false> What the two variables a Desktop Server is known by held before the test. */
    private array $before = [];

    protected function setUp(): void
    {
        foreach ([DesktopServer::MACOS_ENV, InstallShape::ENV] as $name) {
            $this->before[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testASettingEveryInstallDrawsIsDrawn(): void
    {
        self::assertTrue($this->scope()->draws(self::entry('general', 'general.theme')));
    }

    public function testWorkFoldersIsDrawnOnceOneExistsOrOneMayBeMade(): void
    {
        $entry = self::entry('libraries', 'work-folders');

        self::assertFalse($this->scope()->draws($entry));
        self::assertTrue($this->scope(tasksOutside: true)->draws($entry));
        self::assertTrue($this->scope(workFolders: [new Library('work-1', 'Downloads', '', [], LibraryKind::WorkFolder)])->draws($entry));
    }

    public function testReachableFromIsDrawnOnADesktopServerAlone(): void
    {
        $entry = self::entry('security', 'server.listen');

        self::assertFalse($this->scope()->draws($entry));

        putenv(DesktopServer::MACOS_ENV . '=1');

        self::assertTrue($this->scope()->draws($entry));
    }

    /** @return iterable<string, array{string, bool}> the key and whether it is drawn while script tasks are on */
    public static function scriptTaskEntries(): iterable
    {
        yield 'the steps that turn them on' => ['turn-on', false];
        yield 'the list' => ['script-tasks', true];
        yield 'Check Again' => ['script_tasks.check_again', true];
        yield 'New Task Key' => ['script_tasks.new_key', true];
    }

    #[DataProvider('scriptTaskEntries')]
    public function testTheScriptTasksPageDrawsItsListOrTheStepsThatTurnThemOn(string $key, bool $drawnWhileOn): void
    {
        $entry = self::entry('script-tasks', $key);

        self::assertSame($drawnWhileOn, $this->scope(scriptTasks: true)->draws($entry));
        self::assertSame(!$drawnWhileOn, $this->scope()->draws($entry));
    }

    /** Settings → Backups draws its Set-Aside Files section only while a set-aside file is there to list. */
    public function testSetAsideFilesIsDrawnWhileAFileIsSetAside(): void
    {
        $entry = self::entry('backups', 'set-aside');
        $folder = $this->createTemporaryDirectory('search-scope-set-aside');

        self::assertFalse($this->scope(dataFolder: $folder)->draws($entry));

        file_put_contents($folder . '/tabularr.db.set-aside-20261219-120000', 'a newer version\'s database');

        self::assertTrue($this->scope(dataFolder: $folder)->draws($entry));
    }

    /** A key is one page's, so the same key on another page is not judged by the rule. */
    public function testARuleSpeaksForItsOwnPage(): void
    {
        self::assertTrue($this->scope()->draws(self::entry('general', 'work-folders')));
    }

    /** @param list<Library> $workFolders */
    private function scope(bool $tasksOutside = false, array $workFolders = [], bool $scriptTasks = false, ?string $dataFolder = null): SettingsSearchScope
    {
        $dataFolder ??= $this->createTemporaryDirectory('search-scope');
        $config = self::createStub(Config::class);
        $config->method('fileSettingBool')->willReturnCallback(static fn(string $key): bool => match ($key) {
            'tasks_outside_libraries' => $tasksOutside,
            'script_tasks_enabled' => $scriptTasks,
            default => false,
        });
        $config->method('getDbDir')->willReturn($dataFolder);
        $config->method('getConfigJsonPath')->willReturn($dataFolder . '/config.json');
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getWorkFolders')->willReturn($workFolders);

        return new SettingsSearchScope($config, $libraries, new ScriptTaskMasterSwitch($config), new SetAsideFiles($config));
    }

    private static function entry(string $page, string $key): SettingsSearchEntry
    {
        return new SettingsSearchEntry($key, $page, 'Page', 'fa-solid fa-gear', '', '', 'Label', '', '');
    }
}
