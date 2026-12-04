<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercureSettings;
use App\Web\Config\KeyboardShortcut;
use App\Web\Config\KeyboardShortcutGroup;
use App\Web\Controllers\SettingsKeyboardController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Services\KeyboardShortcuts\KeyboardShortcutBindings;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Mirrors: src/Web/Controllers/SettingsKeyboardController.php
 *
 * The bindings are real, over an in-memory `app_settings` table, and the list partial is
 * rendered from the real views, so a save is checked down to the markup the page swaps in.
 */
final class SettingsKeyboardControllerTest extends TestCase
{
    private SettingsKeyboardController $controller;
    private KeyboardShortcutBindings $bindings;

    protected function setUp(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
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
        $mainDatabase->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        $versionedCache = self::createStub(VersionedCache::class);
        $versionedCache->method('bump')->willReturn(Result::successWithInt(0));
        $resultHandler = new ResultHandler($logger);
        $settings = new AppSettingsRepository($mainDatabase, $logger, new SqliteRunnerFactory(), $versionedCache, $resultHandler);

        $this->bindings = new KeyboardShortcutBindings($settings, $resultHandler);
        $this->controller = new SettingsKeyboardController(
            $this->bindings,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            self::createStub(CsrfService::class),
            (new ReflectionClass(MercureSettings::class))->newInstanceWithoutConstructor(),
            $resultHandler,
            $logger,
        );
    }

    public function testCheckNamesTheCommandAKeyMovesFrom(): void
    {
        $answer = self::json($this->controller->check($this->check('search.focus', 'ctrl+c')));

        self::assertSame('Ctrl+C', $answer['chord']);
        self::assertSame(['Ctrl', 'C'], $answer['keys']);
        self::assertNull($answer['refusal']);
        self::assertSame('Ctrl+C runs Copy Files. Saving moves it to Search.', $answer['moves']);
    }

    public function testCheckRefusesABrowserTabKeyForACommandThatRunsInABrowser(): void
    {
        $answer = self::json($this->controller->check($this->check('search.focus', 'Ctrl+W')));

        self::assertIsString($answer['refusal']);
        self::assertStringContainsString('Close Tab', $answer['refusal']);
    }

    public function testCheckWarnsAboutAKeyTheBrowserUses(): void
    {
        $answer = self::json($this->controller->check($this->check('search.focus', 'Ctrl+F')));

        self::assertNull($answer['refusal']);
        self::assertSame('A browser uses Ctrl+F for Find. This command takes it over.', $answer['warning']);
    }

    public function testCheckRefusesWhatIsNotAKey(): void
    {
        $answer = self::json($this->controller->check($this->check('search.focus', 'Tab')));

        self::assertSame('That key cannot be bound.', $answer['refusal']);
        self::assertSame([], $answer['keys']);
    }

    public function testCheckRefusesAnUnknownCommand(): void
    {
        self::assertSame(400, $this->controller->check($this->check('gone.command', 'F2'))->getStatusCode());
    }

    public function testSaveAnswersWithTheListCarryingTheNewBindings(): void
    {
        $response = $this->controller->save($this->save(['change' => 'assign', 'command' => 'search.focus', 'chord' => 'ctrl+k']));

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        self::assertStringContainsString('id="keyboard-shortcuts"', $html);
        self::assertSame(['Ctrl+K'], $this->listBindings($html)['search.focus'] ?? null);
        self::assertStringContainsString('aria-label="Reset Search"', $html);
        self::assertStringNotContainsString('aria-label="Reset Copy Files"', $html);
    }

    public function testTheListHasASectionAndARowForEveryCommand(): void
    {
        $html = $this->controller->save($this->save(['change' => 'reset-all']))->getBody();

        foreach (KeyboardShortcutGroup::cases() as $group) {
            self::assertStringContainsString('<section class="settings-section" id="' . $group->value . '">', $html);
        }
        foreach (KeyboardShortcut::cases() as $command) {
            self::assertStringContainsString('data-keyboard-command="' . $command->value . '"', $html);
        }
    }

