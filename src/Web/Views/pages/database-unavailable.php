<?php

declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\AppVersion;
use App\Core\Database\DatabaseFileState;
use App\Core\Utils\Cast;
use App\Web\Confirm\ConfirmLines;
use App\Web\Confirm\NewDatabase;
use App\Web\Presenters\LineParts;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The page a browser gets while the start is held at a database that cannot be used.
 *
 * It says what was found and, when moving the file aside loses nothing readable, offers a
 * backup restore and a new database in one form. It renders through layout-gate.php and
 * reads nothing but its own variables, because the database it reports on cannot be read.
 *
 * @var string $state            DatabaseFileState value.
 * @var bool   $missing
 * @var bool   $readsDetails     Whether this visitor may read the paths and SQLite's message, which name folders on the server.
 * @var string $databasePath     The database's path, or '' for a visitor who may not read it.
 * @var string $detail           SQLite's message, or ''.
 * @var bool   $offersChoices
 * @var list<array{name: string, size: string, date: string}> $backups
 * @var string $backupDirectory  The backup folder, or '' for a visitor who may not read it.
 * @var string $formToken
 * @var bool   $codeRequired
 * @var string $codePath         The recovery code's file, or only its name for a visitor who may not read the folder.
 * @var string $actionPath
 * @var string $error            Why the last choice failed, or ''.
 * @var bool   $errorHidden      Whether $error stands in for a reason this visitor may not read.
 * @var string $logPath          The log's path, or '' for a visitor who may not read it.
 */

$state = Cast::toString($state ?? DatabaseFileState::Unopenable->value);
$missing = (bool) ($missing ?? false);
$readsDetails = ($readsDetails ?? false) === true;
$databasePath = Cast::toString($databasePath ?? '');
$detail = Cast::toString($detail ?? '');
$offersChoices = (bool) ($offersChoices ?? false);
/** @var list<array{name: string, size: string, date: string}> $backups */
$backups = is_array($backups ?? null) ? $backups : [];
$backupDirectory = Cast::toString($backupDirectory ?? '');
$formToken = Cast::toString($formToken ?? '');
$codeRequired = (bool) ($codeRequired ?? false);
$codePath = Cast::toString($codePath ?? '');
$actionPath = Cast::toString($actionPath ?? '');
$error = Cast::toString($error ?? '');
$errorHidden = ($errorHidden ?? false) === true;
$logPath = Cast::toString($logPath ?? '');
$passwordMin = SettingsRegistry::PASSWORD_MIN_LENGTH;
// $showHostPath, because these paths live on the machine running the app.
require __DIR__ . '/../partials/_path-display.php';
/** @var callable(string): string $showHostPath */

