<?php

declare(strict_types=1);

namespace PresetSite\Release;

use PresetSite\Drawer\DrawerFactory;
use PresetSite\Preview\RuleWords;

/**
 * Lists the files of the tree's folder that draws a submitted preset, by their path in the tree.
 *
 * Of Tabularr's classes it holds those a drawing loads and no other, which `record-drawing.php` finds by
 * drawing everything a preset can hold.
 */
final readonly class DrawerTree
{
    /** The site's own classes that draw, relative to `presets/src/`. */
    private const array CODE = [
        'Drawer/Drawer.php', 'Drawer/DrawerDoor.php', 'Drawer/DrawerFactory.php', 'Drawer/SiteRules.php',
        'Preview/PresetFacts.php', 'Preview/PreviewFrames.php', 'Preview/RuleWords.php', 'Preview/StrictLogger.php',
    ];

    /** The icons Tabularr ships, as its own icon picker lists them. */
    private const string ICON_LIST = 'web/assets/js/app/font-awesome-solid-catalog.js';

    /**
     * @param string $app The folder of the app that draws, which holds `src/` and `web/assets/`.
     */
    public function __construct(
        private string $repository,
        private string $app,
    ) {}

    /**
     * @param list<string> $closure The files of the app a drawing loads, relative to the app.
     * @return array<string, string> Each source file, by its path in the tree.
     */
    public function files(array $closure): array
    {
        $files = [
            DrawerFactory::FOLDER . '/autoload.php'         => $this->repository . '/presets/drawer/autoload.php',
            DrawerFactory::FOLDER . '/' . RuleWords::SOURCE => $this->app . '/' . RuleWords::SOURCE,
        ];
        foreach (self::CODE as $file) {
            $files[DrawerFactory::FOLDER . '/site/' . $file] = $this->repository . '/presets/src/' . $file;
        }
        foreach ($closure as $file) {
            $files[DrawerFactory::FOLDER . '/' . $file] = $this->app . '/' . $file;
        }

        return $files;
    }

    /**
     * The names of Tabularr's own solid icons, an icon's older names included.
     *
     * @return list<string>
     */
    public function icons(): array
    {
        preg_match_all('/"(fa-[a-z0-9-]+)"/', (string) file_get_contents($this->app . '/' . self::ICON_LIST), $names);

        return array_values(array_unique($names[1]));
    }
}
