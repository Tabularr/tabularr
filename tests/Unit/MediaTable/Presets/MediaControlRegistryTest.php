<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\MediaControlRegistry;
use PHPUnit\Framework\TestCase;

final class MediaControlRegistryTest extends TestCase
{
    public function testEveryEphemeralControlCanBeSharedAndBothMultiValueControlsRetainTheirLists(): void
    {
        // An unsaved change to a column preset belongs to the tab, so no URL carries it.
        self::assertFalse(MediaControlRegistry::descriptor('column_draft')['inShareableUrl'] ?? true);
        foreach ($this->descriptors() as $descriptor) {
            if ($descriptor['scope'] === 'ephemeral' && $descriptor['key'] !== 'column_draft') {
                self::assertTrue($descriptor['inShareableUrl'], $descriptor['key']);
            }
        }
        self::assertTrue(MediaControlRegistry::descriptor('styles')['multiValue'] ?? false);
        self::assertTrue(MediaControlRegistry::descriptor('library')['multiValue'] ?? false);
        self::assertNull(MediaControlRegistry::descriptor('unknown'));
    }

    /**
     * The options of View Mode on Settings → Media Table and the View field of a tag policy name
     * each view as its button in the media table's toolbar does, so a text that names a view
     * matches both.
     */
    public function testEachViewHasTheNameOfItsButtonInTheToolbar(): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../../../../src/Web/Views/pages/media-table.php');
        foreach (MediaControlRegistry::VIEWS as $view => $label) {
            self::assertMatchesRegularExpression('/data-view="' . $view . '"\s+data-tooltip="' . preg_quote($label, '/') . '"\s+aria-label="' . preg_quote($label, '/') . '"/', $page, $view);
        }
    }

    /** @return list<array{key: string, domId: string, queryParam: string, settingKey: ?string, scope: string, gate: ?string, multiValue: bool, inShareableUrl: bool, default: string}> */
    private function descriptors(): array
    {
        /** @var list<array{key: string, domId: string, queryParam: string, settingKey: ?string, scope: string, gate: ?string, multiValue: bool, inShareableUrl: bool, default: string}> */
        return MediaControlRegistry::descriptors();
    }

    // Uniqueness

    public function testKeysAreUnique(): void
    {
        $keys = array_map(static fn(array $d): string => $d['key'], $this->descriptors());
        $this->assertSame(count($keys), count(array_unique($keys)), 'Every descriptor must have a unique key.');
    }

    public function testDomIdsAreUnique(): void
    {
        $ids = array_map(static fn(array $d): string => $d['domId'], $this->descriptors());
        $this->assertSame(count($ids), count(array_unique($ids)), 'Every descriptor must have a unique domId.');
    }

    public function testQueryParamsAreUnique(): void
    {
        $params = array_map(static fn(array $d): string => $d['queryParam'], $this->descriptors());
        $this->assertSame(count($params), count(array_unique($params)), 'Every descriptor must have a unique queryParam.');
    }

    // Scope invariants

    public function testPersistentControlsHaveSettingKeyAndGate(): void
    {
        foreach ($this->descriptors() as $d) {
            if ($d['scope'] !== 'persistent') {
                continue;
            }
            $this->assertNotNull($d['settingKey'], "Persistent control '{$d['key']}' must have a settingKey.");
            // The Posters view's column preset is always remembered, because no setting names another.
            $this->assertSame($d['key'] === 'posters_column_preset', $d['gate'] === null, "Persistent control '{$d['key']}' must have a gate.");
        }
    }

    public function testEphemeralControlsHaveNullSettingKeyAndGate(): void
    {
        foreach ($this->descriptors() as $d) {
            if ($d['scope'] !== 'ephemeral') {
                continue;
            }
            $this->assertNull($d['settingKey'], "Ephemeral control '{$d['key']}' must have null settingKey.");
            $this->assertNull($d['gate'], "Ephemeral control '{$d['key']}' must have null gate.");
        }
    }

    // Shareable-URL invariants

    public function testPersistentControlsAreNeverInShareableUrl(): void
    {
        foreach ($this->descriptors() as $d) {
            if ($d['scope'] !== 'persistent') {
                continue;
            }
            $this->assertFalse($d['inShareableUrl'], "Persistent control '{$d['key']}' must have inShareableUrl === false.");
        }
    }

    public function testOnlyEphemeralControlsMayBeInShareableUrl(): void
    {
        foreach ($this->descriptors() as $d) {
            if ($d['inShareableUrl'] !== true) {
                continue;
            }
            $this->assertSame('ephemeral', $d['scope'], "Only ephemeral controls may have inShareableUrl === true. Got '{$d['scope']}' for '{$d['key']}'.");
        }
    }

    // Scope values are valid

    public function testAllScopesAreValid(): void
    {
        $valid = ['ephemeral', 'persistent'];
        foreach ($this->descriptors() as $d) {
            $this->assertContains($d['scope'], $valid, "Control '{$d['key']}' has invalid scope '{$d['scope']}'.");
        }
    }

    // Only styles is multiValue

    public function testOnlyStylesAndLibraryAreMultiValue(): void
    {
        foreach ($this->descriptors() as $d) {
            if ($d['multiValue']) {
                $this->assertContains($d['key'], ['styles', 'library'], "Only 'styles' and 'library' may be multiValue. Got '{$d['key']}'.");
            }
        }
    }

    // Expected control count

    public function testExpectedControlCount(): void
    {
        // 7 persistent (detail_visible, view, column_preset, posters_column_preset, filter_preset, library, styles)
        // + 11 ephemeral (column_draft, q, path, title, page, task_results, work_folder,
        // temp_filters, additional_files, comparison_columns, task_context_columns) = 18
        $this->assertCount(18, $this->descriptors());
    }
}
