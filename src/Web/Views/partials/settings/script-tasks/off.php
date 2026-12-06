<?php
declare(strict_types=1);

use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\RestartEffect;
use App\Web\Presenters\ScriptTaskInstall;
use App\Web\Presenters\ViewEscape;

/**
 * The Script Tasks settings page while `script_tasks_enabled` is off: the warning, and the
 * steps a person at the server takes to turn them on. It reads no file of the tasks folder.
 *
 * The steps are this install's own. Docker shows one list for a folder and one for a volume,
 * and `app/settings-script-tasks` swaps them. Restart is the system menu's own, so the menu's
 * confirmation is the one it asks, and an install that nothing supervises has no button.
 *
 * Variables injected by ScriptTaskController:
 * @var ScriptTaskInstall $install
 * @var string $configJsonPath config.json, as the user reads it
 * @var string $dataRoot the data root, as the user reads it
 * @var bool $canRestart whether the system menu offers Restart
 */

/** @var ScriptTaskInstall $install */
$configJsonPath = Cast::toString($configJsonPath ?? '');
$dataRoot = Cast::toString($dataRoot ?? '');
$canRestart = (bool) ($canRestart ?? false);

$shellSections = [
    'turn-on' => [
        'title' => 'Turn on Script Tasks',
        'icon' => Icon::ScriptTasksPage,
        'description' => 'Script tasks are off, and only someone who can edit config.json on the server can turn them on.',
        'tag' => $install->label(),
        'help' => HelpSubject::ScriptTasksOff->topic(),
    ],
];
require __DIR__ . '/../_shell.php';
/** @var callable(string, string=): string $sectionHead */

// A text between backticks is code, and each line is a command or a line of the file with the
// label of its copy button.
$volumeText = 'The file is inside a Docker volume. This copies it out, and any text editor opens it.';
$open = [
    'title' => 'Open config.json',
    'text'  => match ($install) {
        ScriptTaskInstall::LinuxPackage    => "Run this in a terminal on the server. It asks for an administrator's password.",
        ScriptTaskInstall::Docker          => "The file is in the folder mounted at `$dataRoot`, which is `data` beside compose.yaml in the install guide. Run this beside compose.yaml, with `sudo` when `PUID` names another account.",
        ScriptTaskInstall::DockerDesktop   => $volumeText,
        ScriptTaskInstall::Podman          => 'The file is inside the `tabularr-data` volume. Run this in a terminal on the server, as the account that runs the container.',
        ScriptTaskInstall::WindowsService  => 'Run this in PowerShell opened as administrator.',
        ScriptTaskInstall::TabularrDesktop => 'Run this in PowerShell. The file opens under your own account.',
        ScriptTaskInstall::Mac             => 'Run this in Terminal. The file is in your own Library folder, so no administrator is needed.',
        ScriptTaskInstall::Other           => 'Open this file on the server, with an account that can change it.',
    },
    'lines' => [$install->openCommand($configJsonPath)],
    'copy'  => $install === ScriptTaskInstall::Other ? 'Copy path' : 'Copy command',
    'button' => false,
];
$change = [
    'title' => 'Change the Setting',
    'text'  => 'Under `global_config`, find the `script_tasks_enabled` line, change it to this, and save the file. If the line is missing, add it as the first one there.',
    'lines' => ['"script_tasks_enabled": true,'],
    'copy'  => 'Copy line',
    'button' => false,
];
$restart = [
    'title' => 'Restart Tabularr',
    'text'  => 'The change applies once Tabularr restarts. ' . ($canRestart ? RestartEffect::onTasksFromButton(HostPlatform::current(), 'the Restart button on the right') : 'Stop Tabularr, and start it again the same way it was started.'),
    'lines' => [],
    'copy'  => '',
    'button' => $canRestart,
];
$copyOut = ['title' => 'Open config.json', 'text' => $volumeText, 'lines' => [ScriptTaskInstall::copyOutCommand($configJsonPath)], 'copy' => 'Copy command', 'button' => false];
$copyBack = [
    'title' => 'Copy It Back and Restart',
    'text'  => "These copy the file back, restart the container, which gives the file back to Tabularr's account, and delete the copy, which holds Tabularr's keys. Running tasks are interrupted.",
    'lines' => ScriptTaskInstall::copyBackCommands($configJsonPath),
    'copy'  => 'Copy command',
    'button' => false,
];
$lists = ['folder' => [$open, $change, $install === ScriptTaskInstall::DockerDesktop ? $copyBack : $restart]];
if ($install === ScriptTaskInstall::Docker) {
    $lists['volume'] = [$copyOut, $change, $copyBack];
}

$choice = '';
if ($install === ScriptTaskInstall::Docker) {
    $choice = '<div class="segmented-control segmented-control--sm" role="radiogroup" aria-label="Where ' . ViewEscape::escape($dataRoot) . ' is kept">'
        . '<input type="radio" class="segmented-control__input" id="script-tasks-data-folder" name="script-tasks-data" value="folder" data-action-change="script-tasks.show-steps" checked><label class="segmented-control__item" for="script-tasks-data-folder">Folder</label>'
        . '<input type="radio" class="segmented-control__input" id="script-tasks-data-volume" name="script-tasks-data" value="volume" data-action-change="script-tasks.show-steps"><label class="segmented-control__item" for="script-tasks-data-volume">Volume</label>'
        . '</div>';
}
?>
<div class="settings-page">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Script Tasks</h1>
            <p class="settings-header-sub">Tasks added as PHP files, which run like any other task once switched on.</p>
        </div>
    </header>

    <div class="settings-page-main">
        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning) ?>
            <span>A script task runs as Tabularr's own account and can read, change, or delete anything Tabularr can. After this, each script still needs its own switch turned on.</span>
        <?= Callout::close() ?>
        <section class="settings-section" id="turn-on">
            <?= $sectionHead('turn-on', $choice) ?>
            <div class="card">
                <?php foreach ($lists as $kind => $steps): ?>
                    <ol class="script-tasks-steps" data-script-tasks-steps="<?= ViewEscape::escape($kind) ?>"<?= $kind === 'folder' ? '' : ' hidden' ?>>
                        <?php foreach ($steps as $index => $step): ?>
                            <li class="script-tasks-step">
                                <span class="script-tasks-step-number" aria-hidden="true"><?= (int) ($index + 1) ?></span>
                                <div class="script-tasks-step-text">
                                    <strong><?= ViewEscape::escape($step['title']) ?></strong>
                                    <p><?php foreach (explode('`', $step['text']) as $position => $part): ?><?php if ($position % 2 === 1): ?><code class="script-tasks-key"><?= ViewEscape::escape($part) ?></code><?php else: ?><?= ViewEscape::escape($part) ?><?php endif; ?><?php endforeach; ?></p>
                                    <?php foreach ($step['lines'] as $line): ?>
                                        <div class="script-tasks-command"><code><?= ViewEscape::escape($line) ?></code>
                                            <button type="button" class="btn btn--icon btn--xs btn--quiet" data-tooltip="<?= ViewEscape::escape($step['copy']) ?>" aria-label="<?= ViewEscape::escape($step['copy']) ?>"
                                                    data-action="clipboard.copy" data-copy-text="<?= ViewEscape::escape($line) ?>">
                                                <i class="<?= Icon::CopyOutline->classes() ?>" aria-hidden="true"></i>
                                            </button></div>
                                    <?php endforeach; ?>
                                </div>
                                <?php if ($step['button']): ?>
                                    <div class="script-tasks-step-side">
                                        <button type="button" class="btn btn--ghost" data-action="system.restart"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Restart</button>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
</div>
