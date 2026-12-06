<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\ViewEscape;
use App\Web\Security\SignInWithoutAccount;

/**
 * The page every browser gets while sign-in is on and no account exists.
 *
 * It gives the steps themselves rather than pointing at a log, because the person reading it
 * may not know where the log is. It names no path on the server, because anyone who reaches the
 * address reads it, and the guide it links to gives the place of config.json for each install.
 * It renders through layout-gate.php and reads nothing but constants.
 */
$name = ViewEscape::escape(AppVersion::NAME);
?>
<div class="card card--lg card--raised card--danger">
    <h1 class="gate-title">Nobody Can Sign In</h1>
    <p class="gate-lead">
        <?= ViewEscape::escape(SignInWithoutAccount::problem()) ?>
        This happens when <?= $name ?>'s config.json turns sign-in on for a database that holds no account,
        such as after the file was copied to a new install. The steps below let you in again, and
        <a href="<?= ViewEscape::escape(SignInWithoutAccount::GUIDE_URL) ?>" target="_blank" rel="noopener noreferrer">If you are locked out</a>,
        in the <?= $name ?> guide, gives the place of config.json and the way to restart <?= $name ?> for each kind of install.
    </p>

    <div class="gate-next">
        <h2 class="gate-next-title">What to Do</h2>
        <ol class="gate-steps">
            <?php foreach (SignInWithoutAccount::steps() as $step): ?>
                <li><?= strtr(ViewEscape::escape($step), [
                    ViewEscape::escape(SignInWithoutAccount::SECURITY_PAGE) => AppLink::html(SettingsDestination::Security),
                    SignInWithoutAccount::SETTING                           => '<code>' . SignInWithoutAccount::SETTING . '</code>',
                    ' to ' . SignInWithoutAccount::VALUE . '.'               => ' to <code>' . SignInWithoutAccount::VALUE . '</code>.',
                ]) ?></li>
            <?php endforeach; ?>
        </ol>
    </div>
</div>
