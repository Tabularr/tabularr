<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\RuntimeDatabase;
use App\Core\Utils\PathNormalizer;

/**
 * Holds a worktree's preview on the main checkout's data root to the schema steps develop has.
 *
 * A development machine's main checkout serves a copy of a real library, and every worktree's
 * preview serves the same data root. A worktree whose code holds a schema step develop does not
 * have would apply that step to the shared copy, write its backup into the shared root, and run
 * backup retention there, and every other checkout then meets a database it cannot read. So
 * `tools/preview-server.php` compares this worktree's steps with develop's before it starts and
 * refuses a worktree with a step develop lacks, or a copy newer than the worktree's code. When
 * it starts the preview, it names the steps it compared in {@see ENV_VAR}, as a fingerprint.
 *
 * The running app asks {@see refusal()} at every start, before anything opens the database. It
 * serves a copy at its own schema, and it brings an older copy up only while its steps are still
 * the ones the preview compared. A merge into the worktree while the preview runs changes them,
 * so the app then holds at a page that says why rather than apply steps nobody compared. No
 * package or installer sets the variable, so an installed app never asks.
 */
final readonly class SharedCopyGuard
{
    /** The fingerprint of the schema steps `tools/preview-server.php` compared with develop's. */
    public const string ENV_VAR = 'TABULARR_SHARED_COPY_STEPS';

    public function __construct(private DatabaseFileInspector $inspector) {}

    /**
     * Why this start must not open the database at `$mainPath`, or null when it may.
     *
     * It is null when {@see ENV_VAR} is not set, when both schemas match this code's, and when
     * the copy is older and this code's steps are the ones the preview compared with develop.
     */
    public function refusal(string $mainPath): ?string
    {
        $compared = trim((string) getenv(self::ENV_VAR));
        if ($compared === '') {
            return null;
        }

        $versions = $this->versions($mainPath);
        if (self::isNewer($versions)) {
            return self::newerCopyRefusal($mainPath, $versions);
        }
        if (self::matches($versions) || hash_equals($compared, self::fingerprint())) {
            return null;
        }

        return self::changedStepsRefusal($mainPath, $versions);
    }

    /**
     * The schema versions of the main database at `$mainPath` and of the runtime.db beside it,
     * read without leaving a file beside either. A version is null when the file is missing,
     * empty, or unreadable.
     *
     * @return array{main: ?int, runtime: ?int}
     */
    public function versions(string $mainPath): array
    {
        return [
            'main'    => $this->inspector->inspectWithoutTrace($mainPath)->schemaVersion,
            'runtime' => $this->inspector->inspectWithoutTrace(dirname($mainPath) . '/' . RuntimeDatabase::DB_FILE_NAME)->schemaVersion,
        ];
    }

    /**
     * Whether either schema is newer than this code's.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public static function isNewer(array $versions): bool
    {
        return ($versions['main'] ?? 0) > SchemaMigrator::SCHEMA_VERSION
            || ($versions['runtime'] ?? 0) > RuntimeSchemaMigrator::SCHEMA_VERSION;
    }

    /**
     * Whether both schemas are this code's, so the start changes no schema.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public static function matches(array $versions): bool
    {
        return $versions['main'] === SchemaMigrator::SCHEMA_VERSION
            && $versions['runtime'] === RuntimeSchemaMigrator::SCHEMA_VERSION;
    }

    /**
     * Every schema step of this code, main and runtime, by its class name, with the file that
     * holds it.
     *
     * @return array<string, string>
     */
    public static function stepFiles(): array
    {
        $files = [];
        foreach ([...SchemaMigrator::migrationSteps(), ...RuntimeSchemaMigrator::migrationSteps()] as $step) {
            $files[$step::class] = (string) (new \ReflectionClass($step))->getFileName();
        }

        return $files;
    }

    /**
     * One hash of every schema step's class name, target version, and file, so two trees give
     * the same fingerprint only when they hold the same steps.
     */
    public static function fingerprint(): string
    {
        $context = hash_init('sha256');
        foreach ([...SchemaMigrator::migrationSteps(), ...RuntimeSchemaMigrator::migrationSteps()] as $step) {
            $file = (string) (new \ReflectionClass($step))->getFileName();
            hash_update($context, $step::class . "\0" . $step->targetVersion() . "\0" . (string) hash_file('sha256', $file) . "\n");
        }

        return hash_final($context);
    }

    /**
     * The refusal for a copy newer than this code.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public static function newerCopyRefusal(string $mainPath, array $versions): string
    {
        return sprintf(
            'The shared database copy %s is at %s, which is newer than this worktree\'s code, at %s. '
            . 'A preview from a worktree never opens a copy newer than its code on the main checkout\'s data root, '
            . 'so it does not start. Merge develop into this worktree, or %s',
            PathNormalizer::forDisplay($mainPath),
            self::describe($versions['main'], $versions['runtime']),
            self::describe(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION),
            self::wayOn(),
        );
    }

    /**
     * The refusal for a worktree with schema steps develop does not have, named by class.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     * @param list<string> $steps
     */
    public static function unlandedStepsRefusal(string $mainPath, array $versions, array $steps, string $trunk): string
    {
        $names = array_map(static fn(string $step): string => substr((string) strrchr('\\' . $step, '\\'), 1), $steps);

        return sprintf(
            'This worktree\'s code, at %s, has schema steps that %s does not have, or has in another form: %s. '
            . 'The shared database copy %s is at %s, and a preview from this worktree on the main checkout\'s data root '
            . 'could apply those steps to it, so it does not start. Only steps %s has may update that copy. %s',
            self::describe(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION),
            $trunk,
            implode(', ', $names),
            PathNormalizer::forDisplay($mainPath),
            self::describe($versions['main'], $versions['runtime']),
            $trunk,
            ucfirst(self::wayOn()),
        );
    }

    /**
     * The refusal for an older copy after this code's steps changed while the preview ran.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public static function changedStepsRefusal(string $mainPath, array $versions): string
    {
        return sprintf(
            'This worktree\'s schema steps changed after its preview started, so the preview cannot tell whether develop '
            . 'has them, and it does not update the shared database copy %s from %s to %s. Restart the preview, which '
            . 'compares the steps with develop again, or %s',
            PathNormalizer::forDisplay($mainPath),
            self::describe($versions['main'], $versions['runtime']),
            self::describe(SchemaMigrator::SCHEMA_VERSION, RuntimeSchemaMigrator::SCHEMA_VERSION),
            self::wayOn(),
        );
    }

    /** A main and a runtime schema version, as the refusals write them. */
    private static function describe(?int $main, ?int $runtime): string
    {
        return sprintf(
            'schema %s and runtime schema %s',
            $main === null ? 'that could not be read' : 'v' . $main,
            $runtime === null ? 'that could not be read' : 'v' . $runtime,
        );
    }

    /** The one way to try this code anyway, which ends each refusal. */
    private static function wayOn(): string
    {
        return 'start the preview on a private data root that holds its own copy of the database, with '
            . '--data-root=<folder> before the -- of its launch configuration and TABULARR_DB_PATH set to the copy\'s tabularr.db, '
            . 'as docs/RUNNING_LOCALLY.md "A worktree preview on the shared copy" describes.';
    }
}
