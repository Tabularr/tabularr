<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReleasedSchemas;
use SplFileInfo;
use Tests\Support\MessageNames;
use Tests\Support\ReadsFolders;

/**
 * A message that a person reads names files, folders, libraries, and titles, so each name or path
 * it joins goes through `LogText::name()` or `LogText::path()`. A right-to-left name followed by a
 * number, such as the library "סדרות 4K", then reads as it is written and not "4 סדרותK", and the
 * words around it keep their order. Three kinds of message are read:
 *
 * - a task's line, the third argument of an `emit()` call, which a task card shows as its Log line
 *   and Run Info shows once the run ends;
 * - a log line, the message of a call to a logger, which the Logs page and a run's log show;
 * - the message of a `Result`, which a run's error, a toast, and the Events page show.
 *
 * {@see MessageNames} says what a name is and when a message joins it. An expression that only
 * looks like a name, such as a count of files, is allowed by an entry of {@see self::EXCEPTIONS},
 * which says why. A migration step a release shipped is left as it shipped, because a released
 * step never changes, so the guard reads only the steps the release record does not hold.
 */
#[ReadsFolders('src')]
final class NamesInMessagesAreIsolatedTest extends TestCase
{
    private const string SOURCE = __DIR__ . '/../../../../src';

    /**
     * An expression a message joins that is not a name a person gave, keyed by its file under src
     * and the expression.
     *
     * @var array<string, string>
     */
    private const array EXCEPTIONS = [
        'MediaProcessing/MusicTags/MusicTagFiles.php $format->label()' => 'The name of a music format, such as DSF, which Tabularr gives it.',
        'Library/Scanner/EpisodeParser.php $seasonFromFolder' => 'The number of the season a folder names.',
        'Tasks/System/DatabaseOptimizeSystemTask.php $cache[\'label\']' => 'The name Tabularr gives a cache it optimizes.',
        'Tasks/System/DatabaseOptimizeSystemTask.php $vacuum[\'label\']' => 'The name Tabularr gives a database it vacuums.',
        'Tasks/System/FileCleanupSystemTask.php $step[\'label\']' => 'The name Tabularr gives a cleanup step.',
        'Tasks/System/PruneHistoryAndLogsSystemTask.php $step[\'label\']' => 'The name Tabularr gives a pruning step.',
        'Tasks/System/InstallExternalToolsSystemTask.php $package->label()' => 'The name of a tool Tabularr installs.',
        'Tasks/System/InstallExternalToolsSystemTask.php $set->downloadName()' => 'The phrase Tabularr gives a set of Tesseract models it installs, such as the English model of Tesseract.',
        'Tools/Provisioning/UnfinishedDownloads.php $download->package->label()' => 'The name of a tool Tabularr installs.',
        'Tools/Provisioning/OcrModelInstaller.php $set->downloadName()' => 'The phrase Tabularr gives a set of Tesseract models it installs, such as the English model of Tesseract.',
        'MediaProcessing/DolbyVision/DolbyVisionRewriter.php $read->profile' => 'The number of the Dolby Vision profile dovi_tool reads.',
        'MetadataProvider/EpisodeOrders/EpisodeOrderFetch.php $label' => 'The name of a kind of metadata provider, such as TMDB.',
        'Tasks/System/MediaServerSyncSystemTask.php $label' => 'The name of a kind of media server, such as Plex.',
        'Connections/Jellyfin/EpisodeOrders/JellyfinFamilyShowOrders.php $label' => 'The name of a kind of media server, Jellyfin or Emby.',
        'MediaServer/EpisodeOrders/EpisodeOrderRunner.php $server->name()' => 'OrderServer::name() writes the connection\'s name with LogText::name().',
        'MediaServer/EpisodeOrders/OrderTargetRepository.php $label' => 'The name of a kind of media server, such as Jellyfin.',
        'Tasks/System/UpdateLibraryStatisticsSystemTask.php $label' => 'Words that already hold the library\'s name through LogText::name().',
    ];

    public function testEveryNameAMessageJoinsIsIsolated(): void
    {
        $findings = [];
        $used = [];
        foreach (self::sources() as $relative => $source) {
            foreach (self::namesIn($source) as [$line, $expression]) {
                $key = $relative . ' ' . $expression;
                if (isset(self::EXCEPTIONS[$key])) {
                    $used[$key] = true;
                    continue;
                }
                $findings[] = $relative . ':' . $line . ' ' . $expression;
            }
        }

        self::assertSame([], $findings, 'Write a name a message joins with LogText::name() and a path with LogText::path(). An expression that is neither goes into EXCEPTIONS with why.');
        self::assertSame([], array_keys(array_diff_key(self::EXCEPTIONS, $used)), 'These exceptions allow an expression no message joins any more, so remove them.');
    }

