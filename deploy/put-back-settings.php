<?php

declare(strict_types=1);

/*
 * Puts back the config.json from before an update when an older Tabularr package replaces a newer
 * one, which the newer package's own removal script runs as the service account.
 *
 * An update that changed the settings file's schema keeps a copy of config.json beside the backup
 * it makes before its first database step, as `pre_update_…config.json` in the backup folder. An
 * older version stops at a config.json whose schema is newer than it reads, so going back to it
 * stopped in its package script until a person put that copy back by hand. This script does that
 * step when it is needed: it reads the schema the program now in the program folder reads from its
 * ConfigSchema.php, and when config.json is newer than that, it sets config.json aside under the
 * dated `.set-aside-` name Settings, Backups lists, and puts the newest kept copy that the older
 * version reads in its place. Nothing is deleted, and nothing changes when no such copy is kept.
 *
 * It stands alone, without the app's classes, because it runs while the newer program is replaced
 * by the older one. deploy/debian/prerm copies it out of the program folder before the older files
 * are unpacked, and deploy/debian/postrm and deploy/rpm/tabularr.spec run it once the older
 * program is in place. docs/PACKAGING.md "Going back to an older package" describes the order of
 * each package manager.
 */
final class TabularrSettingsPutBack
{
    /** The exit code of a run that put the copy back, so the .rpm knows to start the service the older %post could not set up. */
    public const int PUT_BACK = 3;

    private const string BACKUP_PATTERN = '/^pre_update_.+_(\d{8})_(\d{6})\.config\.json$/D';

    /** @var Closure(): int */
    private Closure $clock;

    /** @param (Closure(): int)|null $clock The time now, as a Unix timestamp. */
    public function __construct(
        private readonly string $dataRoot,
        private readonly string $program,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function run(): int
    {
        $config = $this->dataRoot . '/config.json';
        $schema = self::schemaOf($config);
        $reads = $this->schemaTheProgramReads();
        if ($schema === null || $reads === null || $schema <= $reads) {
            return 0;
        }

        $folder = $this->backupFolder($config);
        $copy = self::newestCopy($folder, $reads);
        if ($copy === null) {
            self::say("config.json uses settings schema v{$schema}, which this older version cannot read, and no copy of config.json from before the update that it can read is in {$folder}, so config.json was left as it is.");

            return 0;
        }

        $aside = $this->freeSetAsideName($config);
        if (!@rename($config, $aside)) {
            self::say("config.json could not be set aside as {$aside}, so it was left as it is.");

            return 1;
        }
        if (!@copy($copy, $config . '.new') || !@rename($config . '.new', $config)) {
            @rename($aside, $config);
            self::say("The copy of config.json from before the update, {$copy}, could not be put back, so config.json was left as it is.");

            return 1;
        }
        @chmod($config, 0o640);
        self::say('config.json was written by a newer version of Tabularr, which this one cannot read, so it was set aside as '
            . basename($aside) . ', and the copy from before the update, ' . basename($copy) . ', was put back.');

        return self::PUT_BACK;
    }

    /** The settings schema a config.json says it uses, or null when it cannot be read. */
    private static function schemaOf(string $file): ?int
    {
        $document = is_file($file) && !is_link($file) ? json_decode((string) @file_get_contents($file, length: 4_194_304), true, 64) : null;
        $schema = is_array($document) ? $document['schema_version'] ?? null : null;

        return is_int($schema) ? $schema : (is_string($schema) && ctype_digit($schema) ? (int) $schema : null);
    }

    /** The newest settings schema the program in the program folder reads, or null when it does not say. */
    private function schemaTheProgramReads(): ?int
    {
        $source = (string) @file_get_contents($this->program . '/src/Config/ConfigSchema.php');

        return preg_match('/const int VERSION = (\d+);/', $source, $match) === 1 ? (int) $match[1] : null;
    }

    /** The backup folder config.json names, or the data root's own. */
    private function backupFolder(string $config): string
    {
        $document = json_decode((string) @file_get_contents($config, length: 4_194_304), true, 64);
        $global = is_array($document) && is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $named = is_string($global['db_backup_dir'] ?? null) ? trim($global['db_backup_dir']) : '';

        return rtrim($named !== '' ? $named : $this->dataRoot . '/backups', '/');
    }

    /** The newest copy an update kept whose schema the older version reads, by the time in its name. */
    private static function newestCopy(string $folder, int $reads): ?string
    {
        $newest = null;
        $newestAt = '';
        foreach (@scandir($folder) ?: [] as $name) {
            $path = $folder . '/' . $name;
            if (preg_match(self::BACKUP_PATTERN, $name, $match) !== 1 || is_link($path)) {
                continue;
            }
            $schema = self::schemaOf($path);
            $at = $match[1] . $match[2];
            if ($schema !== null && $schema <= $reads && strcmp($at, $newestAt) > 0) {
                [$newest, $newestAt] = [$path, $at];
            }
        }

        return $newest;
    }

    /** The dated name Tabularr sets a file aside under, numbered when it is taken, so nothing set aside is replaced. */
    private function freeSetAsideName(string $file): string
    {
        $stamp = $file . '.set-aside-' . gmdate('Ymd-His', ($this->clock)());
        $name = $stamp;
        for ($n = 2; file_exists($name); $n++) {
            $name = $stamp . '-' . $n;
        }

        return $name;
    }

    private static function say(string $line): void
    {
        echo '[tabularr] ' . $line . "\n";
    }
}

if ((get_included_files()[0] ?? '') === __FILE__) {
    $root = getenv('TABULARR_DATA_DIR');
    exit(new TabularrSettingsPutBack(is_string($root) && $root !== '' ? $root : '/var/lib/tabularr', $argv[1] ?? '/opt/tabularr')->run());
}