    public function testTheListEndsNavigationAndSelectionWithEscape(): void
    {
        $html = $this->controller->save($this->save(['change' => 'reset-all']))->getBody();

        self::assertSame(2, substr_count($html, '<kbd class="key-caps-key">Esc</kbd>'));
        self::assertStringContainsString('<strong>Close</strong>', $html);
        self::assertStringContainsString('<strong>Clear Selection</strong>', $html);
    }

    public function testTheShortcutsDialogListsEveryCommandWithItsSavedKeys(): void
    {
        self::assertTrue($this->bindings->assign(KeyboardShortcut::Search, 'Ctrl+K')->isSuccess());

        $response = $this->controller->help(new Request('GET', '/partials/shortcut-help'));

        self::assertSame(200, $response->getStatusCode());
        $html = $response->getBody();
        foreach (KeyboardShortcutGroup::cases() as $group) {
            self::assertStringContainsString('id="shortcut-help-group-' . $group->value . '">' . $group->label() . '</h3>', $html);
        }
        foreach (KeyboardShortcut::cases() as $command) {
            self::assertStringContainsString('data-tooltip="' . htmlspecialchars($command->description()) . '"', $html);
        }
        self::assertMatchesRegularExpression('/Search\s*<\/dt>\s*<dd class="shortcut-help-keys"><span class="key-caps"><span class="key-caps-chord"><kbd class="key-caps-key">Ctrl<\/kbd>/', $html);
        self::assertSame(4, substr_count($html, 'shortcut-help-row shortcut-help-row--desktop'));
        self::assertSame(2, substr_count($html, '<kbd class="key-caps-key">Esc</kbd>'));
    }

    public function testResetAllLeavesNoRowWithAReset(): void
    {
        self::assertTrue($this->bindings->assign(KeyboardShortcut::Search, 'F2')->isSuccess());

        $html = $this->controller->save($this->save(['change' => 'reset-all']))->getBody();

        self::assertSame(KeyboardShortcutBindings::defaults(), $this->listBindings($html));
        self::assertStringNotContainsString('aria-label="Reset ', $html);
    }

    /** Reset All takes back every key a person set, which nothing brings back, so it asks in red. */
    public function testResetAllAsksAsADeletion(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/settings/keyboard.php', ['bindings' => $this->bindings->effective()]);

        self::assertMatchesRegularExpression('~data-confirm-title="Reset All Keys"[^>]*data-confirm-variant="danger"~', $html);
    }

    public function testARefusedKeyIsA422WithTheReason(): void
    {
        $response = $this->controller->save($this->save(['change' => 'assign', 'command' => 'search.focus', 'chord' => 'Alt+F4']));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('The system uses Alt+F4 for Close Window, so no command can use it.', $response->getBody());
        self::assertSame(KeyboardShortcutBindings::defaults(), $this->bindings->effective());
    }

    public function testAnUnknownChangeOrCommandIsA400(): void
    {
        self::assertSame(400, $this->controller->save($this->save(['change' => 'swap', 'command' => 'search.focus']))->getStatusCode());
        self::assertSame(400, $this->controller->save($this->save(['change' => 'reset', 'command' => 'gone.command']))->getStatusCode());
    }

    private function check(string $command, string $chord): Request
    {
        return new Request('GET', '/settings/keyboard/check', ['command' => $command, 'chord' => $chord]);
    }

    /** @param array<string, string> $body */
    private function save(array $body): Request
    {
        return new Request('POST', '/settings/keyboard/bindings', [], [], $body);
    }

    /** @return array<mixed> */
    private function listBindings(string $html): array
    {
        self::assertSame(1, preg_match('/data-keyboard-bindings="([^"]*)"/', $html, $match));
        $decoded = json_decode(html_entity_decode($match[1] ?? ''), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array<mixed> */
    private static function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
