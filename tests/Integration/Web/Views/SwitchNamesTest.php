<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Views;

use App\Core\Utils\Cast;
use App\Web\Controllers\ConnectionsController;
use App\Web\Controllers\MetadataSettingsController;
use App\Web\Controllers\ScheduleController;
use App\Web\Controllers\SecurityController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsToolsController;
use App\Web\Controllers\SetupController;
use App\Web\Controllers\TitleTagPageController;
use App\Web\Http\Request;
use App\Web\Setup\SetupStep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Every switch on the Settings pages and on Setup's Features step is announced by a name, the
 * title of its row, as the browser computes it from the drawn page: an `aria-label`, the text of
 * the elements `aria-labelledby` names, a `<label for>` of its id, or the caption inside the
 * switch's label. A switch with none of them is announced by its value, such as "on" or "1".
 *
 * Script Tasks draws its list only while script tasks are turned on in the config file, which
 * this fixture leaves off, and Notifications and Triggers draw a switch only for a target or a
 * trigger, which this fixture has none of. Each of their switches carries an `aria-label` with the
 * name of its script, target, or trigger.
 * Libraries is a page of things added, which holds no setting of its own and so draws no switch.
 */
final class SwitchNamesTest extends SettingsControllerFixture
{
    /** @return array<string, array{class-string, string, string, string, array<string, string>}> */
    public static function pages(): array
    {
        return [
            'General' => [SettingsController::class, 'generalSettings', '/settings/general', 'pages/settings/general.php', []],
            'Media Table' => [SettingsController::class, 'mediaTableSettings', '/settings/media-table', 'pages/settings/media-table.php', []],
            'Scanning' => [SettingsController::class, 'scanning', '/settings/scanning', 'pages/settings/scanning.php', []],
            'Tasks' => [SettingsController::class, 'taskConfigSettings', '/settings/tasks', 'pages/settings/tasks.php', []],
            'File Naming' => [SettingsController::class, 'fileNamingSettings', '/settings/file-naming', 'pages/settings/file-naming.php', []],
            'Backups' => [SettingsController::class, 'backupsSettings', '/settings/backups', 'pages/settings/backups.php', []],
            'Database' => [SettingsController::class, 'databaseSettings', '/settings/database', 'pages/settings/database.php', []],
            'Desktop' => [SettingsController::class, 'desktopSettings', '/settings/desktop', 'pages/settings/desktop.php', []],
            'Tools' => [SettingsToolsController::class, 'toolsSettings', '/settings/tools', 'pages/settings/tools.php', []],
            'Metadata' => [MetadataSettingsController::class, 'index', '/settings/metadata', 'pages/settings/metadata.php', []],
            'Connections' => [ConnectionsController::class, 'connections', '/settings/connections', 'pages/settings/connections.php', []],
            'Schedules' => [ScheduleController::class, 'index', '/settings/schedules', 'pages/settings/schedules.php', []],
            'System Schedules' => [ScheduleController::class, 'systemIndex', '/settings/system-schedules', 'pages/settings/system-schedules.php', []],
            'Title Tags' => [TitleTagPageController::class, 'index', '/settings/tags', 'pages/settings/tags.php', []],
            'Security' => [SecurityController::class, 'index', '/settings/security', 'pages/settings/security.php', []],
            "Setup's Features step" => [SetupController::class, 'show', '/setup/features', 'pages/setup/page.php', ['step' => SetupStep::Features->value]],
        ];
    }

    /**
     * @param class-string $controller
     * @param array<string, string> $route
     */
    #[DataProvider('pages')]
    public function testEverySwitchIsNamedByItsRowsTitle(string $controller, string $method, string $path, string $template, array $route): void
    {
        $this->service($controller)->{$method}(new Request('GET', $path, [], [], [], $route));
        self::assertArrayHasKey($template, $this->rendered, $path . ' drew its page.');
        $html = $this->realRenderer->render($template, Cast::toStringKeyedArray($this->rendered[$template]));

        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR));
        $xpath = new \DOMXPath($document);
        $unnamed = [];
        $misnamed = [];
        $switches = 0;
        foreach ($xpath->query('//input[@role="switch"]') ?: [] as $switch) {
            self::assertInstanceOf(\DOMElement::class, $switch);
            $switches++;
            $name = self::nameOf($switch, $xpath);
            if ($name === '') {
                $unnamed[] = ($switch->getAttribute('name') !== '' ? $switch->getAttribute('name') : $switch->getAttribute('id')) . ' in ' . self::rowOf($switch);
                continue;
            }
            // A switch that stands alone in a settings row is named by the row's title.
            $title = $xpath->query('ancestor::*[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][1]/*[contains(@class, "settings-row-key")]/strong', $switch);
            $inRow = $xpath->query('ancestor::*[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][1]//input[@role="switch"]', $switch);
            if ($title !== false && $title->length === 1 && $inRow !== false && $inRow->length === 1 && $name !== trim((string) $title->item(0)?->nodeValue)) {
                $misnamed[] = $name . ' in ' . self::rowOf($switch) . ', titled ' . trim((string) $title->item(0)?->nodeValue);
            }
        }

        self::assertGreaterThan(0, $switches, $path . ' draws a switch, so the test reads something.');
        self::assertSame([], $unnamed, $path . ': each switch is announced by a name.');
        self::assertSame([], $misnamed, $path . ': a settings row\'s switch is announced by the row\'s title.');
    }

    /** The name a browser gives a switch, from the three sources this page uses. */
    private static function nameOf(\DOMElement $switch, \DOMXPath $xpath): string
    {
        $label = trim($switch->getAttribute('aria-label'));
        if ($label !== '') {
            return $label;
        }
        $ids = preg_split('/\s+/', trim($switch->getAttribute('aria-labelledby'))) ?: [];
        $named = [];
        foreach (array_filter($ids) as $id) {
            $target = $xpath->query('//*[@id="' . $id . '"]');
            $named[] = $target !== false && $target->length === 1 ? trim((string) $target->item(0)?->nodeValue) : '';
        }
        if (array_filter($named) !== []) {
            return implode(' ', $named);
        }
        $for = $switch->getAttribute('id') === '' ? false : $xpath->query('//label[@for="' . $switch->getAttribute('id') . '"]');
        if ($for !== false && $for->length > 0 && trim((string) $for->item(0)?->nodeValue) !== '') {
            return trim((string) $for->item(0)?->nodeValue);
        }
        $caption = $xpath->query('ancestor::label[1]//*[contains(@class, "switch-label")]', $switch);

        return $caption !== false && $caption->length > 0 ? trim((string) $caption->item(0)?->nodeValue) : '';
    }

    /** The setting key of the switch's row, or its section, to find an unnamed switch by. */
    private static function rowOf(\DOMElement $switch): string
    {
        for ($node = $switch->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
            if ($node->getAttribute('data-setting-key') !== '') {
                return 'the row of ' . $node->getAttribute('data-setting-key');
            }
            if ($node->getAttribute('id') !== '') {
                return '#' . $node->getAttribute('id');
            }
        }

        return 'the page';
    }
}
