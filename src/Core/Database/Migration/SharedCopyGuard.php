<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\RuntimeDatabase;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;

/**
 * Holds a worktree's code on the main checkout's data root to the schema steps develop has.
 *
 * A development machine's main checkout serves a copy of a real library, and every worktree's
 * preview, and every script a session runs with `TABULARR_DATA_DIR` at that root, opens the same
 * copy. A worktree whose code holds a schema step develop does not have would apply that step to
 * the copy, write its backup into the shared root, and run backup retention there, and every
 * other checkout then meets a database it cannot read.
 *
 * So the shared root and the copy say so themselves. A {@see MARKER_FILE_NAME} names the one
 * checkout whose code owns the copy, the main checkout, and `tools/preview-server.php` writes it
 * into the main checkout's data root and into the folder of its database copy. Another data root
 * whose config.json names that folder in `db_dir` opens the same copy, so the marker in the folder
 * of the database a start opens holds the start as the one in its data root does. Every start that
 * meets a marker, web or command line, asks {@see refusal()} before anything opens the database,
 * and code from any other git checkout opens the copy at its own schema, brings an older copy up
 * only when every one of its steps is develop's, and never opens a copy newer than its code. Such
 * a start on a data root with no marker of its own, which names another root's copy, imports
 * nothing of its own into the copy and starts no background runner, as {@see OtherRootsCopy} tells
 * them. A data root and a database folder without the marker,
 * which are every install's, are never held, and neither is a program folder that is not a git
 * checkout, such as an installed app's that shares a root.
 */
