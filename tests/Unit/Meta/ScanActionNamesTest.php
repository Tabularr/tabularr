<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A scan action is named by who does the work and in which direction.
 *
 * "Ask Connections to Rescan" has other apps look at the disk, "Get Latest" reads another app's
 * data into this one, and "Update" names a scan only in Scan & Update and Deep Scan & Update.
 * The names "Rescan in …", "Update from …", and "Update MediaInfo" said none of that, so no
 * file a reader or a user sees spells one. Migrations describe stored rows and are not read.
 */
final class ScanActionNamesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** A space, or a line break with the comment marker of the next line. */
    private const string GAP = '(?:[ \t]+|[ \t]*\R[ \t]*(?:\*|\/\/|#|>)?[ \t]*)';

    /** The folders read, each to the extensions read in it. */
    private const array TREES = [
        'api'              => ['json', 'yaml'],
        'docs'             => ['md'],
        'site/content'     => ['md'],
        'site/data'        => ['json'],
        'site/shots'       => ['mjs'],
        'src'              => ['php'],
        'web/assets/js'    => ['js', 'ts'],
    ];

    /** Folders that hold stored names or released history. */
    private const array SKIPPED = ['src/Core/Database/', 'src/Config/Migration/', 'site/content/changelog/'];

    /** The trees hold about 3,000 files, so a shorter list means the test is not reading them. */
    private const int FILE_FLOOR = 1500;

    public function testNoFileSpellsARetiredScanActionName(): void
    {
        $read = 0;
        $offenders = [];
        foreach ($this->files() as $file) {
            $read++;
            foreach (self::hitsIn((string) file_get_contents(self::REPO_ROOT . '/' . $file)) as $hit) {
                $offenders[] = $file . ':' . $hit;
            }
        }

        self::assertGreaterThan(self::FILE_FLOOR, $read);
        self::assertSame([], $offenders, "Write Ask Connections to Rescan, Get Latest from …, or Re-read MediaInfo:\n  " . implode("\n  ", $offenders));
    }

    /** Each planted spelling is found, and each name the app uses is not. */
    public function testThePatternFindsEachRetiredNameAndNoCurrentOne(): void
    {
        foreach ([
            "'label' => 'Rescan in Media Managers'",
            'Rescan in %s',
            "Rescan in Media\nServers",
            'Update from Plex',
            'Update From',
            " * queues an Update\n * from Plex run",
            'Update MediaInfo',
            "Update\n  MediaInfo under Library Scan",
        ] as $planted) {
            self::assertCount(1, self::hitsIn($planted), $planted);
        }
        foreach ([
            'Ask Connections to Rescan', 'Get Latest from Plex', 'Re-read MediaInfo', 'Scan & Update', 'Deep Scan & Update',
            'An update from inside the app', 'type MediaServerUpdate from MediaServerNotifyClient', 'Rename in Media Managers',
        ] as $current) {
            self::assertSame([], self::hitsIn($current), $current);
        }
    }

    /** The only scan tasks whose names hold "Update" are the two that read everything. */
    public function testOnlyTheTwoUpdateScansAreNamedUpdate(): void
    {
        $registry = new TaskRegistry();
        $scan = array_map(static fn(TaskDefinition $task): string => $task->getLabel(), $registry->scanFamily());
        self::assertNotSame([], $scan);

        $named = array_values(array_filter($scan, static fn(string $label): bool => str_contains($label, 'Update')));
        sort($named);
        self::assertSame(['Deep Scan & Update', 'Scan & Update'], $named);
    }

    /** @return list<string> */
    private static function hitsIn(string $text): array
    {
        $pattern = '/\bRescan' . self::GAP . 'in\b|(?<![A-Za-z])Update' . self::GAP . '(?:[Ff]rom\b|MediaInfo\b)/';
        $hits = [];
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$found, $offset]) {
            $hits[] = (substr_count($text, "\n", 0, (int) $offset) + 1) . ': ' . preg_replace('/\s+/', ' ', $found);
        }

        return $hits;
    }

    /** @return \Generator<string> */
    private function files(): \Generator
    {
        foreach (self::TREES as $tree => $extensions) {
            $root = self::REPO_ROOT . '/' . $tree;
            /** @var \SplFileInfo $info */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $info) {
                $file = $tree . str_replace('\\', '/', substr($info->getPathname(), strlen($root)));
                if (!in_array($info->getExtension(), $extensions, true)
                    || array_any(self::SKIPPED, static fn(string $skipped): bool => str_starts_with($file, $skipped))) {
                    continue;
                }
                yield $file;
            }
        }
    }
}
