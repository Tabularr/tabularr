<?php
declare(strict_types=1);

/**
 * The update island on Settings → Status, the inside of `#update-card`.
 *
 * The card is the HTMX refresh target (`#update-card`, `innerHTML`), so a finished check
 * re-renders exactly this and nothing else on the page. It is where an update is installed
 * or the steps to install it are given. An available update is a line here, a small mark
 * beside the version in the settings sidebar, which is where someone looks when they wonder
 * what version they are on, and a dismissable reminder in the top bar's health badge on every
 * page, which {@see \App\Updates\UpdateAvailableHealthCheck} gives and which sends a person
 * here. Nothing opens over a page to announce it.
 *
 * It reads as the Version section beside it does, one fact to a row with its label on the
 * left: the latest release, the channel, the last check, the scheduled check, and what the
 * check sends. The buttons and any steps to install by hand close the card in a row of
 * their own, so they stay in one place whatever the state.
 *
 * Variables injected by SettingsStatusController:
 *
 * @param string $state            UpdateAvailability value.
 * @param string $currentVersion   e.g. "0.1.0-beta"
 * @param string $latestVersion    "" when unknown.
 * @param string $channel          Channel this installation follows.
 * @param string $checkedAt        UTC "Y-m-d H:i:s", "" when never.
 * @param string $notesUrl         The release's notes, or the website's changelog when the feed gave none.
 * @param string $error            Why the last check failed, "" otherwise.
 * @param string $refusal          Why Setup did not install the last update, "" otherwise.
 * @param OldMacApp|null $oldMacApp The earlier version of the Mac app that an update could not delete.
 * @param bool   $canApply         Whether the one-click button can work here.
 * @param bool   $throughTray      Whether a person signed in to Windows allows the installer at the tray icon.
 * @param string $installSentence  What Install Update does on this installation, '' where it hands the file over.
 * @param bool   $runsNewer        Whether this installation runs a build newer than the newest release.
 * @param list<string> $beforeYouUpdate What the versions up to the release ask before an update, oldest first.
 * @param InstallInstruction|null $manualUpdate How this host installs a release by hand.
 * @param bool   $configured       Whether there is a feed to ask at all.
 * @param bool   $turnedOff        Whether config.json says `off`, rather than this being a source tree.
 * @param string $feedHost         The host the feed is asked at.
 * @param string $channelPin       The stored `updates.channel` pin, '' when unpinned, which Update
 *                                 Channel in the This Install section of Settings → General sets.
 * @param Schedule|null $dailyCheck The Check for Updates system schedule, or null when it cannot be read.
 * @param string $csrfToken
 *
 * @internal \App\Core\Utils\DateFormatter|null $dateFormatter is a template global.
 */

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Scheduling\Models\Schedule;
use App\Tools\Provisioning\InstallInstruction;
use App\Updates\OldMacApp;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\InstallInstructionPresenter;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

$state = Cast::toString($state ?? '');
$currentVersion = Cast::toString($currentVersion ?? '');
$latestVersion = Cast::toString($latestVersion ?? '');
$channel = Cast::toString($channel ?? '');
$checkedAt = Cast::toString($checkedAt ?? '');
$notesUrl = Cast::toString($notesUrl ?? '');
$error = Cast::toString($error ?? '');
$refusal = Cast::toString($refusal ?? '');
$oldMacApp = ($oldMacApp ?? null) instanceof OldMacApp ? $oldMacApp : null;
$canApply = !empty($canApply ?? false);
$throughTray = !empty($throughTray ?? false);
$installSentence = Cast::toString($installSentence ?? '');
$runsNewer = !empty($runsNewer ?? false);
$beforeYouUpdate = array_values(array_filter(is_array($beforeYouUpdate ?? null) ? $beforeYouUpdate : [], is_string(...)));
$manualUpdate = ($manualUpdate ?? null) instanceof InstallInstruction ? $manualUpdate : null;
$configured = !empty($configured ?? false);
$turnedOff = !empty($turnedOff ?? false);
$feedHost = Cast::toString($feedHost ?? '');
$csrfToken = Cast::toString($csrfToken ?? '');
$channelPin = Cast::toString($channelPin ?? '');
$dailyCheck = ($dailyCheck ?? null) instanceof Schedule ? $dailyCheck : null;

