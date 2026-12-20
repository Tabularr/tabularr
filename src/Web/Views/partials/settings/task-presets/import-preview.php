<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPresetImport;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The Import Preset dialog's preview, rendered into `#task-preset-import-preview` as the
 * JSON is pasted. It shows the preset the import saves, under its final name, and the
 * options left out, or why the JSON is refused.
 *
 * The root's `data-import-ready` tells `app/settings-task-presets` whether Import may save.
 *
 * Variables injected by TaskPresetPageController::importPreview():
 * @var TaskPresetImport|null $preview
 * @var list<array{label: string, value: string}> $optionRows
 * @var string $error
 */

$preview = ($preview ?? null) instanceof TaskPresetImport ? $preview : null;
/** @var list<array{label: string, value: string}> $optionRows */
$optionRows = is_array($optionRows ?? null) ? $optionRows : [];
$error = Cast::toString($error ?? '');
?>
<?php if ($preview === null): ?>
    <?= Callout::open(CalloutTone::Danger, Icon::StatusError, small: true, attributes: ['role' => 'alert', 'data-import-ready' => '0']) ?>
        <span><?= OptionName::marked($error !== '' ? $error : 'The preset JSON could not be read.') ?></span>
    <?= Callout::close() ?>
<?php else: ?>
    <div class="task-presets-import-preview" data-import-ready="1">
        <div class="card card--flush">
            <table class="data-table data-table--inset">
                <tbody>
                <tr>
                    <th scope="row" class="data-table__fit">Task</th>
                    <td><?= ViewEscape::escape($preview->taskLabel) ?></td>
                </tr>
                <tr>
                    <th scope="row" class="data-table__fit">Name</th>
                    <td>
                        <span class="data-table__line"><?= ViewEscape::name($preview->finalName) ?></span>
                        <?php if ($preview->isRenamed()): ?>
                            <span class="data-table__line data-table__muted">A preset named “<?= ViewEscape::name($preview->name) ?>” exists, so the import takes this name.</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if ($preview->description !== ''): ?>
                    <tr>
                        <th scope="row" class="data-table__fit">Description</th>
                        <td><?= OptionName::marked($preview->description) ?></td>
                    </tr>
                <?php endif; ?>
                <tr>
                    <th scope="row" class="data-table__fit">Options</th>
                    <td>
                        <?php if ($optionRows === []): ?>
                            <span class="data-table__line data-table__muted">None. The task runs with its defaults.</span>
                        <?php endif; ?>
                        <?php foreach ($optionRows as $row): ?>
                            <span class="task-presets-import-option"><?= ViewEscape::escape($row['label']) ?>: <span class="data-table__muted"><?= ViewEscape::escape($row['value']) ?></span></span>
                        <?php endforeach; ?>
                    </td>
                </tr>
                </tbody>
            </table>
        </div>
        <?php if ($preview->problems !== []): ?>
            <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                <div class="callout-body">
                    <p>The import leaves out what does not fit this version of Tabularr.</p>
                    <ul class="task-presets-import-list">
                        <?php foreach ($preview->problems as $problem): ?>
                            <li><?= ViewEscape::escape($problem) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?= Callout::close() ?>
        <?php endif; ?>
    </div>
<?php endif; ?>
