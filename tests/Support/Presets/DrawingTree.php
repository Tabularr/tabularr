<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;
use PresetSite\Drawer\DrawerFactory;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\RuleWords;
use PresetSite\Preview\StrictLogger;
use PresetSite\Release\DrawerTree;

/**
 * Writes the folder that draws into a tree, as the build does. The app's classes are the checkout's own.
 */
final class DrawingTree
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The folder, made once for the process. */
    private static ?string $library = null;

    public static function write(string $tree): void
    {
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        $folder = $tree . '/' . DrawerFactory::FOLDER;
        mkdir($folder . '/' . dirname(RuleWords::SOURCE), recursive: true);
        copy(self::ROOT . '/' . RuleWords::SOURCE, $folder . '/' . RuleWords::SOURCE);
        file_put_contents($folder . '/' . DrawerFactory::ICONS, json_encode((new DrawerTree(self::ROOT, self::ROOT))->icons(), JSON_THROW_ON_ERROR));
        if (self::$library === null) {
            CatalogBuilderFactory::write($folder . '/' . DrawerFactory::LIBRARY, self::ROOT . '/presets', new StrictLogger(), PresetHost::NOW);
            self::$library = (string) file_get_contents($folder . '/' . DrawerFactory::LIBRARY);
        }
        file_put_contents($folder . '/' . DrawerFactory::LIBRARY, self::$library);
    }
}