$dateFormatter = $dateFormatter ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */

$updateChannelLink = AppLink::html(SettingsDestination::General, setting: 'updates.channel', section: 'install');
$releaseNotes = $notesUrl !== ''
    ? '<a href="' . ViewEscape::escape($notesUrl) . '" target="_blank" rel="noopener noreferrer">Release Notes</a>'
    : '';

?>
<?php if (!$configured): ?>
    <?php
    // Said plainly rather than as a fault. A source tree follows no feed by itself, and an
    // install whose config.json says `off` asked for this.
    ?>
    <dl class="settings-facts" data-setting-key="updates.checks" data-setting-section="updates">
        <div class="settings-fact">
            <dt class="settings-fact-key">Update Checks</dt>
            <dd class="settings-fact-value">
                <?= Badge::html($turnedOff ? 'Off' : 'Not configured', BadgeTone::Muted) ?>
                <?php if ($turnedOff): ?>
                    <span class="settings-fact-caption">Update checks are off because <code>updates.feed_url</code> in config.json is <code>off</code>. Remove that line to check for updates again.</span>
                <?php else: ?>
                    <span class="settings-fact-caption">Tabularr runs from a source folder here, so it does not check for updates. Set <code>updates.feed_url</code> in config.json to follow a release feed.</span>
                <?php endif; ?>
            </dd>
        </div>
    </dl>
