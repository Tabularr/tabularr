<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Tabularr never asks Sonarr, Radarr, Lidarr, Jellyfin, or Emby to refresh the metadata of a whole
 * library, of every series, movie, or artist, or to replace an item's metadata, whoever starts the
 * request, a task a person runs included. A plain rescan of a whole Sonarr, Radarr, or Lidarr
 * library, which reads only the disk, stays only where a person asked for it by a name that says so.
 *
 * Each form such a request takes in the source has a fixture in `tests/Fixtures/RefreshRequestForms`,
 * which the scanner must find, so a form the scanner stops reading fails here first. It stands beside
 * {@see \Tests\Unit\MediaServer\Notify\ServerScanRequestsPassTheGuardTest} and
 * {@see \Tests\Unit\MediaManager\MediaManagerRequestsTouchOnlyChangedTitlesTest}.
 */
final class NoMetadataRefreshOfAWholeLibraryTest extends TestCase
{
    /**
     * Each form, as a pattern over the source, with the files allowed to hold it.
     *
     * @return array<string, array{string, list<string>}>
     */
    private static function forms(): array
    {
        return [
            'a refresh command of Sonarr, Radarr, or Lidarr' => ['/[\'"]name[\'"]\s*=>\s*[\'"]Refresh(Series|Movie|Artist|Album)[\'"]/', []],
            'the refresh command a type holds, sent' => ['/[\'"]name[\'"]\s*=>\s*\$\w+->getMeta\(\)->refreshCommand/', []],
            'a rescan with no title named' => ['/[\'"]name[\'"]\s*=>\s*\$\w+->getRescanCommand\(\)\s*\]/', ['src/Connections/Servarr/Updates/ServarrCommandProcessor.php']],
            'a refresh that replaces an item\'s metadata or images' => ['/[\'"]ReplaceAll(Metadata|Images)[\'"]\s*=>\s*[\'"]?true/', []],
            'a refresh of every library of Jellyfin or Emby' => ['#/Library/Refresh\b#', []],
            'a start of a scheduled task of Jellyfin or Emby' => ['#/ScheduledTasks/Running/#', []],
        ];
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function patterns(): iterable
    {
        yield from self::forms();
    }

    /** @param list<string> $allowed */
    #[DataProvider('patterns')]
    public function testNoSourceSendsTheForm(string $pattern, array $allowed): void
    {
        self::assertSame($allowed, self::filesMatching($pattern));
    }

    /** Every fixture holds a form the scanner finds, and every form has a fixture. */
    public function testEachFixtureHoldsAFormTheScannerFinds(): void
    {
        $fixtures = glob(dirname(__DIR__, 2) . '/Fixtures/RefreshRequestForms/*.php.txt') ?: [];
        self::assertNotEmpty($fixtures);
        $found = [];
        foreach ($fixtures as $fixture) {
            $source = (string) file_get_contents($fixture);
            $forms = array_keys(array_filter(self::forms(), static fn(array $form): bool => preg_match($form[0], $source) === 1));
            self::assertNotSame([], $forms, basename($fixture) . ' holds no form the scanner finds.');
            $found = [...$found, ...$forms];
        }

        self::assertSame([], array_values(array_diff(array_keys(self::forms()), $found)), 'Each form has a fixture.');
    }

    /** @return list<string> */
    private static function filesMatching(string $pattern): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }
}
