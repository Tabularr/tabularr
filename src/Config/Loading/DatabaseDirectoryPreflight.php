<?php

declare(strict_types=1);

namespace App\Config\Loading;

use App\Config\AppDataRoot;
use App\Core\Database\MainDatabase;
use App\Core\Diagnostics\FilesystemTypeReader;
use App\Core\Files\ProcessOwner;
use App\Core\Files\TempDirectoryNames;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * Refuses a database directory on a network filesystem before anything opens SQLite.
 *
 * docs/PACKAGING.md "Keep the databases on local storage" states the rule. Measured on a fresh
 * clone with the data root on an SMB share, the app provisions the whole tree, creates a
 * 0-byte `tabularr.db`, and then never serves. The container reports
 * `health=starting` forever and the `logs/` directory it just created stays empty. The
 * mechanism is that `PRAGMA journal_mode=WAL` fails with `(5) database is locked` on CIFS
 * and falls back to `delete`, after which `CREATE TABLE` fails the same way, while
 * `flock()` succeeds so every lock the app takes looks fine.
 *
 * There is no error message anywhere in that picture. That is why this check is a boot-time
 * refusal rather than a runtime failure. A runtime failure needs somewhere to be written,
 * and the measured symptom is that nowhere exists yet.
 *
 * CIFS refuses and NFS only warns. The hang was measured on SMB. NFS was not measured, and
 * a correctly-locked NFS mount, with `nolock` absent and `rpc.statd` running, is a
 * configuration SQLite documents as workable. Condemning it on SMB's evidence would be
 * overreach, so NFS boots with a loud line and a row on Settings, Status naming the risk.
 * If NFS is ever measured to hang the same way, moving it is a one-line change to
 * {@see self::REFUSED_FILESYSTEMS}.
 *
 * An NFS export that squashes every client to one uid also only warns, and provisioning names
 * the uids and the export option that fixes it. SQLite was measured working on such an
 * export, and what failed was PHP refusing session files another uid owns. The app now keeps
 * its sessions in the system temp directory there and says so on Settings, Status, so a
 * refusal would stop an install that works.
 *
 * Windows gets the same refusal. A Linux-only gate, with a `/proc`-based type reader and
 * no Windows equivalent, gives a `db_dir` on a UNC path a bare HTTP 500, with nothing
 * created on the share and no message naming a network filesystem, where the same
 * configuration on Linux is refused at boot with a message naming the fix. A bare 500 for
 * a known corruption class is the shape this exists to prevent, so the reader answers on
 * Windows too, recognizing UNC by prefix and a mapped drive through `GetDriveTypeW`. A
 * network location reports `smb`, which lands in the refused list below and prints the
 * same message the Linux preflight prints.
 *
 * It checks the databases directory alone. Media on a share is the supported arrangement,
 * because that is what a NAS is for, and the log, temp and transcode directories are
 * ordinary files a network filesystem handles correctly. The rule is this narrow: `db_dir`
 * stays local and everything else may be wherever the operator wants it.
 *
 * It also refuses a database directory that holds the database under its old file name
 * alone, which would otherwise boot on a new, empty database. See {@see renamedDatabase()}.
 *
 * It is dependency-free and extension-free on purpose, because it runs from
 * `bin/provision.php` on a bare bundle, before any php.ini exists and before the DI
 * container does.
 */
final class DatabaseDirectoryPreflight
{
    /**
     * Filesystem types that cannot carry a SQLite database, keyed by the name the reader
     * surfaces. `smb3` and `smbfs` are the same protocol under the names older and newer
     * mount helpers use for it. Plain `smb` is what
     * {@see \App\Core\Diagnostics\FilesystemTypeReader} reports for a Windows UNC path, or for
     * a drive `GetDriveTypeW` calls DRIVE_REMOTE, neither of which has a mount-line name of
     * its own.
     *
     * @var list<string>
     */
    private const array REFUSED_FILESYSTEMS = ['cifs', 'smb3', 'smbfs', 'smb'];

    /**
     * {@see \App\Core\Diagnostics\FilesystemTypeReader}'s answer for a Windows drive letter
     * that does not exist in the asking process's logon session. It is refused as the
     * network types are, with its own message, because the fix is different.
     */
    private const string UNMAPPED_DRIVE = 'unmapped';

    /** The main database's file name before the rename, which the app only looks for. */
    public const string RENAMED_DATABASE_FILE = 'media_library.db';

    /**
     * Types that boot but are worth saying out loud.
     *
     * @var list<string>
     */
    private const array WARNED_FILESYSTEMS = ['nfs', 'nfs3', 'nfs4'];

    public function __construct(
        private readonly FilesystemTypeReader $filesystemTypeReader = new FilesystemTypeReader(),
    ) {}

