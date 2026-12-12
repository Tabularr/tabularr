<?php

declare(strict_types=1);

namespace App\Core\Health;

use App\Config\Config;
use App\Core\Files\AppDirectories;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\FolderWriteAdvice;
use App\Core\Files\ProcessOwner;
use App\Core\Files\WriteProbeKind;
use App\Core\Files\WriteProbeStatus;
use App\Core\Lifecycle\InstallShape;
use App\Core\Lifecycle\ServiceFolderAdvice;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * Reports the app's own directories that this install cannot write into.
 *
 * Without it the fault is one WARNING line in the main log, written before the app could
 * reach its own logger, and one Events row when the verdict changes. The symptom the user meets
 * instead is a feature that fails later and elsewhere: a backup that produces no file, a
 * player that spins, a task whose output never lands. This is that fault stated once, where
 * someone asks whether anything is wrong.
 *
 * It reads and never probes. {@see \App\Core\Files\DirectoryWriteProbe} already paid for the
 * answer at boot, and a check runs on the request path behind the topbar badge, so writing a
 * file per directory per page load is not something this may do. That is the same rule
 * {@see UnreachableRootHealthCheck} and
 * {@see \App\Library\Scanner\UnreadableLibraryPathHealthCheck} state.
 *
 * One issue per directory rather than one listing them all, because the severity, the fix
 * and the page the fix is on differ per directory, and a row that says "three directories
 * are not writable" and links to one of the three is worse than three rows.
 *
 * It is sticky and clears on the next boot. The probe runs at startup, so fixing the
 * ownership and restarting rewrites the row, and there is nothing to dismiss: the row is
 * true until someone changes something. The reverse is also why the message says to restart.
 * Nothing re-probes between boots, so a directory fixed while the app is up keeps its row
 * until it is, and saying so is better than a row that quietly lies for a day.
 */
final class AppDirectoryWritabilityHealthCheck implements HealthCheck
{
    /** The prefix every issue this check raises shares, one per {@see AppDirectories::probed()} label. */
    public const string KEY_PREFIX = 'storage.app_dir.';

    /**
     * What each label is called in a sentence, what stops when it cannot be written, what
     * stops when it takes new files and refuses their delete, and where the setting lives.
     * The two effects differ because a folder that refuses deletes still takes new files, so
     * what it stops is the cleanup, the replace, or the move out of it.
     *
     * The label is the key {@see AppDirectories::probed()} uses. A label with no entry here
     * gets no row, which is the safe direction: a directory added to that list and not to
     * this one is a missing row rather than a row that names the wrong page.
     *
     * @var array<string, array{name: string, effect: string, deleteEffect: string, url: string, action: string}>
     */
    private const array DIRECTORIES = [
        'Db' => [
            'name'   => 'database',
            'effect' => 'The library, the task history, and every setting stored in the database are read'
                . ' from files Tabularr cannot update, so nothing you change will be kept.',
            'deleteEffect' => 'A restore cannot finish, because it replaces the database files there, and the working'
                . ' files SQLite makes beside the database stay behind.',
            'url'    => '/settings/database',
            'action' => 'Open Database Settings',
        ],
        'Runtime' => [
            'name'   => 'runtime',
            'effect' => 'Sign-in sessions, the background worker\'s own logs, and the markers that keep two'
                . ' workers from running the same task all live here, so Tabularr cannot keep track of itself.',
            'deleteEffect' => 'Sign-in sessions that ended and the working files of finished tasks are never removed,'
                . ' so the folder keeps growing until the disk is full.',
            'url'    => '/settings/status',
            'action' => 'Open the Status Page',
        ],
        'Log' => [
            'name'   => 'log',
            'effect' => 'Nothing is written to the logs, so a failure leaves no record to read afterward.',
            'deleteEffect' => 'Log archives older than the number you chose to keep are never removed, so the logs'
                . ' keep growing until the disk is full.',
            'url'    => '/settings/logs',
            'action' => 'Open Log Settings',
        ],
        'DbBackup' => [
            'name'   => 'backup',
            'effect' => 'Backups cannot be created, so a restore has only the backups already made.',
            'deleteEffect' => 'New backups are still added, but backups older than the number you chose to keep are'
                . ' never removed, so the backup folder keeps growing until the disk is full.',
            'url'    => '/settings/backups',
            'action' => 'Open Backup Settings',
        ],
        'Temp' => [
            'name'   => 'temp',
            'effect' => 'Tasks and scans that write working files fail. With Working File Location set to'
                . ' Custom Folder, so does every task that produces a file.',
            'deleteEffect' => 'Working files that tasks and scans make there are never removed, so the folder keeps'
                . ' growing until the disk is full, and a task that replaces a working file it made fails.',
            'url'    => '/settings/tasks',
            'action' => 'Open the Working Folder Setting',
        ],
        'Transcode' => [
            'name'   => 'transcode',
            'effect' => 'Playback that needs converting refuses to start, because the segments have nowhere to go.',
            'deleteEffect' => 'The segments of playback that has ended are never removed, so the folder keeps growing'
                . ' until the disk is full.',
            'url'    => '/settings/media-table',
            'action' => 'Open Playback Settings',
        ],
        'Trash' => [
            'name'   => 'trash',
            'effect' => 'Nothing can be sent to the trash and nothing can be restored from it, so every task'
                . ' that would keep a copy of a file it replaces refuses instead.',
            'deleteEffect' => 'Emptying the trash removes nothing and restoring a file from it fails, because both'
                . ' remove the copy in the trash, so the trash keeps growing until the disk is full.',
            'url'    => '/settings/trash',
            'action' => 'Open Trash Settings',
        ],
    ];

