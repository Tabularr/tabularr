<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Model;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every mapper Tabularr builds for a connection logs the remote paths it refuses, so a path
 * with a NUL byte that Plex, Jellyfin, Emby, Bazarr, Tdarr, or a Servarr app sends leaves a
 * Warning line wherever it is dropped, and a new caller cannot drop one in silence.
 *
 * A mapper whose statement only turns local paths into remote ones never refuses a path, so
 * `(new PathMapper(...))->toRemoteCandidates(...)` and its siblings pass without a refusal log,
 * and a mapper kept in a variable for that alone is listed below with the reason.
 */
final class PathMapperRefusalLogTest extends TestCase
{
    /**
     * Files whose mappers map local paths to remote ones only, by the file's path under `src/`.
     *
     * @var array<string, string>
     */
    private const array REMOTE_ONLY = [
        'Connections/Jellyfin/Notify/JellyfinFamilyNfoReader.php' => 'It asks which remote folders a local title folder is.',
        'Connections/Servarr/Services/LidarrFolderRescan.php' => 'It sends Lidarr the remote spelling of a local folder.',
        'Connections/Servarr/Updates/ServarrFolderRenameProcessor.php' => 'It sends the service the remote spelling of a renamed local folder.',
        'Connections/Servarr/Updates/ServarrProcessor.php' => 'It sends the service the remote spelling of a local folder.',
        'MediaServer/Notify/MediaServerNotifier.php' => 'It tells a media server which of its folders a local file is in.',
    ];

    /**
     * The mapper itself, and `ServarrTitlePath`, whose own `withRefusalLog()` replaces the
     * mapper it builds, so this test holds every `new ServarrTitlePath(` instead.
     */
    private const array BUILDERS = ['Config/Model/PathMapper.php', 'Connections/Servarr/Resolution/ServarrTitlePath.php'];

    public function testEveryMapperThatMapsARemotePathLogsWhatItRefuses(): void
    {
        $root = dirname(__DIR__, 4) . '/src';
        $silent = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (in_array($relative, self::BUILDERS, true) || isset(self::REMOTE_ONLY[$relative])) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach (['new PathMapper(', 'new ServarrTitlePath('] as $built) {
                $offset = 0;
                while (($at = strpos($source, $built, $offset)) !== false) {
                    $offset = $at + 1;
                    $end = strpos($source, ';', $at);
                    $statement = substr($source, $at, ($end === false ? strlen($source) : $end) - $at);
                    if (str_contains($statement, 'withRefusalLog(')
                        || preg_match('/^new PathMapper\([^;]*?\)\)->to(Remote|UniqueRemote|NormalizedRemote)Candidates\(|^new PathMapper\([^;]*?\)\)->toUniqueRemote\(/', $statement) === 1) {
                        continue;
                    }
                    $silent[] = $relative . ':' . (substr_count($source, "\n", 0, $at) + 1);
                }
            }
        }

        self::assertSame([], $silent, 'These mappers map a remote path without a refusal log, so a path they refuse leaves no log line. Give each withRefusalLog().');
    }

    public function testEveryRemoteOnlyFileStillBuildsAMapperAndMapsNoRemotePath(): void
    {
        $root = dirname(__DIR__, 4) . '/src/';
        foreach (array_keys(self::REMOTE_ONLY) as $relative) {
            $source = (string) file_get_contents($root . $relative);
            self::assertStringContainsString('new PathMapper(', $source, $relative . ' builds no mapper any more, so it leaves this list.');
            self::assertDoesNotMatchRegularExpression('/->(toLocal|toLocalCandidates)\(/', $source, $relative . ' maps a remote path, so its mapper needs a refusal log.');
        }
    }
}