    public function testTheGuardFindsANameATaskLineJoinsAndPassesAnIsolatedOne(): void
    {
        $source = "<?php\n"
            . "\$reporter->emit('running', 5, 'Reading ' . \$library->name . ' now.');\n"
            . "\$reporter->emit('running', 5, sprintf('Deleting the details %s kept.', \$connection->name), \$path);\n"
            . "\$reporter->emit('running', 5, 'Checking ' . basename(\$path) . '…', \$currentFile);\n"
            . "\$reporter->emit('running', 5, 'Checking ' . LogText::path(\$path) . ' in ' . LogText::name(\$folderName) . '.');\n"
            . "\$reporter->emit('running', 5, \$this->lastProgressLine, \$filePath);\n";

        self::assertSame(
            [[2, '$library->name'], [3, '$connection->name'], [4, '$path']],
            self::namesIn($source),
        );
    }

    public function testTheGuardFindsANameALogLineJoinsAndPassesAnIsolatedOne(): void
    {
        $source = "<?php\n"
            . "\$this->logger->info('Moved ' . \$oldPath . ' to ' . LogText::path(\$newPath) . '.', LogCategory::forClass(self::class));\n"
            . "\$logger->warning(\"Could not read {\$file->path} in \$folder.\", \$category);\n"
            . "\$this->logger->log(LogLevel::Notice, sprintf('Skipped %s.', \$title), \$folderName);\n"
            . "\$this->logger->debug('Found ' . count(\$files) . ' files in ' . LogText::name(basename(\$dir)) . '.');\n"
            . "\$this->languages->notice(\$fileName);\n"
            . "\$this->resolve(\$library->name)->error(\$message);\n"
            . "\$this->logger->info('Read ' . \$stats->getFiles() . ' files and ' . \$titles . ' titles.');\n";

        self::assertSame(
            [[2, '$oldPath'], [3, '$file->path'], [3, '$folder'], [4, '$title']],
            self::namesIn($source),
        );
    }

    public function testTheGuardFindsANameAResultJoinsAndPassesAnIsolatedOne(): void
    {
        $source = "<?php\n"
            . "return Result::fileNotFoundFailure('No file at ' . \$path);\n"
            . "return \\App\\Core\\Models\\Result::failure(sprintf('%s is busy.', \$row['library']), LogLevel::Warning);\n"
            . "return Result::successWithString(\$path, 'Renamed ' . \$entry->getName() . '.');\n"
            . "return Result::noOp('Nothing to do in ' . LogText::path(\$folder) . '.');\n"
            . "return Result::success(\$this->describe(\$name));\n"
            . "return Result::failure(\$path === '' ? 'No path.' : 'No file at ' . \$path . '.');\n"
            . "return Result::failure('Gone: ' . \$this->registry->get(\$id)->name);\n"
            . "return Result::failure(sprintf('Missing %s.', implode(', ', \$paths)));\n"
            . "return Result::failure('In ' . (\$name ?? 'no library') . ': ' . (string) \$title);\n";

        self::assertSame(
            [[2, '$path'], [3, '$row[\'library\']'], [4, '$entry->getName()'], [7, '$path'], [8, '$this->registry->get(…)->name'], [9, '$paths'], [10, '$name'], [10, '$title']],
            self::namesIn($source),
        );
    }

    /** @return list<array{int, string}> Each name the messages of the source join, with its line. */
    private static function namesIn(string $source): array
    {
        return array_map(static fn(array $name): array => [$name['line'], $name['expression']], MessageNames::in($source));
    }

    /** @return array<string, string> Each PHP file's source, keyed by its path under src. */
    private static function sources(): array
    {
        $sources = [];
        $shipped = self::shippedSteps();
        $root = str_replace('\\', '/', (string) realpath(self::SOURCE));
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', $file->getPathname());
            if (str_ends_with($path, '.php') && !isset($shipped[substr($path, strlen($root) + 1)])) {
                $sources[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
            }
        }
        ksort($sources);

        return $sources;
    }

    /**
     * The migration steps a release shipped, by their path under src, which never change.
     *
     * @return array<string, true>
     */
    private static function shippedSteps(): array
    {
        require_once __DIR__ . '/../../../../tools/released-schemas-core.php';
        $shipped = [];
        foreach (ReleasedSchemas::read() as $release) {
            foreach (array_keys($release['steps']) as $step) {
                $shipped['Core/Database/Migration/' . $step . '.php'] = true;
            }
        }

        return $shipped;
    }
}