    /**
     * Where a directory no settings page moves is moved, as the clause after "Check ownership
     * and permissions on it". The runtime directory follows the data root.
     *
     * @var array<string, string>
     */
    private const array MOVES = [
        'Db'      => ', or set global_config.db_dir in config.json to a folder this installation can write',
        'Log'     => ', or set global_config.log_dir in config.json to a folder this installation can write',
        'Runtime' => '',
    ];

    public function __construct(
        private readonly DirectoryWriteProbeRepository $probes,
        private readonly Config                        $config,
        private readonly ResultHandler                 $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $recordsResult = $this->probes->all()->log($this->resultHandler, __METHOD__);
        if ($recordsResult->isFailure()) {
            return [HealthIssue::notChecked(self::KEY_PREFIX . 'all', 'Could not check the folders Tabularr writes to', 'the results of its write tests', 'it can write to its own folders')];
        }
        $records = $recordsResult->getValue();

        $issues = [];
        foreach (AppDirectories::probed($this->config) as $label => $path) {
            $copy = self::DIRECTORIES[$label] ?? null;
            if ($copy === null || $path === '') {
                continue;
            }

            $record = $records[$path] ?? null;
            // A measured refusal and nothing else. Never probed means allowed, a probe from
            // the library side says nothing about a directory the app owns, a directory that
            // is not there is a different fault the boot check already refuses over, and a
            // skipped probe is not a measurement. This is the same rule
            // {@see DirectoryWriteProbeRepository::notWritableDetail()} applies, so the row
            // and the refusal never disagree about whether there is a fault.
            if ($record === null || $record->kind !== WriteProbeKind::App) {
                continue;
            }
            if ($record->status === WriteProbeStatus::NotOwned) {
                $issues[] = $this->notOwnedIssue($label, $path, $record->detail);
                continue;
            }
            if ($record->status !== WriteProbeStatus::NotWritable) {
                continue;
            }

            $refusesDelete = $record->detail === DirectoryWriteProbe::UNDELETABLE_DETAIL;
            $effect = $refusesDelete ? $copy['deleteEffect'] : $copy['effect'];
            $issues[] = new HealthIssue(
                key        : self::KEY_PREFIX . $label,
                severity   : AppDirectories::isCritical($label) ? HealthSeverity::Error : HealthSeverity::Warning,
                title      : $refusesDelete
                    ? sprintf('Tabularr cannot delete files in the %s folder', $copy['name'])
                    : sprintf('The %s folder cannot be written', $copy['name']),
                // The detail is the operating system's own reason, and it is what separates
                // a wrong owner from a read-only mount from a container that is not in the
                // group. Ownership and permissions are named rather than diagnosed, because
                // the app cannot tell those apart from this side and the fix is in one place. A
                // full disk is the exception, whose reason says so and whose fix is room.
                message    : $this->serviceMessage($label, $path, $record->detail, $effect) ?? sprintf(
                    '%s %s %s%s.%s Restart Tabularr once it is fixed, because this is measured at startup.',
                    self::refusal($path, $record->detail),
                    $effect,
                    $refusesDelete
                        ? 'Give the account Tabularr runs as permission to delete files there'
                        : FolderWriteAdvice::forDetail($record->detail),
                    self::MOVES[$label] ?? ', or point the setting at a folder this installation can write',
                    FolderWriteAdvice::saysNoRoom($record->detail) ? '' : ' In a container, Tabularr also needs to be a member of the group that owns the folder.',
                ),
                actionUrl  : $copy['url'],
                actionLabel: $copy['action'],
            );
        }

        return $issues;
    }

    /**
     * The message on the Windows service for a local folder, whose fix is running Setup again,
     * which also restarts the service. Null keeps the general advice.
     */
    private function serviceMessage(string $label, string $path, string $detail, string $effect): ?string
    {
        $advice = ServiceFolderAdvice::forPath($path, InstallShape::current(), $detail === DirectoryWriteProbe::UNDELETABLE_DETAIL);
        if ($advice === '') {
            return null;
        }

        return sprintf(
            '%s %s %s%s',
            self::refusal($path, $detail),
            $effect,
            $advice,
            isset(self::MOVES[$label]) ? '' : ' Or point the setting at a folder the service can write.',
        );
    }

    /** The sentence that says what the probe met in `$path`. */
    private static function refusal(string $path, string $detail): string
    {
        if ($detail === DirectoryWriteProbe::UNDELETABLE_DETAIL) {
            return sprintf('Tabularr can add files to %s but not delete them.', $path);
        }

        return sprintf(
            'Tabularr tried to write a test file into %s and could not%s',
            $path,
            $detail === '' ? '.' : ': ' . $detail . '.',
        );
    }

    /**
     * The row for a directory that gives the files the app creates to another account, which
     * only the runtime directory's probe asks about. The app keeps working with its sessions in
     * the system temp directory, so the row says what that costs and how to end it.
     */
    private function notOwnedIssue(string $label, string $path, string $detail): HealthIssue
    {
        $uid = ProcessOwner::effectiveUid();

        return new HealthIssue(
            key        : self::KEY_PREFIX . $label,
            severity   : AppDirectories::isCritical($label) ? HealthSeverity::Error : HealthSeverity::Warning,
            title      : 'The data folder gives its files to another account',
            message    : sprintf(
                'Tabularr wrote a test file into %s, and %s. An NFS export that squashes every'
                . ' client to one account does this, and PHP refuses sign-in sessions it does not'
                . ' own, so they are kept in the system temp folder and end when the service'
                . ' restarts. Export the share with anonuid and anongid set to %s, or move the data'
                . ' root to a local folder, then restart Tabularr.',
                $path,
                $detail,
                $uid === null ? 'the account Tabularr runs as' : 'uid ' . $uid,
            ),
            actionUrl  : '/settings/status',
            actionLabel: 'Open the Status Page',
        );
    }
}
