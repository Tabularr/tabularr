<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\RuntimeDatabase;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Tools\Provisioning\InstallInstruction;
use App\Web\Presenters\Progress;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;

/**
 * The database-migration gate, the page a user sees instead of the app while the schema
 * is being brought up to date, after a migration failed part-way, when the database is
 * older than the oldest schema this release migrates, or when a newer release created it.
 *
 * Four states, one template, because they are the same story at different endings: the app
 * is holding your requests, here is why, and here is what happens next. Without the
 * failure branch a half-applied migration leaves the app serving, producing unexplained
 * 500s from whatever touches a missing column, with the cause visible only in app.log.
 * The too-old and too-new branches never say an update failed, because no step ran.
 *
 * Renders through layout-gate.php and touches nothing but its own variables: no database,
 * no settings, no template globals. A page that needed the app to be healthy could never
 * be shown here.
 *
 * @var string $status        MigrationStatus value.
 * @var string $stepLine      The step running now, or the one that failed, as in "Step 3 of 10", with the backup counted as a step when the update makes one, or '' when the run counts none.
 * @var int    $percent
 * @var string $stepLabel     What is running now, or what failed.
 * @var string $error         Failure detail, or '' when there is none or this visitor may not read it.
 * @var bool   $errorHidden   Whether there is failure detail this visitor may not read, because it can name folders.
 * @var bool   $updateBackupGone Whether the backup the update made is no longer where the update left it.
 * @var int    $fromVersion
 * @var int    $targetVersion
 * @var int    $oldestVersion The oldest schema this release migrates, for the too-old branch.
 * @var string $logPath       Where the full detail was written.
 * @var string $updateBackup  The backup the update made before its first step, or ''.
 * @var bool   $backupSkipped Whether the update made no backup, because the data root holds throwaway data.
 * @var int    $tries         How many times the update started at the step it stopped at.
 * @var bool   $mayAct        Whether this visitor may go back or try again, which is who may read the text of a failure.
 * @var string $previousVersion The version that last opened the database before the update, for a visitor who may act, or ''.
 * @var ?\App\Tools\Provisioning\InstallInstruction $goingBack How this install goes back to that version, or null.
 * @var string $tryAgainPath  Where Try Again posts.
 * @var string $returnPath    The page Try Again comes back to.
 */

$status = Cast::toString($status ?? MigrationStatus::Running->value);
$failed = $status === MigrationStatus::Failed->value;
$tooOld = $status === MigrationStatus::TooOld->value;
$tooNew = $status === MigrationStatus::TooNew->value;
$notBackedUp = $status === MigrationStatus::NotBackedUp->value;
$stopped = $status === MigrationStatus::Stopped->value;
$tries = Cast::toInt($tries ?? 0);
$mayAct = ($mayAct ?? false) === true;
$previousVersion = Cast::toString($previousVersion ?? '');
$goingBack = ($goingBack ?? null) instanceof InstallInstruction ? $goingBack : null;
$tryAgainPath = Cast::toString($tryAgainPath ?? '');
$returnPath = Cast::toString($returnPath ?? '/');
$updateBackup = Cast::toString($updateBackup ?? '');
$retryEvery = CountFormatter::withNoun(intdiv(SettingsRegistry::MIGRATION_FAILED_RETRY_HOLD_SECONDS, 60), 'minute', 'minutes');
$stepLine = Cast::toString($stepLine ?? '');
$percent = max(0, min(100, Cast::toInt($percent ?? 0)));
$stepLabel = Cast::toString($stepLabel ?? '');
$error = Cast::toString($error ?? '');
$errorHidden = ($errorHidden ?? false) === true;
$updateBackupGone = ($updateBackupGone ?? false) === true;
$backupSkipped = ($backupSkipped ?? false) === true;
// Only a data root of throwaway data skips the backup, and the setting that does it is named so
// a developer who did not set it knows where to look.
$noBackupSentence = "No backup was made before this update, because skip_update_backup and development_mode are both on in this data root's config.json.";
$updateBackupName = basename(str_replace('\\', '/', $updateBackup));
$hiddenSentence = static fn(string $what): string => 'The message that says ' . $what . ' can name folders on the computer Tabularr runs on, '
    . 'so this page shows it only in a browser that was signed in to Tabularr before the update, or in a browser on that computer.';