final readonly class SharedCopyGuard
{
    /** The file in a data root, and in a database folder, that names the checkout whose code owns the database copy. */
    public const string MARKER_FILE_NAME = 'shared-copy.json';

    /** The key of {@see MARKER_FILE_NAME} that holds that checkout's folder. */
    private const string MARKER_KEY = 'reference_checkout';

    public function __construct(private DatabaseFileInspector $inspector, private TrunkSchemaSteps $trunk) {}

    /**
     * The checkout a start on `$dataRoot` that opens the database at `$databasePath` is held to: the
     * one the marker in the database's folder names, or else the one the data root's marker names,
     * or null when neither folder has a readable marker.
     */
    public static function referenceCheckout(string $dataRoot, string $databasePath): ?string
    {
        return self::markerIn(dirname($databasePath)) ?? self::markerIn($dataRoot);
    }

    /** The checkout the marker in `$folder` names, or null when the folder has no readable marker. */
    public static function markerIn(string $folder): ?string
    {
        $path = self::markerPath($folder);
        if (!is_file($path)) {
            return null;
        }
        $document = Json::decodeValue(Json::withoutBom((string) @file_get_contents($path)), $jsonError);
        $checkout = is_array($document) ? ($document[self::MARKER_KEY] ?? null) : null;

        return is_string($checkout) && trim($checkout) !== '' ? trim($checkout) : null;
    }

    /** Writes the marker that names `$checkout` into `$folder`, a data root or a database folder, and says whether it is there. */
    public static function writeMarker(string $folder, string $checkout): bool
    {
        $json = Json::encodeValue([self::MARKER_KEY => PathNormalizer::normalize($checkout)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return is_string($json) && file_put_contents(self::markerPath($folder), $json . "\n") !== false;
    }

    /**
     * Whether a start on `$dataRoot` that opens the database at `$databasePath` opens another data
     * root's shared copy: the database's folder holds the marker and the data root holds none. The
     * main checkout's data root holds the marker as the copy's folder does, and an install holds it
     * nowhere, so neither is such a start, whatever code runs.
     */
    public static function namesAnotherRootsCopy(string $dataRoot, string $databasePath): bool
    {
        return self::markerIn(dirname($databasePath)) !== null && self::markerIn($dataRoot) === null;
    }

    /**
     * Whether the code in `$codeRoot` is held on `$dataRoot` when it opens the database at
     * `$databasePath`: the marker {@see referenceCheckout()} reads names another checkout, and
     * `$codeRoot` is a git checkout.
     */
    public static function holds(string $dataRoot, string $codeRoot, string $databasePath): bool
    {
        $reference = self::referenceCheckout($dataRoot, $databasePath);

        return $reference !== null
            && !PathNormalizer::equalsOnDisk($reference, $codeRoot)
            && file_exists(rtrim($codeRoot, '/\\') . '/.git');
    }

    /**
     * Why the code in `$codeRoot` must not open the database at `$mainPath` on `$dataRoot`, or
     * null when it may. `$ownPath` is the root's own copy, which `$mainPath` differs from when
     * `TABULARR_DB_PATH` names another database.
     */
    public function refusal(string $dataRoot, string $codeRoot, string $mainPath, string $ownPath): ?string
    {
        return self::holds($dataRoot, $codeRoot, $mainPath)
            ? $this->refusalFor($dataRoot, $codeRoot, $mainPath, $ownPath, $this->versions($mainPath))
            : null;
    }

    /**
     * The watch a started worker asks at each request, or null when neither `$dataRoot` nor the
     * folder of the database at `$mainPath` holds a marker, so an install never pays for one. The checkout the marker names gets a watch too, which only
     * reads the copy's schemas, so its worker brings up an older copy a person swaps in.
     */
    public function watch(string $dataRoot, string $codeRoot, string $mainPath, string $ownPath): ?SharedCopyWatch
    {
        return self::referenceCheckout($dataRoot, $mainPath) !== null
            ? new SharedCopyWatch($dataRoot, $codeRoot, $mainPath, $ownPath, self::holds($dataRoot, $codeRoot, $mainPath))
            : null;
    }

    /**
     * The rule for held code, given the schemas the copy is at. A copy newer than the code is
     * refused, a copy at the code's schema is served, another database at another schema is
     * refused, and an older copy is brought up only when the trunk has every step of the code. A
     * database in a folder that holds the marker is the copy itself, whichever root's database it
     * is, so only a database outside such a folder is another database.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public function refusalFor(string $dataRoot, string $codeRoot, string $mainPath, string $ownPath, array $versions): ?string
    {
        if (self::isNewer($versions)) {
            return self::newerCopyRefusal($mainPath, $versions);
        }
        if (self::matches($versions)) {
            return null;
        }
        if (!PathNormalizer::equalsOnDisk($mainPath, $ownPath) && self::markerIn(dirname($mainPath)) === null) {
            return self::otherDatabaseRefusal($mainPath, $dataRoot);
        }

        $compared = $this->trunk->compare($codeRoot, self::stepFiles(), HostPlatform::current()->isWindows());
        if (is_string($compared)) {
            return $compared . ' ' . ucfirst(self::wayOn());
        }

        return $compared['lacking'] === [] ? null : self::unlandedStepsRefusal($mainPath, $versions, $compared['lacking'], $compared['trunk']);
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
     * The refusal for a copy newer than this code.
     *
     * @param array{main: ?int, runtime: ?int} $versions
     */
    public static function newerCopyRefusal(string $mainPath, array $versions): string
    {
        return sprintf(
            'The shared database copy %s is at %s, which is newer than this worktree\'s code, at %s. '
            . 'A worktree never opens a copy newer than its code, whichever data root names the copy, '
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
            . 'The shared database copy %s is at %s, and this worktree '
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
     * The refusal for a worktree on the main checkout's data root whose `TABULARR_DB_PATH` names
     * another database at another schema. Updating that database there writes its backup into
     * the main checkout's data root and runs backup retention there from the rows the database
     * holds, which a copy of the shared database shares with it.
     */
    public static function otherDatabaseRefusal(string $databasePath, string $dataRoot): string
    {
        return sprintf(
            "TABULARR_DB_PATH names %s, which is not the database copy of the main checkout's data root, %s, and its schema "
            . "is not this worktree's. Updating it there would write its backup into that data root and remove backups there "
            . 'by the rows it holds, so this worktree does not start. %s',
            PathNormalizer::forDisplay($databasePath),
            PathNormalizer::forDisplay($dataRoot),
            ucfirst(self::wayOn()),
        );
    }

    /** The marker's path in `$folder`. */
    private static function markerPath(string $folder): string
    {
        return rtrim($folder, '/\\') . '/' . self::MARKER_FILE_NAME;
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
        return 'use a private data root that holds its own copy of the database, with --data-root=<folder> before '
            . 'the -- of a preview\'s launch configuration, or with TABULARR_DATA_DIR set to that folder for a script, '
            . 'as docs/RUNNING_LOCALLY.md "A worktree on the shared copy" describes.';
    }
}
