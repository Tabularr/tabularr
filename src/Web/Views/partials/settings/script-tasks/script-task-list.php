<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The Script Tasks section of the Script Tasks settings page, rendered into
 * `#script-tasks-list` and again after every write and every `script_tasks.updated` event.
 *
 * One `.data-table` in a flush card, one row per file. A row is `.script-tasks-row` with
 * `data-script-*` attributes, which `app/settings-script-tasks` reads for its switch, its
 * confirmation and Remove. A file without an answer for its fingerprint shows as being
 * checked, a refused file shows its check's error, and a Changed row lists what changed.
 * A row that does not run and asks nothing of the user fades.
 *
 * Variables injected by ScriptTaskController, each row in the shape ScriptTaskRowPresenter builds:
 * @var list<array{fileName: string, label: string, key: string, description: string, state: string, tone: \App\Web\Presenters\StateDotTone, error: string, note: string, quiet: bool, checking: bool, on: bool, canSwitch: bool, needsConfirm: bool, sha256: string, changes: list<string>, changedArguments: string, removable: bool}> $rows
 * @var string $error
 */

/** @var list<array{fileName: string, label: string, key: string, description: string, state: string, tone: \App\Web\Presenters\StateDotTone, error: string, note: string, quiet: bool, checking: bool, on: bool, canSwitch: bool, needsConfirm: bool, sha256: string, changes: list<string>, changedArguments: string, removable: bool}> $rows */
$rows = is_array($rows ?? null) ? $rows : [];
$error = Cast::toString($error ?? '');

require __DIR__ . '/_sections.php';
/** @var callable(string, string=): string $sectionHead */
?>
<?php if ($error !== ''): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert']) ?>
        <span><?= OptionName::marked($error) ?></span>
    <?= Callout::close() ?>
<?php endif; ?>

<section class="settings-section" id="script-tasks">
    <?= $sectionHead('script-tasks') ?>
    <div class="card card--flush">
        <?php if ($rows === []): ?>
            <p class="data-table-caption">No script tasks yet. Put a PHP file that declares a task in the tasks folder, and it appears here within a minute. <?= LearnMore::html(HelpSubject::WritingAScriptTask->topic(), $helpTopics ?? null) ?></p>
        <?php else: ?>
            <table class="data-table data-table--share data-table--lg data-table--inset">
                <thead>
                <tr>
                    <th class="script-tasks-task">Task</th>
                    <th class="script-tasks-file settings-col-wide">File</th>
                    <th class="data-table__fit">Key</th>
                    <th class="script-tasks-cell-state">State</th>
                    <th class="data-table__fit">On</th>
                    <th class="data-table__actions"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $name = $row['label'] !== '' ? $row['label'] : $row['fileName']; ?>
                    <tr id="script-task-<?= ViewEscape::escape(hash('xxh3', $row['fileName'])) ?>" class="script-tasks-row <?= $row['quiet'] ? 'is-disabled' : '' ?>"
                        data-script-file="<?= ViewEscape::escape($row['fileName']) ?>"
                        data-script-label="<?= ViewEscape::escape($name) ?>"
                        data-script-sha256="<?= ViewEscape::escape($row['sha256']) ?>"
                        data-script-confirm="<?= $row['needsConfirm'] ? '1' : '0' ?>">
                        <td class="data-table__fill script-tasks-task">
                            <span class="data-table__line"<?= ValueTitle::attribute($name === $row['fileName'] ? $name : $name . ' (' . $row['fileName'] . ')') ?>><span class="script-tasks-name"><?= ViewEscape::name($name) ?></span></span>
                            <?php if ($row['description'] !== ''): ?>
                                <span class="data-table__line data-table__muted"<?= ValueTitle::attribute($row['description']) ?>><?= OptionName::marked($row['description']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fill data-table__muted script-tasks-file settings-col-wide"<?= ValueTitle::attribute($row['fileName']) ?>><?= ViewEscape::name($row['fileName']) ?></td>
                        <td class="data-table__fit">
                            <?php if ($row['key'] !== ''): ?>
                                <?= Badge::html($row['key'], BadgeTone::Muted, small: true, mono: true) ?>
                            <?php else: ?>
                                <span class="data-table__none">None</span>
                            <?php endif; ?>
                        </td>
                        <td class="script-tasks-cell-state">
                            <span class="data-table__line"><span class="script-tasks-state"><?= StateDot::html($row['tone']) ?><?= ViewEscape::escape($row['checking'] ? 'Checking' : $row['state']) ?></span></span>
                            <?php if ($row['error'] !== '' && !$row['checking']): ?>
                                <span class="data-table__line"><span class="script-tasks-problem"><?= OptionName::marked($row['error']) ?></span></span>
                            <?php endif; ?>
                            <?php if ($row['note'] !== ''): ?>
                                <span class="data-table__line data-table__muted"><?= OptionName::marked($row['note']) ?></span>
                            <?php endif; ?>
                            <?php foreach ($row['changes'] as $change): ?>
                                <span class="data-table__line"><span class="script-tasks-problem"><?= ViewEscape::escape($change) ?></span></span>
                            <?php endforeach; ?>
                            <?php if ($row['changedArguments'] !== ''): ?>
                                <span class="data-table__line"><span class="script-tasks-problem">The new version declares a different <?= ViewEscape::escape($row['changedArguments']) ?> in <span class="script-tasks-token">#[Task]</span>.</span></span>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__fit">
                            <?php if ($row['canSwitch']): ?>
                                <?= ToggleSwitch::html($row['on'], [
                                    'data-action-change' => 'script-tasks.toggle',
                                    'aria-label'         => 'Switch on ' . $name,
                                ], small: true) ?>
                            <?php endif; ?>
                        </td>
                        <td class="data-table__actions">
                            <?php if ($row['removable']): ?>
                                <button type="button" class="btn btn--danger-quiet btn--xs" data-action="script-tasks.remove">Remove</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</section>
