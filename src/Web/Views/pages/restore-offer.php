<?php

declare(strict_types=1);

use App\Backup\Recovery\NewerData;
use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Tools\Provisioning\RecoveryCodeCommand;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The page a browser gets when a newer version of Tabularr wrote the database or the settings
 * file, which offers to restore the backup the update made before it changed the database.
 *
 * It renders through layout-gate.php and reads nothing but its own variables, because the files
 * it reports on are ones this version cannot read. {@see \App\Web\Services\RestoreOfferGate}
 * fills it.
 *
 * @var NewerData $newer
 * @var int    $databaseReads   The newest database schema this version reads.
 * @var int    $configReads     The newest settings file schema this version reads.
 * @var string $version         This version, as in v0.2.0.16300-beta.
 * @var string $backupName      The backup offered, or '' when there is none.
 * @var string $backupMadeAt    When it was made, in local time.
 * @var string $backupUpdatedBy The version whose update made it.
 * @var string $backupSize
 * @var string $backupDirectory The folder the offered backup is in, the backup folder when none is offered, or '' for a visitor who is not on this computer.
 * @var string $formToken
 * @var bool   $codeRequired    Whether the visitor proves they own this install with the recovery code.
 * @var RecoveryCodeCommand|null $codeCommand The command that reads the recovery code on this install, for a visitor who must give it.
 * @var string $actionPath
 * @var string $error           Why the last confirmation did not restore, or ''.
 */

$newer = ($newer ?? null) instanceof NewerData ? $newer : new NewerData(0, 0);
$databaseReads = Cast::toInt($databaseReads ?? 0);
$configReads = Cast::toInt($configReads ?? 0);
$version = Cast::toString($version ?? '');
$backupName = Cast::toString($backupName ?? '');
$backupMadeAt = Cast::toString($backupMadeAt ?? '');
$backupUpdatedBy = Cast::toString($backupUpdatedBy ?? '');
$backupSize = Cast::toString($backupSize ?? '');
$backupDirectory = Cast::toString($backupDirectory ?? '');
$formToken = Cast::toString($formToken ?? '');
$codeRequired = ($codeRequired ?? false) === true;
$codeCommand = ($codeCommand ?? null) instanceof RecoveryCodeCommand ? $codeCommand : null;
$actionPath = Cast::toString($actionPath ?? '');
$error = Cast::toString($error ?? '');
// $showHostPath, because the backup folder lives on the machine running the app.
require __DIR__ . '/../partials/_path-display.php';
/** @var callable(string): string $showHostPath */