$fromVersion = Cast::toInt($fromVersion ?? 0);
$targetVersion = Cast::toInt($targetVersion ?? 0);
$oldestVersion = Cast::toInt($oldestVersion ?? 0);
$logPath = Cast::toString($logPath ?? '');
// $showHostPath, because the migration log lives on the machine running the app.
require __DIR__ . '/../partials/_path-display.php';
/** @var callable(string): string $showHostPath */
?>
<div class="card card--lg card--raised<?= $failed || $notBackedUp || $stopped ? ' card--danger' : '' ?>">

    <?php if ($tooNew): ?>
        <h1 class="gate-title">This database comes from a newer release</h1>
        <p class="gate-lead">
            The database is at schema v<?= $fromVersion ?>, and this version of Tabularr reads
            schemas up to v<?= $targetVersion ?>, so a newer release created it. Nothing was
            changed. Tabularr waits here until the database is replaced or Tabularr is updated.
        </p>

        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Database schema</dt>
                <dd>v<?= $fromVersion ?></dd>
            </div>
            <div class="gate-fact">
                <dt>Schema of this version</dt>
                <dd>v<?= $targetVersion ?></dd>
            </div>
        </dl>

        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <li>Install the release that created this database, or a newer one.</li>
                <li>Or go back to a backup taken at schema v<?= $targetVersion ?> or earlier, and lose what
                    was recorded after it. Stop Tabularr, move the files whose names start with
                    <code><?= ViewEscape::escape(MainDatabase::DEFAULT_FILE_NAME) ?></code> and
                    <code><?= ViewEscape::escape(RuntimeDatabase::DB_FILE_NAME) ?></code> out of the database folder, and start
                    Tabularr again. The page that opens lists the backups.</li>
                <?php if ($logPath !== ''): ?>
                    <li>The warning in <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code> names
                        the database file.</li>
                <?php endif; ?>
            </ol>
        </div>

        <p class="gate-foot">This page refreshes itself and opens Tabularr once it serves again.</p>
    <?php elseif ($tooOld): ?>
        <h1 class="gate-title">This database is too old for this version</h1>
        <p class="gate-lead">
            The database is at schema v<?= $fromVersion ?>, and this version of Tabularr updates
            databases from schema v<?= $oldestVersion ?> onward. Nothing was changed. Tabularr
            waits here until the database is replaced.
        </p>

        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Database schema</dt>
                <dd>v<?= $fromVersion ?></dd>
            </div>
            <div class="gate-fact">
                <dt>Oldest schema updated</dt>
                <dd>v<?= $oldestVersion ?></dd>
            </div>
            <div class="gate-fact">
                <dt>Schema of this version</dt>
                <dd>v<?= $targetVersion ?></dd>
            </div>
        </dl>

        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <li>Restore a backup taken at schema v<?= $oldestVersion ?> or later. Stop Tabularr, move
                    <code><?= ViewEscape::escape(MainDatabase::DEFAULT_FILE_NAME) ?></code> with its <code>-wal</code> and
                    <code>-shm</code> files out of the database folder, and start Tabularr again. The
                    page that opens lists the backups.</li>
                <li>Or start a new database from that same page. It says what is kept and what starts
                    over.</li>
                <?php if ($logPath !== ''): ?>
                    <li>The warning in <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code> names
                        the database file.</li>
                <?php endif; ?>
            </ol>
        </div>

        <p class="gate-foot">This page refreshes itself and opens Tabularr once it serves again.</p>
    <?php elseif ($notBackedUp): ?>
        <h1 class="gate-title">The database was not updated</h1>
        <p class="gate-lead">
            Before an update changes the database, Tabularr backs it up in the backup folder, and
            that backup could not be made. Nothing was changed, and Tabularr waits here until the
            backup can be made and the update has run.
        </p>

        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Database schema</dt>
                <dd>v<?= $fromVersion ?>, and this version of Tabularr needs v<?= $targetVersion ?></dd>
            </div>
        </dl>

        <?php if ($error !== ''): ?>
            <p class="gate-error-label">Why the backup was not made</p>
            <pre class="gate-error"><?= ViewEscape::escape($error) ?></pre>
        <?php elseif ($errorHidden): ?>
            <p class="gate-error-label">Why the backup was not made</p>
            <p class="gate-error-hidden"><?= ViewEscape::escape($hiddenSentence('why the backup was not made')) ?></p>
        <?php endif; ?>

        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <li>Fix what the message names, which is usually a full disk: free up space on the disk
                    that holds the database. While this page is open, Tabularr tries the backup again
                    about every <?= ViewEscape::escape($retryEvery) ?>, and the update starts as soon as
                    the backup is made.</li>
                <li>Or install the version of Tabularr you had before. The database is as that version
                    left it, so it starts as it did.</li>
                <?php if ($logPath !== ''): ?>
                    <li>The full detail is in
                        <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code>.</li>
                <?php endif; ?>
            </ol>
        </div>

        <p class="gate-foot">This page refreshes itself and opens Tabularr once the update finishes.</p>
    <?php elseif ($stopped): ?>
        <h1 class="gate-title">The database update stopped</h1>
        <p class="gate-lead">
            The update failed at the same step <?= ViewEscape::escape(CountFormatter::withNoun($tries, 'time', 'times')) ?>, so Tabularr
            stopped trying. That step changed nothing, and Tabularr waits here until you go back to the
            version you had or try the update again.
        </p>

        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Stopped at</dt>
                <dd><?= $stepLine !== '' ? ViewEscape::escape($stepLine) . ': ' : '' ?><?= $stepLabel === '' ? 'Updating the database' : ViewEscape::escape($stepLabel) ?></dd>
            </div>
            <div class="gate-fact">
                <dt>Database schema</dt>
                <dd>v<?= $fromVersion ?>, and this version of Tabularr needs v<?= $targetVersion ?></dd>
            </div>
        </dl>

        <?php if ($error !== ''): ?>
            <p class="gate-error-label">What went wrong</p>
            <pre class="gate-error"><?= ViewEscape::escape($error) ?></pre>
        <?php elseif ($errorHidden): ?>
            <p class="gate-error-label">What went wrong</p>
            <p class="gate-error-hidden"><?= ViewEscape::escape($hiddenSentence('what went wrong')) ?></p>
        <?php endif; ?>

        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <?php if (!$mayAct): ?>
                    <li>Go back to the version of Tabularr you had before the update. This page names that
                        version and how to install it only in a browser that was signed in to Tabularr
                        before the update, or in a browser on the computer Tabularr runs on.</li>
                <?php elseif ($previousVersion === ''): ?>
                    <li>Go back to the version of Tabularr you had before the update, and install it the way
                        you installed this one.</li>
                <?php else: ?>
                    <li>Go back to Tabularr <?= ViewEscape::escape($previousVersion) ?>, the version that last
                        opened this database.
                        <?php if ($goingBack === null): ?>
                            Install it the way you installed this one.
                        <?php else: ?>
                            <?= ViewEscape::escape($goingBack->lead) ?><?= $goingBack->commands === [] ? '' : ':' ?>
                            <?php foreach ($goingBack->commands as $command): ?>
                                <span class="gate-command"><code><?= ViewEscape::escape($command) ?></code><button type="button" class="btn btn--xs btn--quiet gate-copy" data-copy-text="<?= ViewEscape::escape($command) ?>" aria-label="Copy command">Copy</button></span>
                            <?php endforeach; ?>
                            <?php foreach ($goingBack->notes as $note): ?>
                                <?= ViewEscape::escape($note) ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
                <?php if ($backupSkipped): ?>
                    <li><?= ViewEscape::escape($noBackupSentence) ?></li>
                <?php elseif ($updateBackup !== ''): ?>
                    <li>The older version then offers to restore the backup Tabularr made before the update,
                        <code><?= ViewEscape::name($updateBackupName) ?></code>, and opens once it is restored.</li>
                <?php endif; ?>
                <?php if ($mayAct): ?>
                    <li>Or, when the message names a cause you can remove, such as a full disk, remove it and
                        try the update again.
                        <form method="post" action="<?= ViewEscape::escape($tryAgainPath) ?>" class="gate-try-again">
                            <input type="hidden" name="back" value="<?= ViewEscape::escape($returnPath) ?>">
                            <button type="submit" class="btn btn--primary">Try Again</button>
                        </form>
                    </li>
                <?php endif; ?>
                <?php if ($logPath !== ''): ?>
                    <li>The full detail is in
                        <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code>.</li>
                <?php endif; ?>
            </ol>
        </div>
    <?php elseif ($failed): ?>
        <h1 class="gate-title">The database could not be updated</h1>
        <p class="gate-lead">
            A database update stopped partway, so some changes were applied and some were not.
            Tabularr is paused, because it cannot use a database that is partly updated.
        </p>

        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Failed while</dt>
                <dd><?= $stepLine !== '' ? ViewEscape::escape($stepLine) . ': ' : '' ?><?= $stepLabel === '' ? 'Updating the database' : ViewEscape::escape($stepLabel) ?></dd>
            </div>
            <div class="gate-fact">
                <dt>Database schema</dt>
                <dd>v<?= $fromVersion ?>, and this version of Tabularr needs v<?= $targetVersion ?></dd>
            </div>
        </dl>

        <?php if ($error !== ''): ?>
            <p class="gate-error-label">What went wrong</p>
            <pre class="gate-error"><?= ViewEscape::escape($error) ?></pre>
        <?php elseif ($errorHidden): ?>
            <p class="gate-error-label">What went wrong</p>
            <p class="gate-error-hidden"><?= ViewEscape::escape($hiddenSentence('what went wrong')) ?></p>
        <?php endif; ?>

        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <li>Fix the cause if the error names one, such as a full disk or a file another program
                    holds. While this page is open, Tabularr tries the failed step again about every
                    <?= ViewEscape::escape($retryEvery) ?>.</li>
                <?php if ($backupSkipped): ?>
                <li>If it keeps failing, go back to the version you had with an older backup.
                    <?= ViewEscape::escape($noBackupSentence) ?>
                    Stop Tabularr, move the files whose names start with <code><?= ViewEscape::escape(MainDatabase::DEFAULT_FILE_NAME) ?></code> and
                    <code><?= ViewEscape::escape(RuntimeDatabase::DB_FILE_NAME) ?></code> out of the database folder, install the
                    older version, and start it. The page that opens lists the backups there are.</li>
                <?php elseif ($updateBackupGone): ?>
                <li>If it keeps failing, go back to the version you had with an older backup. The backup
                    Tabularr made before the update, <code><?= ViewEscape::name($updateBackupName) ?></code>, is no
                    longer in its folder, and Tabularr does not make another one of a database the update
                    has partly changed, so what Tabularr recorded after the older backup is lost.
                    Stop Tabularr, move the files whose names start with <code><?= ViewEscape::escape(MainDatabase::DEFAULT_FILE_NAME) ?></code> and
                    <code><?= ViewEscape::escape(RuntimeDatabase::DB_FILE_NAME) ?></code> out of the database folder, install the
                    older version, and start it. The page that opens lists the backups that are left.</li>
                <?php else: ?>
                <li>If it keeps failing, go back to the version you had, with the backup Tabularr made
                    before the update<?php if ($updateBackup !== ''): ?>, <code><?= ViewEscape::name($updateBackupName) ?></code><?php endif; ?>.
                    Stop Tabularr, move the files whose names start with <code><?= ViewEscape::escape(MainDatabase::DEFAULT_FILE_NAME) ?></code> and
                    <code><?= ViewEscape::escape(RuntimeDatabase::DB_FILE_NAME) ?></code> out of the database folder, install the
                    older version, and start it. The page that opens lists the backups, and the backup made
                    before the update is the newest of them.</li>
                <?php endif; ?>
                <?php if ($logPath !== ''): ?>
                    <li>The full detail is in
                        <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code>.</li>
                <?php endif; ?>
            </ol>
        </div>

        <p class="gate-foot">This page refreshes itself and opens Tabularr once the update finishes.</p>
    <?php else: ?>
        <div class="gate-busy">
            <?= Spinner::html(large: true) ?>
            <h1 class="gate-title">Updating the Database</h1>
        </div>
        <p class="gate-lead">
            Tabularr is bringing its database up to date after an update or a restored backup. It
            opens by itself as soon as this finishes. There is nothing to do but wait, and closing
            this page does not interrupt it.
        </p>

        <?= Progress::html((float) $percent, attributes: [
            'role' => 'progressbar',
            'aria-valuenow' => (string) $percent,
            'aria-valuemin' => '0',
            'aria-valuemax' => '100',
        ]) ?>

        <p class="gate-progress-label">
            <?php if ($stepLine !== ''): ?>
                <?= ViewEscape::escape($stepLine) ?><?php else: ?>Starting<?php endif; ?><?php if ($stepLabel !== ''): ?>: <span class="gate-step-label"><?= ViewEscape::escape($stepLabel) ?></span><?php endif; ?>

        </p>

        <?php if ($backupSkipped): ?>
            <p class="gate-foot"><?= ViewEscape::escape($noBackupSentence) ?></p>
        <?php endif; ?>

        <p class="gate-foot">
            A large library can take several minutes. Do not stop Tabularr while this is running.
        </p>
    <?php endif; ?>
