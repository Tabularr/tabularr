<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V281OtherNamesInTitleGroup;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V281 moves Other Names of a provider from its Details group to its Title group wherever a person
 * saved it: a column, a sort, a filter or style rule that names the group and the field apart, and
 * a rename template that names the key. Whatever else a row holds stays as it is, and applying the
 * step twice changes nothing more.
 */
final class V281OtherNamesInTitleGroupTest extends LibraryMutationDatabaseTest
{
    public function testItTargetsTwoHundredEightyOne(): void
    {
        $step = new V281OtherNamesInTitleGroup();

        self::assertSame(281, $step->targetVersion());
        self::assertNotSame('', $step->describe());
    }

    public function testEverySavedOtherNamesMovesToTheTitleGroupAndNothingElseChanges(): void
    {
        $column = '[{"key":"file.filename"},{"key":"themoviedb_details.other_names","width":"240px","label":"AKA"},{"key":"thetvdb_details.keywords"}]';
        $filter = '{"rules":[{"source":"thetvdb_details","field":"other_names","operator":"contains","values":["Club"]},{"source":"thetvdb_details","field":"keywords","operator":"eq","values":["x"]}]}';
        $this->exec("INSERT INTO ui_presets (id, kind, name, config_json) VALUES (1, 'column', 'Mine', '" . $column . "'), (2, 'filter', 'Mine', '" . $filter . "'), (3, 'column', 'Other', '[{\"key\":\"file.filename\"}]'), (4, 'filter', 'Broken', 'other_names but not json')");
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json) VALUES (1, 'Rename', 'rename', '{\"template\":\"{title.title} ({themoviedb_details.other_names})\"}')");

        $this->apply();
        $this->apply();

        $presets = array_column($this->rows('SELECT id, config_json FROM ui_presets ORDER BY id'), 'config_json', 'id');
        self::assertSame('[{"key":"file.filename"},{"key":"themoviedb_title.other_names","width":"240px","label":"AKA"},{"key":"thetvdb_details.keywords"}]', $presets[1]);
        self::assertSame('{"rules":[{"source":"thetvdb_title","field":"other_names","operator":"contains","values":["Club"]},{"source":"thetvdb_details","field":"keywords","operator":"eq","values":["x"]}]}', $presets[2]);
        self::assertSame('[{"key":"file.filename"}]', $presets[3]);
        self::assertSame('other_names but not json', $presets[4]);
        self::assertSame('{"template":"{title.title} ({themoviedb_title.other_names})"}', $this->rows('SELECT options_json FROM task_presets WHERE id = 1')[0]['options_json']);
    }

    /** Every key the step writes is a column and a filter the catalogs have, and no old key is. */
    public function testEveryNewKeyIsAColumnAndAFilter(): void
    {
        foreach (V281OtherNamesInTitleGroup::movedKeys() as $old => $new) {
            self::assertArrayHasKey($new, MediaColumnReferenceCatalog::columns(), $old);
            self::assertArrayHasKey($new, MediaTableMetadata::filterFields(), $old);
            self::assertArrayNotHasKey($old, MediaColumnReferenceCatalog::columns(), $old);
        }
    }

    private function apply(): void
    {
        self::assertTrue((new V281OtherNamesInTitleGroup())->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger)->isSuccess());
    }
}
