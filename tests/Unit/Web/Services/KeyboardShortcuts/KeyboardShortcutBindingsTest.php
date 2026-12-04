<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\KeyboardShortcuts;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Config\KeyboardShortcut;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/Web/Services/KeyboardShortcuts/KeyboardShortcutBindings.php
 *
 * The stored map is read through a real `AppSettingsRepository` over an in-memory
 * `app_settings` table, so the JSON is what a page load reads back.
 */
final class KeyboardShortcutBindingsTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../../../../js/support/keyboard-shortcuts-fixture.js';

    private SqliteConnection $db;
    private AppSettingsRepository $settings;
    private KeyboardShortcutBindings $bindings;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(
            "CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL UNIQUE,
                setting_value TEXT NOT NULL,
                value_type TEXT NOT NULL DEFAULT 'string',
                category TEXT NOT NULL DEFAULT 'general',
                description TEXT,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(0));

        $this->settings = new AppSettingsRepository(
            $mainDatabase,
            $logger,
            new SqliteRunnerFactory(),
            $versionedCache,
            new ResultHandler($logger),
        );
        $this->bindings = new KeyboardShortcutBindings($this->settings, new ResultHandler($logger));
    }

    public function testNothingStoredMeansTheCatalogDefaults(): void
    {
        self::assertSame(KeyboardShortcutBindings::defaults(), $this->bindings->effective());
    }

    public function testAStoredChangeReplacesThatCommandsKeysAlone(): void
    {
        $this->store(['files.copy' => ['ctrl+shift+c'], 'search.focus' => []]);

        $effective = $this->bindings->effective();

        self::assertSame(['Ctrl+Shift+C'], $effective['files.copy']);
        self::assertSame([], $effective['search.focus'], 'An empty list unbinds the command.');
        self::assertSame(['Ctrl+N'], $effective['window.new']);
        self::assertSame(array_keys(KeyboardShortcutBindings::defaults()), array_keys($effective), 'Catalog order holds.');
    }

    public function testAnUnknownIdAndAnInvalidChordAreDropped(): void
    {
        $this->store(['gone.command' => ['F5'], 'files.paste' => ['Ctrl+', 'F9', 'f9', 'Escape']]);

        $effective = $this->bindings->effective();

        self::assertArrayNotHasKey('gone.command', $effective);
        self::assertSame(['F9'], $effective['files.paste']);
    }

    public function testAStoredValueThatIsNotAMapIsIgnored(): void
    {
        $this->store(['files.copy' => 'Ctrl+C']);

        self::assertSame(KeyboardShortcutBindings::defaults(), $this->bindings->effective());
    }

    public function testAssignBindsOneKeyAndStoresOnlyTheChange(): void
    {
        $saved = $this->bindings->assign(KeyboardShortcut::Search, 'ctrl+k');

        self::assertTrue($saved->isSuccess());
        self::assertSame(['Ctrl+K'], $this->bindings->effective()['search.focus']);
        self::assertSame(['search.focus' => ['Ctrl+K']], $this->storedValue());
    }

    public function testAssigningAHeldKeyMovesItOffTheHolder(): void
    {
        self::assertSame([KeyboardShortcut::CopyFiles], $this->bindings->holders(KeyboardShortcut::Search, 'Ctrl+C'));

        self::assertTrue($this->bindings->assign(KeyboardShortcut::Search, 'Ctrl+C')->isSuccess());

        $effective = $this->bindings->effective();
        self::assertSame(['Ctrl+C'], $effective['search.focus']);
        self::assertSame([], $effective['files.copy']);
        self::assertSame([], $this->bindings->holders(KeyboardShortcut::Search, 'Ctrl+C'));
    }

    public function testACommandIsNotItsOwnHolder(): void
    {
        self::assertSame([], $this->bindings->holders(KeyboardShortcut::Search, '/'));
    }

    public function testARefusedKeyIsNotStored(): void
    {
        $refused = $this->bindings->assign(KeyboardShortcut::Search, 'Ctrl+T');
        $invalid = $this->bindings->assign(KeyboardShortcut::Search, 'Ctrl+Banana');

        self::assertTrue($refused->isInvalidArgumentFailure());
        self::assertStringContainsString('New Tab', $refused->getMessage());
        self::assertTrue($invalid->isInvalidArgumentFailure());
        self::assertSame(KeyboardShortcutBindings::defaults(), $this->bindings->effective());
    }

    public function testADesktopCommandMayTakeABrowserTabKey(): void
    {
        self::assertTrue($this->bindings->assign(KeyboardShortcut::NewWindow, 'Ctrl+T')->isSuccess());
        self::assertSame(['Ctrl+T'], $this->bindings->effective()['window.new']);
    }

    public function testUnbindLeavesTheCommandWithNoKey(): void
    {
        self::assertTrue($this->bindings->unbind(KeyboardShortcut::PasteFiles)->isSuccess());

        self::assertSame([], $this->bindings->effective()['files.paste']);
        self::assertSame(['files.paste' => []], $this->storedValue());
    }

    public function testResetTakesTheDefaultKeysBackFromTheCommandThatTookThem(): void
    {
        self::assertTrue($this->bindings->assign(KeyboardShortcut::Search, 'Ctrl+C')->isSuccess());

        self::assertTrue($this->bindings->reset(KeyboardShortcut::CopyFiles)->isSuccess());

        $effective = $this->bindings->effective();
        self::assertSame(['Ctrl+C'], $effective['files.copy']);
        self::assertSame([], $effective['search.focus']);
        self::assertSame(['search.focus' => []], $this->storedValue());
    }

    public function testResetAllStoresAnEmptyMap(): void
    {
        self::assertTrue($this->bindings->assign(KeyboardShortcut::Search, 'F2')->isSuccess());

        self::assertTrue($this->bindings->resetAll()->isSuccess());

        self::assertSame(KeyboardShortcutBindings::defaults(), $this->bindings->effective());
        self::assertSame('{}', $this->db->querySingle("SELECT setting_value FROM app_settings WHERE setting_key = 'ui.keyboard_shortcuts'"));
    }

    /** `tests/js/support/keyboard-shortcuts-fixture.js` is what the JavaScript tests bind. */
    public function testTheJavaScriptFixtureIsTheDefaults(): void
    {
        $source = (string) file_get_contents(self::FIXTURE);
        self::assertSame(1, preg_match('/export const KEYBOARD_SHORTCUTS = (\{.*?\n\});/s', $source, $match), 'The fixture no longer declares KEYBOARD_SHORTCUTS.');

        self::assertSame(KeyboardShortcutBindings::defaults(), json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<mixed> */
    private function storedValue(): array
    {
        $read = $this->settings->getByKey(KeyboardShortcutBindings::SETTING_KEY);
        self::assertTrue($read->isSuccess());
        $value = $read->getValue()['value'] ?? null;
        self::assertIsArray($value);

        return $value;
    }

    /** @param array<string, mixed> $value */
    private function store(array $value): void
    {
        self::assertTrue($this->settings->upsertJson(KeyboardShortcutBindings::SETTING_KEY, $value)->isSuccess());
    }
}