</div>

<script type="module" nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>">
    // Polls the status endpoint on top of the <meta refresh> in the layout, keeps the
    // progress display live between refreshes, and reloads when the state changes shape.
    // The endpoint reads a file and never touches the database, which is what makes it
    // safe to call while one is mid-migration.
    //
    // The reload rules differ by page:
    //  - From the progress page, any status change reloads. `idle` means the app is back.
    //    `failed` means this page has to become the failure page now, rather than after
    //    the rest of a ten-second refresh interval.
    //  - From the failure page, only `idle` reloads. A retry flips the state through
    //    `running` for as long as the failing step takes. Rebuilding the page for a retry
    //    that usually lands back on `failed` would flap between the two while the operator
    //    is reading the error. A retry that succeeds brings `idle`, and the reload lands
    //    in the working app.
    //
    // Every failure path here does nothing. The meta refresh underneath is the guarantee,
    // and a polling loop that reported its own errors on this page would be noise on top
    // of an outage.
    (function () {
        var POLL_MS = 2000;
        var renderedStatus = <?= ViewEscape::jsonScript($status) ?>;

        function updateProgress(state) {
            var bar = document.querySelector('.progress__fill');
            var progress = document.querySelector('.progress');
            var label = document.querySelector('.gate-progress-label');
            if (bar && typeof state.percent === 'number') {
                bar.style.width = Math.max(0, Math.min(100, state.percent)) + '%';
            }
            if (progress && typeof state.percent === 'number') {
                progress.setAttribute('aria-valuenow', String(Math.max(0, Math.min(100, state.percent))));
            }
            if (label && typeof state.stepLine === 'string' && state.stepLine !== '') {
                var text = state.stepLine;
                if (state.stepLabel) {
                    text += ': ' + state.stepLabel;
                }
                label.textContent = text; // stepLabel is server data, never markup
            }
        }

        function poll() {
            fetch('/migration-status', { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (state) {
                    if (state && state.status === 'idle') {
                        window.location.reload();
                        return;
                    }
                    if (state && renderedStatus === 'running') {
                        if (state.status !== renderedStatus) {
                            window.location.reload();
                            return;
                        }
                        updateProgress(state);
                    }
                    window.setTimeout(poll, POLL_MS);
                })
                .catch(function () { window.setTimeout(poll, POLL_MS); });
        }
        window.setTimeout(poll, POLL_MS);
    })();
</script>
<?php require __DIR__ . '/../partials/gate-copy-script.php'; ?>