    /**
     * What is wrong with `$databaseDirectory`, or null when there is nothing to say, which
     * includes every platform where the filesystem type cannot be read at all.
     *
     * Saying nothing about an unreadable answer is deliberate. This check converts one
     * specific hang that reports nothing into one clear line. A check that guessed would
     * trade that hang for a refusal to boot on a machine it could not identify, which is
     * worse than the problem.
     */
    public function inspect(string $databaseDirectory): ?DatabaseDirectoryFinding
    {
        if ($databaseDirectory === '') {
            return null;
        }

        $type = $this->filesystemTypeReader->forPath($databaseDirectory);
        if ($type === null) {
            return null;
        }

        if ($type === self::UNMAPPED_DRIVE) {
            return new DatabaseDirectoryFinding(
                refuses: true,
                filesystemType: $type,
                directory: $databaseDirectory,
                message: $this->unmappedDriveMessage($databaseDirectory),
            );
        }

        if (in_array($type, self::REFUSED_FILESYSTEMS, true)) {
            return new DatabaseDirectoryFinding(
                refuses: true,
                filesystemType: $type,
                directory: $databaseDirectory,
                message: $this->refusalMessage($databaseDirectory, $type),
            );
        }

        if (in_array($type, self::WARNED_FILESYSTEMS, true)) {
            return new DatabaseDirectoryFinding(
                refuses: false,
                filesystemType: $type,
                directory: $databaseDirectory,
                message: $this->warningMessage($databaseDirectory, $type),
            );
        }

        return null;
    }

    /**
     * The same check against a raw config document, for a caller that runs before
     * {@see \App\Config\Config} exists. `bin/provision.php` is boot-free by design and is
     * the first thing a container runs, which makes it the only place a refusal can still
     * reach `docker logs`.
     *
     * @param array<string, mixed> $document a loaded config.json
     */
    public function inspectDocument(array $document): ?DatabaseDirectoryFinding
    {
        $finding = $this->inspect($this->databaseDirectoryFor($document));
        if ($finding === null || $finding->refuses || !in_array($finding->filesystemType, self::WARNED_FILESYSTEMS, true)) {
            return $finding;
        }

        $squash = $this->squashNote($finding->directory);

        return $squash === '' ? $finding : new DatabaseDirectoryFinding(
            refuses: false,
            filesystemType: $finding->filesystemType,
            directory: $finding->directory,
            message: $finding->message . ' ' . $squash,
        );
    }

    /**
     * The refusal for a database directory that holds the database under its old file name
     * and nothing under the name the app opens, or null.
     *
     * Opening that directory creates an empty database beside the old file, and every page
     * then lists nothing with no word about why. The refusal names the file to rename and
     * reads nothing from it, so it is not an alias for the old name. A path in
     * {@see MainDatabase::PATH_ENVIRONMENT_VARIABLE} and a file name from the define are
     * the operator's own choice, and neither is refused.
     */
    public function renamedDatabase(string $databaseDirectory, string $fileName): ?string
    {
        if ($databaseDirectory === '' || $fileName !== MainDatabase::DEFAULT_FILE_NAME
            || trim((string) getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE)) !== '') {
            return null;
        }

        $directory = rtrim($databaseDirectory, '/\\');
        if (file_exists($directory . '/' . $fileName) || !is_file($directory . '/' . self::RENAMED_DATABASE_FILE)) {
            return null;
        }

