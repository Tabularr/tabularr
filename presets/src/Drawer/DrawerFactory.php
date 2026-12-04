<?php

declare(strict_types=1);

namespace PresetSite\Drawer;

use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\SqliteConnection;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaTable\Presets\PresetFileReader;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\PresetPreview\TagSetPreview;
use PresetSite\Catalog\Catalog;
use PresetSite\Preview\PresetFacts;
use PresetSite\Preview\PreviewFrames;
use PresetSite\Preview\RuleWords;
use PresetSite\Preview\StrictLogger;

/**
 * Wires what draws, from the tree's own folder for it.
 */
final class DrawerFactory
{
    /** The folder of the tree that holds what draws. */
    public const string FOLDER = 'drawer';

    /** The invented library. */
    public const string LIBRARY = 'preview.db';

    /** The names of Tabularr's own solid icons. */
    public const string ICONS = 'icons.json';

    public static function create(string $folder): Drawer
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $words   = new RuleWords($folder);
        $library = new PreviewLibrary(new SqliteConnection($folder . '/' . self::LIBRARY, SQLITE3_OPEN_READONLY));
        /** @var list<string> $icons */
        $icons = json_decode((string) file_get_contents($folder . '/' . self::ICONS), true, 4, JSON_THROW_ON_ERROR);

        return new Drawer(
            new PresetFileReader(new PresetShapes(), null),
            new SiteRules($icons),
            // A release before tag sets has no class that draws one, and refuses a tag set.
            new PreviewFrames(PresetPreviewFactory::create($library, new StrictLogger()), $words, Catalog::ASSETS_MARK, class_exists(TagSetPreview::class) ? PresetPreviewFactory::tagSets($library, new StrictLogger()) : null),
            new PresetFacts($words),
        );
    }
}