$name = ViewEscape::escape(AppVersion::NAME);
$files = match (true) {
    $newer->databaseSchema > 0 && $newer->configSchema > 0 => 'The database and the settings file were',
    $newer->configSchema > 0                               => 'The settings file was',
    default                                                => 'The database was',
};
?>
<div class="card card--lg card--raised">
    <?php if (!$newer->any()): ?>
        <h1 class="gate-title">This Version Reads Its Data Again</h1>
        <p class="gate-lead">
            The database and the settings file are ones this version of <?= $name ?> reads, so there
            is nothing to restore.
        </p>
        <div class="gate-actions">
            <a class="btn btn--primary" href="/">Open <?= $name ?></a>
        </div>
    <?php else: ?>
        <h1 class="gate-title">This Data Comes from a Newer Version</h1>
        <p class="gate-lead">
            <?= ViewEscape::escape($files) ?> changed by a newer version of <?= $name ?>, and this
            version, <?= ViewEscape::escape($version) ?>, cannot read <?= $newer->databaseSchema > 0 && $newer->configSchema > 0 ? 'them' : 'it' ?>.
            Nothing was changed.
        </p>

        <dl class="gate-facts">
            <?php if ($newer->databaseSchema > 0): ?>
                <div class="gate-fact">
                    <dt>Database</dt>
                    <dd>Schema v<?= (int) $newer->databaseSchema ?>, and this version reads up to v<?= $databaseReads ?></dd>
                </div>
            <?php endif; ?>
            <?php if ($newer->configSchema > 0): ?>
                <div class="gate-fact">
                    <dt>Settings File</dt>
                    <dd>Schema v<?= (int) $newer->configSchema ?>, and this version reads up to v<?= $configReads ?></dd>
                </div>
            <?php endif; ?>
        </dl>

        <?php if ($error !== ''): ?>
            <p class="gate-error-label">The backup was not restored</p>
            <pre class="gate-error"><?= OptionName::marked($error) ?></pre>
        <?php endif; ?>

        <?php if ($backupName === ''): ?>
            <div class="gate-next">
                <h2 class="gate-next-title">No Backup to Go Back To</h2>
                <p class="gate-lead">
                    <?= $name ?> found no backup from before the update in
                    <?php if ($backupDirectory !== ''): ?><code><?= ViewEscape::shownPath($showHostPath($backupDirectory)) ?></code><?php else: ?>the backup folder<?php endif; ?>
                    that this version can read. A backup made before an update is kept until the next
                    update makes another, so it may have been deleted by hand or kept in another folder.
                </p>
                <ol class="gate-steps">
                    <li>Install the newer version of <?= $name ?> again. It opens the database and the
                        settings file as they are, and nothing is lost.</li>
                    <li>Or put a backup that this version can read into the backup folder, and load this
                        page again.</li>
                </ol>
                <div class="gate-actions">
                    <a class="btn btn--secondary" href="/">Check Again</a>
                </div>
            </div>
        <?php else: ?>
            <form class="gate-form" method="post" action="<?= ViewEscape::escape($actionPath) ?>">
                <input type="hidden" name="form_token" value="<?= ViewEscape::escape($formToken) ?>">
                <input type="hidden" name="backup" value="<?= ViewEscape::escape($backupName) ?>">

                <div class="gate-next">
                    <h2 class="gate-next-title">Go Back to the Backup from Before the Update</h2>
                    <p class="gate-lead">
                        Before the update to <?= ViewEscape::escape($backupUpdatedBy) ?> changed the
                        database, <?= $name ?> backed it up on <?= ViewEscape::escape($backupMadeAt) ?>.
                        This version can restore that backup and open it.
                    </p>
                    <dl class="gate-facts">
                        <div class="gate-fact">
                            <dt>Backup</dt>
                            <dd><code><?= ViewEscape::name($backupName) ?></code>, <span class="gate-fact-size"><?= ViewEscape::escape($backupSize) ?></span></dd>
                        </div>
                        <?php if ($backupDirectory !== ''): ?>
                            <div class="gate-fact">
                                <dt>Backup Folder</dt>
                                <dd><code><?= ViewEscape::shownPath($showHostPath($backupDirectory)) ?></code></dd>
                            </div>
                        <?php endif; ?>
                    </dl>
                    <ul class="gate-steps">
                        <li>Everything <?= $name ?> recorded since then is lost, such as what library
                            scans found, what tasks did, and settings you changed.</li>
                        <li>Your media files are not touched, so a file that a task changed since then
                            stays as it is now.</li>
                        <li>The newer database<?= $newer->configSchema > 0 ? ' and settings file are' : ' is' ?> moved
                            aside in the same folder, not deleted. The runtime database, which holds
                            what <?= $name ?> can make again, such as the logs of past tasks, starts
                            empty.</li>
                        <?php if ($newer->configSchema === 0): ?>
                            <li>Your libraries and connections go back to what they were when the
                                backup was made, because the database holds them. The settings file
                                stays as it is.</li>
                        <?php endif; ?>
                    </ul>
                    <p class="gate-hint">
                        To keep everything instead, install the newer version of <?= $name ?> again.
                    </p>
                </div>

                <?php if ($codeRequired): ?>
                    <div class="gate-next">
                        <label class="gate-field" for="recovery-code">
                            <span class="gate-field-label">Recovery Code</span>
                            <input class="gate-input" id="recovery-code" type="text" name="recovery_code" autocomplete="off" spellcheck="false" required>
                        </label>
                        <?php if ($codeCommand !== null): ?>
                            <p class="gate-hint">
                                Sign-in cannot be checked against a database this version cannot read, so
                                a browser on another computer proves that you own this install with a code.
                                On the computer <?= $name ?> runs on, read it in <?= ViewEscape::escape($codeCommand->where) ?> with
                            </p>
                            <span class="gate-command"><code><?= ViewEscape::escape($codeCommand->command) ?></code><button type="button" class="btn btn--xs btn--quiet gate-copy" data-copy-text="<?= ViewEscape::escape($codeCommand->command) ?>" aria-label="Copy command">Copy</button></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <label class="gate-confirm">
                    <input type="checkbox" name="understood" value="1" required>
                    <span>I understand that everything <?= $name ?> recorded since this backup is lost.</span>
                </label>

                <div class="gate-actions">
                    <button class="btn btn--primary" type="submit">Restore Backup</button>
                    <a class="btn btn--secondary" href="/">Check Again</a>
                </div>
            </form>
            <p class="gate-foot">
                <?= $name ?> restores nothing until you choose <?= OptionName::html('Restore Backup') ?>.
                Afterwards it brings the backup up to date for this version, which can take a few
                minutes for a large library.
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>