        return self::renamedDatabaseText(' ' . PathNormalizer::forDisplay($databaseDirectory), $fileName);
    }

    /** {@see renamedDatabase()}'s refusal for a visitor who may not read where the folder is. */
    public static function renamedDatabaseWithoutFolder(): string
    {
        return self::renamedDatabaseText('', MainDatabase::DEFAULT_FILE_NAME);
    }

    private static function renamedDatabaseText(string $directory, string $fileName): string
    {
        return sprintf(
            'The database folder%1$s holds %2$s, the database\'s old file name, and no %3$s. '
            . 'Stop Tabularr, rename %2$s to %3$s, rename its -wal and -shm files the same way if '
            . 'they are there, and start Tabularr again. Without the rename Tabularr would open a '
            . 'new, empty database.',
            $directory,
            self::RENAMED_DATABASE_FILE,
            $fileName,
        );
    }

    /**
     * {@see renamedDatabase()} for the config file at `$configPath`, for a caller that runs
     * before {@see \App\Config\Config} exists. Only a CLI run takes the file name define, so
     * this asks about the default name, and a missing or unreadable file means the default
     * database directory, as it does at boot.
     */
    public function renamedDatabaseForConfigFile(string $configPath): ?string
    {
        $source = @file_get_contents($configPath);
        $document = is_string($source) ? Json::decodeValue(Json::withoutBom($source), $jsonError) : null;
        if (!is_array($document)) {
            $document = [];
        }

        return $this->renamedDatabase($this->databaseDirectoryFor($document), MainDatabase::DEFAULT_FILE_NAME);
    }

    /**
     * What a squashing export costs, when a file this process writes into `$directory`, or the
     * nearest folder above it that exists, belongs to another uid, or '' when it does not or
     * nothing could be written. Provisioning runs as the service account at every start, which
     * is the account the question is about.
     */
    private function squashNote(string $directory): string
    {
        // On a fresh data root the databases folder does not exist yet when provisioning runs,
        // so the probe goes into the nearest folder that does, which is on the same export.
        $existing = rtrim($directory, '/\\');
        while ($existing !== '' && !is_dir($existing) && dirname($existing) !== $existing) {
            $existing = dirname($existing);
        }
        $probe = $existing . DIRECTORY_SEPARATOR . TempDirectoryNames::WRITE_PROBE_PREFIX . 'provision-' . getmypid();
        if (!is_dir($existing) || @file_put_contents($probe, '') === false) {
            return '';
        }
        $owner = ProcessOwner::foreignOwner($probe);
        @unlink($probe);
        if ($owner === null) {
            return '';
        }

        $uid = ProcessOwner::effectiveUid() ?? -1;
        $gid = function_exists('posix_getegid') ? posix_getegid() : $uid;

        return sprintf(
            'The export also gives the files this account creates to uid %d, and Tabularr runs as uid %d,'
            . ' so PHP refuses the sign-in sessions kept on it. Tabularr keeps them in the system temp'
            . ' folder instead, where they end at each restart, and ' . NameMark::of(SettingsPath::Status->value) . ' says so. Export'
            . ' the share with anonuid=%d,anongid=%d to keep them on the share.',
            $owner,
            $uid,
            $uid,
            $gid,
        );
    }

    /**
     * Where the databases are opened, mirroring {@see \App\Config\Config::getDbDir()}. An
     * explicit `global_config.db_dir` wins, and an empty one, which is the correct and
     * deliberate value on the server, falls back to `<data root>/databases`.
     *
     * The duplication is confined to this one method on purpose. It is the price of
     * answering the question before a Config object can exist, and it is a smaller price
     * than the same two lines inlined into a `bin/` script where nobody would find them
     * when the fallback changes.
     *
     * @param array<array-key, mixed> $document
     */
    private function databaseDirectoryFor(array $document): string
    {
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $configured = is_string($global['db_dir'] ?? null) ? trim($global['db_dir']) : '';

        return $configured !== '' ? $configured : AppDataRoot::resolve() . '/' . AppDataRoot::DATABASES_FOLDER;
    }

    /**
     * The refusal, written for someone who has just watched a container fail to start and
     * has no log to read: what was found, what it does, and the one change that fixes it.
     */
    private function refusalMessage(string $directory, string $type): string
    {
        return sprintf(
            'Tabularr cannot start, because its database folder, %s, is on a Windows file share (%s). '
            . "Tabularr's database cannot lock its files on a share: Tabularr would create an empty "
            . 'database, then stop answering before it showed a page, with no error and an empty log '
            . 'folder, so it refuses to start instead. Keep the databases on a disk in this computer, '
            . 'and keep the share for your media files. To do that, set db_dir under global_config in '
            . 'config.json to a folder on this computer, or move the whole data folder (TABULARR_DATA_DIR) off '
            . 'the share and add the share as a library.',
            PathNormalizer::forDisplay($directory),
            $type,
        );
    }

    /**
     * A drive letter the process does not have. On Windows this is almost always a network
     * drive mapped by a signed-in user: drive letters are per-logon-session and the service
     * runs as LocalSystem, so the mapping the operator can see simply is not there for the
     * process that has to open the database.
     *
     * Measured on a lab guest: with Z: mapped to a share, the same
     * check answers network drive for the signed-in user and no such drive for the service.
     * Without this refusal the service starts and answers HTTP 500.
     */
    private function unmappedDriveMessage(string $directory): string
    {
        return sprintf(
            'The database folder %s is on a drive letter Tabularr cannot see. As a Windows service, '
            . 'Tabularr runs outside your sign-in, so a network drive you mapped in Explorer does not '
            . 'exist for it, and neither does anything on it. In your Windows account, the drive is not '
            . 'connected now. Set db_dir under global_config in config.json to a folder on this '
            . 'computer, such as C:\ProgramData\Tabularr\databases. A share\'s own path, such as '
            . '\\\\server\share, does not work either, because the database cannot lock its files on a '
            . 'share, so keep the databases on this computer and add the share as a library.',
            PathNormalizer::forDisplay($directory),
        );
    }

    private function warningMessage(string $directory, string $type): string
    {
        return sprintf(
            "The database folder %s is on a network share (%s). Tabularr's database depends on that "
            . 'share locking its files correctly, and a share without working locks can corrupt the '
            . 'database or stop Tabularr answering. If Tabularr stops answering at its start, or its '
            . 'log fills with "database is locked" while nothing holds it, set db_dir under '
            . 'global_config in config.json to a folder on this computer and keep the share for your '
            . 'media files.',
            PathNormalizer::forDisplay($directory),
            $type,
        );
    }
}
