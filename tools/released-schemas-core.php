<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\ConfigSchema;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;

/**
 * The record of every release's schemas and migration steps, in `tools/released-schemas.json`.
 *
 * `php tools/released-schemas.php` writes it and `ReleasedSchemasTest` holds the code to it.
 * docs/VERSIONING.md "What decides a version number" and "Release procedure" have the rules.
 *
 * @phpstan-type Release array{version: string, main: int, runtime: int, config: int, steps: array<string, string>}
 * @phpstan-type Code array{main: int, runtime: int, config: int, mainFloor: int, runtimeFloor: int, steps: array<string, string>}
 */
final class ReleasedSchemas
{
    public const string PATH = __DIR__ . '/released-schemas.json';

    /** Dated headings from before the first public release, which have no record. */
    public const array BEFORE_THE_RECORD = [];

    private const array SCHEMAS = ['main', 'runtime', 'config'];

    /** The folder of each database's migration steps, and of the changes of a preset's shape. */
    private const array STEP_FOLDERS = ['main' => 'Steps', 'runtime' => 'RuntimeSteps', 'shapes' => 'PresetShapes'];

    private function __construct() {}

    /**
     * Reads the record, newest release last.
     *
     * @return list<Release>
     */
    public static function read(string $path = self::PATH): array
    {
        $json = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        $rows = is_array($json) && is_array($json['releases'] ?? null) ? $json['releases'] : throw new RuntimeException($path . ' holds no "releases" list.');

        $releases = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['version'] ?? null) || !is_int($row['main'] ?? null)
                || !is_int($row['runtime'] ?? null) || !is_int($row['config'] ?? null) || !is_array($row['steps'] ?? null)) {
                throw new RuntimeException($path . ' holds a release without a version, its three schemas, and its steps.');
            }
            $steps = [];
            foreach ($row['steps'] as $step => $hash) {
                if (!is_string($hash)) {
                    throw new RuntimeException($path . ' holds a step without a hash, in ' . $row['version'] . '.');
                }
                $steps[(string) $step] = $hash;
            }
            $releases[] = ['version' => $row['version'], 'main' => $row['main'], 'runtime' => $row['runtime'], 'config' => $row['config'], 'steps' => $steps];
        }

        return $releases;
    }

    /**
     * Writes the record.
     *
     * @param list<Release> $releases
     */
    public static function write(array $releases, string $path = self::PATH): void
    {
        $json = json_encode(['releases' => $releases], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('Could not write ' . $path . '.');
        }
    }

    /**
     * The schemas, the floors, and the step hashes of the code as it is.
     *
     * @return Code
     */
    public static function code(): array
    {
        return [
            'main'         => SchemaMigrator::SCHEMA_VERSION,
            'runtime'      => RuntimeSchemaMigrator::SCHEMA_VERSION,
            'config'       => ConfigSchema::VERSION,
            'mainFloor'    => SchemaMigrator::MIN_SUPPORTED_VERSION,
            'runtimeFloor' => RuntimeSchemaMigrator::MIN_SUPPORTED_VERSION,
            'steps'        => self::stepHashes(dirname(__DIR__) . '/src/Core/Database/Migration'),
        ];
    }

    /**
     * A hash of each step class below a folder, by its path there without `.php`.
     *
     * @return array<string, string>
     */
    public static function stepHashes(string $folder): array
    {
        $hashes = [];
        foreach (self::STEP_FOLDERS as $steps) {
            $files = glob($folder . '/' . $steps . '/*.php');
            foreach (is_array($files) ? $files : [] as $file) {
                $hashes[$steps . '/' . basename($file, '.php')] = self::hash((string) file_get_contents($file));
            }
        }
        ksort($hashes, SORT_NATURAL);

        return $hashes;
    }

    /**
     * A hash of what a step does. Comments, whitespace, and the imports above the class are left
     * out, so a prose sweep, a style fix, or a moved class changes no hash.
     */
    public static function hash(string $source): string
    {
        $code = '';
        $depth = 0;
        $import = false;
        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->isIgnorable()) {
                continue;
            }
            if ($depth === 0 && $token->is(T_USE)) {
                $import = true;
            }
            if (!$import) {
                $code .= $token->text . "\n";
            }
            if ($import && $token->text === ';') {
                $import = false;
            }
            $depth += $import ? 0 : match (true) {
                $token->text === '{', $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                $token->text === '}' => -1,
                default => 0,
            };
        }

        return substr(hash('sha256', $code), 0, 16);
    }

    /**
     * Records the release the code is, in place of an earlier record of the same version.
     *
     * A release records the steps no earlier release holds.
     *
     * @param list<Release> $releases
     * @param Code $code
     * @return list<Release>
     */
    public static function record(array $releases, string $version, array $code): array
    {
        $earlier = array_values(array_filter($releases, static fn(array $release): bool => $release['version'] !== $version));
        $known = self::knownSteps($earlier);

        return [...$earlier, [
            'version' => $version,
            'main'    => $code['main'],
            'runtime' => $code['runtime'],
            'config'  => $code['config'],
            'steps'   => array_diff_key($code['steps'], $known),
        ]];
    }

    /**
     * What breaks the rules of docs/VERSIONING.md, one line each.
     *
     * @param list<Release> $releases
     * @param array<string, string> $headings The dated versions of `CHANGELOG.md`, newest first, with their dates.
     * @param Code $code
     * @param array<string, string> $before The dated headings that need no record, with their dates.
     * @return list<string>
     */
    public static function problems(array $releases, array $headings, array $code, array $before = self::BEFORE_THE_RECORD): array
    {
        return [
            ...self::headingProblems($releases, $headings, $before),
            ...self::schemaProblems($releases, $code),
            ...self::stepProblems($releases, $code),
        ];
    }

    /**
     * Why the code is not the release the record's last row describes.
     *
     * @param list<Release> $releases
     * @param Code $code
     * @return list<string>
     */
    public static function releaseProblems(array $releases, string $version, array $code): array
    {
        $last = $releases === [] ? null : $releases[count($releases) - 1];
        if ($last === null || $last['version'] !== $version) {
            return ['The record\'s last release is ' . ($last['version'] ?? 'none') . ' and the code is ' . $version . '.'];
        }

        $problems = [];
        foreach (self::SCHEMAS as $schema) {
            if ($last[$schema] !== $code[$schema]) {
                $problems[] = sprintf('The record of %s has %s schema %d and the code has %d.', $version, $schema, $last[$schema], $code[$schema]);
            }
        }
        $unrecorded = array_keys(array_diff_key($code['steps'], self::knownSteps($releases)));

        return $unrecorded === [] ? $problems : [...$problems, 'These steps are not recorded: ' . implode(', ', $unrecorded) . '.'];
    }

    /**
     * @param list<Release> $releases
     * @param array<string, string> $headings
     * @param array<string, string> $before
     * @return list<string>
     */
    private static function headingProblems(array $releases, array $headings, array $before): array
    {
        $problems = [];
        $recorded = array_column($releases, 'version');
        foreach ($headings as $version => $date) {
            if (!in_array($version, $recorded, true) && ($before[$version] ?? null) !== $date) {
                $problems[] = sprintf('CHANGELOG.md has a release %s of %s with no record. Run php tools/released-schemas.php --write.', $version, $date);
            }
        }
        foreach ($recorded as $version) {
            if (!isset($headings[$version])) {
                $problems[] = sprintf('The record has a release %s that CHANGELOG.md has no dated heading for.', $version);
            }
        }
        foreach ($before as $version => $date) {
            if (($headings[$version] ?? null) !== $date) {
                $problems[] = sprintf('CHANGELOG.md no longer has %s of %s, so BEFORE_THE_RECORD loses it.', $version, $date);
            }
        }
        if (count($recorded) !== count(array_unique($recorded))) {
            $problems[] = 'The record holds a version twice.';
        }

        return $problems;
    }

    /**
     * @param list<Release> $releases
     * @param Code $code
     * @return list<string>
     */
    private static function schemaProblems(array $releases, array $code): array
    {
        $problems = [];
        $previous = null;
        foreach ($releases as $release) {
            foreach (self::SCHEMAS as $schema) {
                if ($previous !== null && $release[$schema] !== $previous[$schema] && self::minor($release['version']) === self::minor($previous['version'])) {
                    $problems[] = sprintf(
                        '%s is a PATCH after %s and moves the %s schema from %d to %d. A PATCH changes no schema.',
                        $release['version'],
                        $previous['version'],
                        $schema,
                        $previous[$schema],
                        $release[$schema],
                    );
                }
                if ($previous !== null && $release[$schema] < $previous[$schema]) {
                    $problems[] = sprintf('%s has a lower %s schema than %s.', $release['version'], $schema, $previous['version']);
                }
            }
            $previous = $release;
        }
        foreach (self::SCHEMAS as $schema) {
            if ($previous !== null && $code[$schema] < $previous[$schema]) {
                $problems[] = sprintf('The code has %s schema %d, below %s\'s %d.', $schema, $code[$schema], $previous['version'], $previous[$schema]);
            }
        }

        $first = $releases[0] ?? null;
        foreach (['main' => $code['mainFloor'], 'runtime' => $code['runtimeFloor']] as $schema => $floor) {
            if ($first !== null && $floor > $first[$schema]) {
                $problems[] = sprintf('The %s floor %d is above %s\'s schema %d, so that release can no longer update.', $schema, $floor, $first['version'], $first[$schema]);
            }
        }

        return $problems;
    }

    /**
     * @param list<Release> $releases
     * @param Code $code
     * @return list<string>
     */
    private static function stepProblems(array $releases, array $code): array
    {
        $problems = [];
        foreach ($releases as $release) {
            foreach ($release['steps'] as $step => $hash) {
                $now = $code['steps'][$step] ?? null;
                if ($now === null && self::isBelowTheFloor($step, $code)) {
                    continue;
                }
                if ($now === null) {
                    $problems[] = sprintf('%s shipped in %s and is gone. A step a public version needs is never deleted.', $step, $release['version']);
                } elseif ($now !== $hash) {
                    $problems[] = sprintf('%s shipped in %s and has changed. Repair it with a new step.', $step, $release['version']);
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<Release> $releases
     * @return array<string, string>
     */
    private static function knownSteps(array $releases): array
    {
        return array_merge([], ...array_column($releases, 'steps'));
    }

    /**
     * Whether no database the code accepts needs a step, because the floor is at or above its version.
     * A preset file can be of any age, so a change of a preset's shape is never below the floor.
     *
     * @param Code $code
     */
    private static function isBelowTheFloor(string $step, array $code): bool
    {
        if (str_starts_with($step, self::STEP_FOLDERS['shapes'] . '/')) {
            return false;
        }
        $floor = str_starts_with($step, self::STEP_FOLDERS['runtime'] . '/') ? $code['runtimeFloor'] : $code['mainFloor'];

        return preg_match('~/[VR](\d+)~', $step, $match) === 1 && (int) $match[1] <= $floor;
    }

    /** The major and minor numbers of a version, such as `0.2`. */
    private static function minor(string $version): string
    {
        return implode('.', array_slice(explode('.', $version), 0, 2));
    }
}
