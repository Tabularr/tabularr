<?php

declare(strict_types=1);

namespace PresetSite\Preview;

use App\Core\Database\Migration\PresetShapes;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\MediaTable\Presets\PresetFileReader;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\PreviewLibrary;

/**
 * Builds the invented library in memory, in the app's own schema, and what draws over it.
 */
final class CatalogBuilderFactory
{
    /** The folder of the tag sets an app ships, which an app before them lacks. */
    public const string TAG_SETS = 'web/assets/templates/tag_set';

    /**
     * @param string $presets The repository's `presets/` folder.
     * @param string $app     The folder of the app that draws, which holds `web/assets/`.
     * @param int    $builtAt The time the ages of the library's dates count back from.
     * @param PresetShapes|null $shapes The changes of a preset's shape, or null for the app's own.
     */
    public static function create(string $presets, string $app, LoggerInterface $logger, int $builtAt, ?PresetShapes $shapes = null): CatalogBuilder
    {
        $library = new PreviewLibrary(new SqliteConnection(':memory:'));
        $files   = self::fill($library, $presets, $logger, $builtAt);

        // An app that ships no tag set draws none, so a release before them builds as it did.
        $tagSets = is_dir($app . '/' . self::TAG_SETS) ? PresetPreviewFactory::tagSets($library, $logger) : null;

        return new CatalogBuilder($app, PresetPreviewFactory::create($library, $logger), new RuleWords($app), new PresetFileReader($shapes ?? new PresetShapes(), null), $files, $tagSets);
    }

    /** Writes the same library into a file, which the host draws submitted presets over. */
    public static function write(string $file, string $presets, LoggerInterface $logger, int $builtAt): void
    {
        $library = new PreviewLibrary(new SqliteConnection($file));
        self::fill($library, $presets, $logger, $builtAt);
        $library->getDb()->close();
    }

    /** Answers how many files the library holds. */
    private static function fill(PreviewLibrary $library, string $presets, LoggerInterface $logger, int $builtAt): int
    {
        (new CurrentSchema($library, new SchemaDdlOperations($library, $logger)))->create();
        /** @var array{titles: array<string, array<string, mixed>>, files: list<array<string, mixed>>} $rows */
        $rows = require $presets . '/library.php';
        (new LibrarySeeder($library->getDb(), $builtAt))->seed($rows);

        return count($rows['files']);
    }
}