$title = match ($state) {
    DatabaseFileState::Missing->value      => 'The database is missing',
    DatabaseFileState::Empty->value        => 'The database is empty',
    DatabaseFileState::NotADatabase->value => 'The database file is not a database',
    DatabaseFileState::Damaged->value      => 'The database is damaged',
    DatabaseFileState::DiskFull->value     => 'The disk is full',
    DatabaseFileState::NotBuilt->value     => 'The database could not be created',
    default                                => 'The database cannot be opened',
};
$name = ViewEscape::escape(AppVersion::NAME);
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title"><?= $title ?></h1>

    <?php if ($offersChoices): ?>
        <p class="gate-lead">
            <?= $name ?> stopped before opening its database, so nothing was changed. Choose what
            happens next. A new database keeps your libraries and connections, because it
            takes them from the copy in <code><?= ViewEscape::escape(LibrariesAndConnectionsCopy::FILE_NAME) ?></code>.
        </p>
    <?php elseif ($state === DatabaseFileState::DiskFull->value): ?>
        <p class="gate-lead">
            <?= $name ?> could not create its database, because the disk that holds it is full. Free
            some space there and check again.
        </p>
    <?php elseif ($state === DatabaseFileState::NotBuilt->value): ?>
        <p class="gate-lead">
            <?= $name ?> could not create its database. Fix the cause and check again.
        </p>
    <?php else: ?>
        <p class="gate-lead">
            <?= $name ?> stopped before opening its database, so nothing was changed. The file may
            be fine, so this page offers no way to replace it. Fix the cause and check again.
        </p>
    <?php endif; ?>

    <?php if ($readsDetails): ?>
        <dl class="gate-facts">
            <div class="gate-fact">
                <dt>Database File</dt>
                <dd><code><?= ViewEscape::shownPath($showHostPath($databasePath)) ?></code></dd>
            </div>
            <?php if ($detail !== ''): ?>
                <div class="gate-fact">
                    <dt>SQLite says</dt>
                    <dd><?= OptionName::marked($detail) ?></dd>
                </div>
            <?php endif; ?>
        </dl>
    <?php else: ?>
        <p class="gate-error-hidden">
            Where the database file is and what SQLite said about it name folders on the computer
            <?= $name ?> runs on, so this page shows them only in a browser that was signed in to
            <?= $name ?> before the database stopped opening, or in a browser on that computer. They
            are also in the log of <?= $name ?> there.
        </p>
    <?php endif; ?>

    <?php if ($error !== '' && $errorHidden): ?>
        <p class="gate-error-label">The last choice did not finish</p>
        <p class="gate-error-hidden"><?= OptionName::marked($error) ?></p>
    <?php elseif ($error !== ''): ?>
        <p class="gate-error-label">The last choice did not finish</p>
        <pre class="gate-error"><?= OptionName::marked($error) ?></pre>
    <?php endif; ?>

    <?php if ($offersChoices): ?>
        <form class="gate-form" method="post" action="<?= ViewEscape::escape($actionPath) ?>">
            <input type="hidden" name="form_token" value="<?= ViewEscape::escape($formToken) ?>">

            <div class="gate-next">
                <h2 class="gate-next-title">Restore a Backup</h2>
                <?php if ($backups === []): ?>
                    <?php if ($backupDirectory !== ''): ?>
                        <p class="gate-lead">No backups were found in <code><?= ViewEscape::shownPath($showHostPath($backupDirectory)) ?></code>.</p>
                    <?php else: ?>
                        <p class="gate-lead">No backups were found in the backup folder.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="gate-lead">
                        The newest backup is first. What was recorded after the backup you pick is lost.
                        <?php if (!$missing): ?>The current file is moved aside rather than deleted.<?php endif; ?>
                    </p>
                    <fieldset class="gate-backups">
                        <legend class="gate-error-label"><?php if ($backupDirectory !== ''): ?>Backups in <?= ViewEscape::shownPath($showHostPath($backupDirectory)) ?><?php else: ?>Backups<?php endif; ?></legend>
                        <?php foreach ($backups as $index => $backup): ?>
                            <label class="gate-backup">
                                <input type="radio" name="backup" value="<?= ViewEscape::escape($backup['name']) ?>"<?= $index === 0 ? ' checked' : '' ?>>
                                <span class="gate-backup-name"><?= ViewEscape::name($backup['name']) ?></span>
                                <span class="gate-backup-meta"><span class="parts"><?= LineParts::html([$backup['date'], $backup['size']]) ?></span></span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                <?php endif; ?>
            </div>

            <div class="gate-next">
                <h2 class="gate-next-title">Start a New Database</h2>
                <p class="gate-lead">
                    A new database starts empty.
                    <?php if (!$missing): ?>
                        The current file is moved aside rather than deleted.
                    <?php else: ?>
                        If the database is on a drive that is not connected, connect it and choose
                        <?= OptionName::html('Check Again') ?> instead.
                    <?php endif; ?>
                    These start over, unless you restore a backup:
                </p>
                <ul class="gate-steps">
                    <?php foreach (ConfirmLines::of(NewDatabase::cases()) as $line): ?>
                        <li><?= ViewEscape::escape($line) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($codeRequired): ?>
                    <p class="gate-hint">
                        The sign-in account is kept in the database, so a new database needs a new
                        one. It is created when the new database opens, and <?= OptionName::html('Restore Backup') ?> keeps the
                        backup's own account instead.
                    </p>
                    <div class="gate-fields">
                        <label class="gate-field" for="recovery-username">
                            <span class="gate-field-label">Username</span>
                            <input class="gate-input" id="recovery-username" type="text" name="username" autocomplete="username" spellcheck="false">
                        </label>
                        <label class="gate-field" for="recovery-password">
                            <span class="gate-field-label">Password</span>
                            <input class="gate-input" id="recovery-password" type="password" name="password" autocomplete="new-password" minlength="<?= (int) $passwordMin ?>">
                        </label>
                        <label class="gate-field" for="recovery-password-confirmation">
                            <span class="gate-field-label">Confirm Password</span>
                            <input class="gate-input" id="recovery-password-confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="<?= (int) $passwordMin ?>">
                        </label>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($codeRequired): ?>
                <div class="gate-next">
                    <label class="gate-field" for="recovery-code">
                        <span class="gate-field-label">Recovery Code</span>
                        <input class="gate-input" id="recovery-code" type="text" name="recovery_code" autocomplete="off" spellcheck="false" required>
                    </label>
                    <?php if ($readsDetails): ?>
                        <p class="gate-hint">
                            Sign-in cannot be checked while the database is unavailable. The code is in
                            <code><?= ViewEscape::shownPath($showHostPath($codePath)) ?></code> on the server.
                        </p>
                    <?php else: ?>
                        <p class="gate-hint">
                            Sign-in cannot be checked while the database is unavailable. The code is in the
                            file <code><?= ViewEscape::shownPath($codePath) ?></code>, in the runtime folder of
                            the data folder of <?= $name ?> on the computer it runs on.
                        </p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="gate-actions">
                <?php if ($backups !== []): ?>
                    <button class="btn btn--primary" type="submit" name="action" value="restore">Restore Backup</button>
                <?php endif; ?>
                <button class="btn btn--danger" type="submit" name="action" value="new">Start New Database</button>
                <a class="btn btn--secondary" href="/">Check Again</a>
            </div>
        </form>
    <?php else: ?>
        <div class="gate-next">
            <h2 class="gate-next-title">What to Do</h2>
            <ol class="gate-steps">
                <?php if ($state === DatabaseFileState::DiskFull->value): ?>
                    <li>Free space on the disk that holds the database folder.</li>
                    <li>Choose <?= OptionName::html('Check Again') ?>. Tabularr starts once it can create its database.</li>
                <?php elseif ($state === DatabaseFileState::NotBuilt->value): ?>
                    <li>Check that the drive or share that holds the database folder is connected.</li>
                    <li>Check that the account running Tabularr can write that folder.</li>
                    <li>Choose <?= OptionName::html('Check Again') ?>. Tabularr starts once it can create its database.</li>
                <?php else: ?>
                    <li>Check that the file exists and that the drive or share holding it is connected.</li>
                    <li>Check that the account running Tabularr can read and write the file and its folder.</li>
                    <li>Choose <?= OptionName::html('Check Again') ?>. Tabularr starts once the file opens.</li>
                <?php endif; ?>
            </ol>
            <div class="gate-actions">
                <a class="btn btn--primary" href="/">Check Again</a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($logPath !== ''): ?>
        <p class="gate-foot">The details are in <code><?= ViewEscape::shownPath($showHostPath($logPath)) ?></code>.</p>
    <?php endif; ?>
</div>
