<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * No file Tabularr ships sets `skip_update_backup`, the config.json key that makes an update skip
 * the backup it takes before its first schema step on a data root of throwaway data.
 *
 * The key counts only while `development_mode` is on too, so a person's install that turned on
 * development mode by hand still backs up unless a person also set the key. A template, an
 * installer, a package script, or the Docker image that wrote it would turn that second guard
 * off for every install of that shape, so this test reads every file those are built from: the
 * whole of `deploy/` and `desktop/`, `bin/`, `web/`, `examples/`, `presets/`, the Caddyfile
 * template, and `src/`, where only the code that declares, reads, and explains the key, and the
 * development tools' scratch roots, may name it.
 */
final class ShippedFilesSkipNoUpdateBackupTest extends TestCase
{
    private const string KEY = 'skip_update_backup';

    /** The tracked files Tabularr's packages, installers, and image are built from. */
    private const array SHIPPED = ['deploy', 'desktop', 'bin', 'web', 'src', 'examples', 'presets', 'Caddyfile.template'];

    /**
     * The files under {@see SHIPPED} that may name the key: its registry row, its one reader, the
     * migration page that says no backup was made, the settings bundle that never carries it, and
     * the scratch roots the development tools make under the system temp, which no install ever
     * writes. The template a new install's config.json starts from names it too, and only off,
     * which {@see testTheTemplateTurnsItOff()} reads.
     */
    private const array MAY_NAME_IT = [
        'src/Config/SettingsRegistry.php',
        'src/Backup/PreUpdateBackup.php',
        'src/Backup/SettingsBundle/MachineBundleSection.php',
        'src/Web/Views/pages/migration.php',
        'src/Config/ScratchDataRoot.php',
        self::TEMPLATE,
    ];

    private const string TEMPLATE = 'src/Config/.config.json.template';

    public function testNoShippedFileSetsTheKey(): void
    {
        $root = dirname(__DIR__, 3);
        $files = $this->trackedFiles($root);
        self::assertGreaterThan(1_000, count($files), 'git listed the shipped files');

        $naming = [];
        foreach ($files as $file) {
            $path = $root . '/' . $file;
            if (in_array($file, self::MAY_NAME_IT, true) || !is_file($path) || filesize($path) > 4_000_000) {
                continue;
            }
            $content = file_get_contents($path);
            if (is_string($content) && str_contains($content, self::KEY)) {
                $naming[] = $file;
            }
        }

        self::assertSame([], $naming, 'A shipped file names ' . self::KEY . ', which only a data root of throwaway data sets.');
    }

    public function testTheTemplateTurnsItOff(): void
    {
        $template = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/' . self::TEMPLATE), true);

        self::assertIsArray($template);
        self::assertIsArray($template['global_config'] ?? null);
        self::assertFalse($template['global_config'][self::KEY] ?? null);
    }

    /** The guard reads what it allows, so an entry that no longer names the key is dropped. */
    public function testEveryAllowedFileStillNamesTheKey(): void
    {
        foreach (self::MAY_NAME_IT as $file) {
            $content = file_get_contents(dirname(__DIR__, 3) . '/' . $file);
            self::assertIsString($content, $file);
            self::assertStringContainsString(self::KEY, $content, $file);
        }
    }

    /** @return list<string> */
    private function trackedFiles(string $root): array
    {
        $command = ['git', '-C', $root, 'ls-files', '-z', '--', ...self::SHIPPED];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process, 'git runs');
        $listing = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'git lists the tracked files');
        self::assertIsString($listing);

        return array_values(array_filter(explode("\0", $listing), static fn(string $file): bool => $file !== ''));
    }
}