<?php else: ?>
    <dl class="settings-facts" data-update-state="<?= ViewEscape::escape($state) ?>">
        <div class="settings-fact">
            <dt class="settings-fact-key">Latest Release</dt>
            <dd class="settings-fact-value">
                <?php if ($state === 'available'): ?>
                    <code><?= ViewEscape::escape($latestVersion) ?></code>
                    <?= Badge::html('Update available', BadgeTone::Info, icon: Icon::StatusInfo) ?>
                    <span class="settings-fact-caption">This installation runs <code><?= ViewEscape::escape($currentVersion) ?></code>. <?= $releaseNotes ?></span>
                <?php elseif ($state === 'up_to_date'): ?>
                    <?php if ($latestVersion !== ''): ?>
                        <code><?= ViewEscape::escape($latestVersion) ?></code>
                    <?php endif; ?>
                    <?= Badge::html('Up to date', BadgeTone::Accent, dot: true) ?>
                    <?php if ($runsNewer): ?>
                        <?php
                        // A build made after the newest release, such as one from a checkout,
                        // is no release, so the card names the release and says the build is newer,
                        // on a line of its own, so the badge ends the version's line.
                        ?>
                        <span class="settings-fact-caption settings-fact-caption--own-line">This installation runs <code><?= ViewEscape::escape($currentVersion) ?></code>, which is newer than the newest release. <?= $releaseNotes ?></span>
                    <?php elseif ($releaseNotes !== ''): ?>
                        <span class="settings-fact-caption"><?= $releaseNotes ?></span>
                    <?php endif; ?>
                <?php elseif ($state === 'no_release'): ?>
                    <?= Badge::html('No release listed', BadgeTone::Muted) ?>
                    <span class="settings-fact-caption">The release feed lists no release on this channel, so there is nothing newer to install.</span>
                <?php elseif ($state === 'refused'): ?>
                    <?= Badge::html('Feed refused', BadgeTone::Warning, icon: Icon::StatusWarning) ?>
                <?php elseif ($state === 'failed'): ?>
                    <?= Badge::html('Last check failed', BadgeTone::Warning, icon: Icon::StatusWarning) ?>
                    <?php if ($latestVersion !== ''): ?>
                        <?php
                        // The last successful check's finding, kept visible through a failure.
                        // UpdateStateRepository does not erase it, because a machine that lost
                        // its network has not stopped having an update available, and hiding it
                        // here would throw that away at the template instead. The Update button
                        // stays hidden, because applying re-reads the feed and the feed is what
                        // just failed.
                        ?>
                        <span class="settings-fact-caption">The last successful check found <code><?= ViewEscape::escape($latestVersion) ?></code>, and this installation runs <code><?= ViewEscape::escape($currentVersion) ?></code>. <?= $releaseNotes ?></span>
                    <?php endif; ?>
                <?php else: ?>
                    <?= Badge::html('Not checked yet', BadgeTone::Muted) ?>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <?php
                    // Shown in full rather than as "something went wrong". The reasons are
                    // things an operator can act on, such as a wrong URL, an unreachable
                    // host, or a feed whose schema this build is too old to read, and none
                    // of them are guessable from a generic sentence.
                    ?>
                    <span class="settings-fact-caption settings-row-desc--warn"><?= OptionName::marked($error) ?></span>
                <?php endif; ?>
            </dd>
        </div>

        <div class="settings-fact">
            <dt class="settings-fact-key">Channel</dt>
            <dd class="settings-fact-value">
                <code><?= ViewEscape::escape($channel) ?></code>
                <?php if ($state === 'no_release' && $channelPin !== ''): ?>
                    <span class="settings-fact-caption">Set <?= OptionName::html('Update Channel') ?> on the <?= $updateChannelLink ?> page to <?= OptionName::html('Automatic') ?> to follow this build's own channel.</span>
                <?php else: ?>
                    <span class="settings-fact-caption"><?= OptionName::html('Update Channel') ?> on the <?= $updateChannelLink ?> page chooses it.</span>
                <?php endif; ?>
            </dd>
        </div>

        <div class="settings-fact">
            <dt class="settings-fact-key">Last Checked</dt>
            <dd class="settings-fact-value">
                <?php if ($checkedAt === ''): ?>
                    Never
                <?php else: ?>
                    <?= $dateFormatter !== null ? $dateFormatter->eventHtml($checkedAt) : ViewEscape::escape($checkedAt) ?>
                <?php endif; ?>
            </dd>
        </div>

        <div class="settings-fact">
            <dt class="settings-fact-key">Scheduled Check</dt>
            <dd class="settings-fact-value">
                <?php if ($dailyCheck === null): ?>
                    Unknown
                <?php elseif ($dailyCheck->enabled): ?>
                    <?= ViewEscape::escape($dailyCheck->cadence()->describe()) ?>
                <?php else: ?>
                    Turned off
                <?php endif; ?>
                <span class="settings-fact-caption">The <?= AppLink::html(SettingsDestination::SystemSchedules) ?> page changes when this check runs or turns it off. Tabularr also asks when you choose <?= OptionName::html('Check Now') ?> and when you start an update.</span>
            </dd>
        </div>

        <div class="settings-fact">
            <dt class="settings-fact-key">What It Sends</dt>
            <dd class="settings-fact-value">
                <span class="settings-fact-caption">The request names no version, account, or library, and <?= ViewEscape::escape($feedHost) ?> sees only the internet address it comes from. <?= LearnMore::html(HelpSubject::Privacy->topic(), $helpTopics ?? null) ?></span>
            </dd>
        </div>

        <?php if ($refusal !== '' || $oldMacApp !== null): ?>
            <div class="settings-fact">
                <dt class="settings-fact-key">Last Update</dt>
                <dd class="settings-fact-value">
                    <?php if ($refusal !== ''): ?>
                        <?php
                        // It outlives the run that failed, because Setup may stop the app before it
                        // refuses, and the app starts again with no run to say so.
                        ?>
                        <span class="settings-fact-caption settings-row-desc--warn"><?= ViewEscape::escape($refusal) ?></span>
                    <?php endif; ?>
                    <?php if ($oldMacApp !== null): ?>
                        <?php // No refusal: the update worked, and this is read from the disk, so it goes once the folder does.?>
                        <div class="settings-fact-caption status-old-app" data-old-mac-app>
                            <p>Tabularr was updated, but the old version, <?= ViewEscape::escape($oldMacApp->version) ?>, could not be deleted, because another account on this Mac installed it. It is still in <?= $oldMacApp->parent === '/Applications' ? 'the Applications folder' : '<code>' . ViewEscape::shownPath($oldMacApp->parent) . '</code>' ?> as the hidden folder <code><?= ViewEscape::name($oldMacApp->name) ?></code>, which Tabularr does not use. To delete it on the Mac:</p>
                            <ol class="status-old-app__steps">
                                <?php if ($oldMacApp->parent === '/Applications'): ?>
                                    <li>Click the desktop, and then choose <?= OptionName::html(SettingsPath::of('Go', 'Applications')) ?> in the menus at the top of the screen.</li>
                                <?php else: ?>
                                    <li>Click the desktop, choose <?= OptionName::html(SettingsPath::of('Go', 'Go to Folder')) ?> in the menus at the top of the screen, type <code><?= ViewEscape::shownPath($oldMacApp->parent) ?></code>, and press Return.</li>
                                <?php endif; ?>
                                <li>Press Cmd+Shift+Period, which shows hidden folders.</li>
                                <li>Drag <code><?= ViewEscape::name($oldMacApp->name) ?></code> to the Trash. The Mac asks for the name and password of an administrator.</li>
                                <li>Press Cmd+Shift+Period again, which hides them.</li>
                            </ol>
                        </div>
                    <?php endif; ?>
                </dd>
            </div>
        <?php endif; ?>
    </dl>

    <div class="settings-facts-actions">
        <?php if ($state === 'available' && $beforeYouUpdate !== []): ?>
            <?php
            // Above the buttons, so what a newer version asks a person to do first is read before
            // anything installs it, as the release notes' Before You Update section says it.
            ?>
            <div class="status-update-before">
                <p class="status-update-before__title">Before You Update</p>
                <ul class="status-update-before__list">
                    <?php foreach ($beforeYouUpdate as $asked): ?>
                        <li><?= ViewEscape::escape($asked) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($releaseNotes !== ''): ?>
                    <p class="settings-fact-caption">The release notes say what to do for each. <?= $releaseNotes ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="settings-facts-buttons">
            <?php if ($canApply): ?>
                <?php
                // hx-confirm, because the ordinary path is not undoable by pressing it
                // again: it stops the app, replaces the program files and starts it again.
                // Every installation that can do that names the button Install Update, and
                // the sentence under the buttons says how it does it there. On a Windows
                // service that is not an administrator, the confirmation says that a person
                // signed in to Windows allows the installer at the tray icon.
                ?>
                <button type="button"
                        class="btn btn--primary"
                        data-update-action="apply"
                        hx-post="/partials/settings/apply-update"
                        hx-confirm="<?= ViewEscape::escape(($beforeYouUpdate !== [] ? 'Read Before You Update on this card first. ' : '') . 'Download and install ' . $latestVersion . '? '
                            . ($throughTray ? 'A person signed in to Windows allows the installer at the Tabularr tray icon, and then ' : '') . 'Tabularr stops, updates, and restarts.') ?>"
                        data-confirm-title="Install Update"
                        data-confirm-variant="warning"
                        data-confirm-ok="Install"
                        hx-target="#update-status"
                        hx-swap="outerHTML">
                    Install Update
                </button>
            <?php endif; ?>

            <button type="button"
                    class="btn"
                    data-update-action="check"
                    data-setting-key="updates.checks"
                    data-setting-section="updates"
                    hx-post="/partials/settings/check-update"
                    hx-target="#update-status"
                    hx-swap="outerHTML">
                Check Now
            </button>
        </div>

        <?php if ($state === 'available' && $canApply && $installSentence !== ''): ?>
            <p class="settings-fact-caption" data-update-does><?= OptionName::marked($installSentence) ?></p>
        <?php endif; ?>


        <?php if ($state === 'available' && !$canApply && $manualUpdate !== null): ?>
            <?php
            // A release exists but this installation cannot install it from here,
            // because a package updates through its package manager and a container
            // by pulling a new image. The alternative is hiding the news or offering a
            // button that cannot work.
            ?>
            <p class="settings-fact-caption"><?= InstallInstructionPresenter::html($manualUpdate) ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>
