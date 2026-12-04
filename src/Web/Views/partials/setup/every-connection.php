<?php
declare(strict_types=1);

use App\Connections\Registry\ScanRequests;
use App\Core\Utils\ListWords;
use App\Web\Presenters\ConnectionChangeHelp;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupConnectionDefaults;

/**
 * The Connections step's choices for every connection at once: Scan Requests and each permission
 * a connected app offers. The step's commit or Save posts them to
 * `/setup/connections/every-connection`, which sets each connection that offers the choice.
 *
 * A choice whose connections differ says so and holds no value: no Scan Requests choice is
 * checked, and a permission's hidden field is blank, so the save keeps each connection's own
 * until the person touches it. `app/setup-connections` then blanks the note's difference. The
 * form posts only the choices that changed, so an edit made to a connection somewhere else
 * since the step opened stays unless the person changes the same choice here.
 *
 * Under Scan Requests, the warning that a connection's own dialog gives about a media server
 * that does not watch its folders follows the checked choice.
 *
 * @var array{scan: array{connections: list<array{name: string, value: ScanRequests}>, shared: ScanRequests|null, warnings: array<string, string>, example: string}|null, changes: list<array{change: \App\Connections\Registry\ConnectionChange, connections: list<string>, on: list<string>, shared: bool|null}>} $everyConnection
 */

$differs = static fn(string $id, string $text): string => '<span class="setup-row__differs" id="' . ViewEscape::escape($id) . '" data-setup-differs>'
    . '<strong>Differs by connection.</strong> <span data-setup-differs-text>' . ViewEscape::escape($text) . '</span></span>';
?>
<section class="setup-section">
    <h3 class="setup-section__title">Choices for Every Connection</h3>
    <p class="setup-section__desc">Each choice in this section sets every connection under <?= OptionName::html('Your Apps') ?> at once. To set one connection differently, use the <?= OptionName::html('Edit') ?> button on its row.</p>
    <form class="card setup-rows" data-setup-form data-setup-every-connection data-setup-changed-only data-save-url="/setup/connections/every-connection">
        <?php if ($everyConnection['scan'] !== null): ?>
            <?php $scan = $everyConnection['scan']; ?>
            <div class="setup-row" data-setup-every-row>
                <div class="setup-row__key">
                    <span class="setup-row__label" id="setup-every-scan-label">Scan Requests</span>
                    <span class="setup-row__desc" id="setup-every-scan-help">Tabularr asks <?= ViewEscape::escape(ListWords::joined(array_values(array_unique(array_column($scan['connections'], 'name'))))) ?> to scan a folder or a title again when its files change, so each shows the new files without waiting for its own scan. <?= ViewEscape::escape(ScanRequests::App->label()) ?> covers the files that Tabularr's tasks move, rename, or delete. <?= ViewEscape::escape(ScanRequests::All->label()) ?> also covers the changes that a library scan finds, <?= ViewEscape::escape($scan['example']) ?>.</span>
                    <?php if ($scan['shared'] === null): ?>
                        <?= $differs('setup-every-scan-differs', SetupConnectionDefaults::scanDifference($scan['connections'])) ?>
                    <?php endif; ?>
                    <?php if ($scan['warnings'] !== []): ?>
                        <?php $shownWarning = $scan['shared'] === null ? '' : ($scan['warnings'][$scan['shared']->value] ?? ''); ?>
                        <p class="setup-row__warning" id="setup-every-scan-warning" role="status" data-setup-scan-warning data-setup-scan-warnings="<?= ViewEscape::jsonAttribute($scan['warnings']) ?>"<?= $shownWarning === '' ? ' hidden' : '' ?>><?= ViewEscape::escape($shownWarning) ?></p>
                    <?php endif; ?>
                </div>
                <div class="setup-row__value">
                    <div class="segmented-control" role="radiogroup" aria-labelledby="setup-every-scan-label" aria-describedby="setup-every-scan-help<?= $scan['shared'] === null ? ' setup-every-scan-differs' : '' ?>">
                        <?php foreach (ScanRequests::cases() as $choice): ?>
                            <?php $choiceId = 'setup-every-scan-' . $choice->value; ?>
                            <input type="radio" class="segmented-control__input" id="<?= ViewEscape::escape($choiceId) ?>" name="scan_requests" value="<?= ViewEscape::escape($choice->value) ?>"<?= $scan['shared'] === $choice ? ' checked' : '' ?>><label class="segmented-control__item" for="<?= ViewEscape::escape($choiceId) ?>"><?= ViewEscape::escape($choice->label()) ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        <?php foreach ($everyConnection['changes'] as $row): ?>
            <?php
            $change = $row['change'];
            $rowId = 'setup-every-' . $change->value;
            ?>
            <div class="setup-row" data-setup-every-row>
                <div class="setup-row__key">
                    <span class="setup-row__label" id="<?= ViewEscape::escape($rowId) ?>-label"><?= ViewEscape::escape($change->label()) ?></span>
                    <span class="setup-row__desc" id="<?= ViewEscape::escape($rowId) ?>-help"><?= ConnectionChangeHelp::sentenceHtml($change) ?> <?= ViewEscape::escape('It applies to ' . ListWords::joined($row['connections']) . '.') ?></span>
                    <?php if ($row['shared'] === null): ?>
                        <?= $differs($rowId . '-differs', SetupConnectionDefaults::changeDifference($row['connections'], $row['on'])) ?>
                    <?php endif; ?>
                </div>
                <div class="setup-row__value">
                    <?= ToggleSwitch::html(
                        $row['shared'] === true,
                        [
                            'name'             => 'allow[' . $change->value . ']',
                            'value'            => '1',
                            'aria-labelledby'  => $rowId . '-label',
                            'aria-describedby' => $rowId . '-help' . ($row['shared'] === null ? ' ' . $rowId . '-differs' : ''),
                        ],
                        hidden: ['name' => 'allow[' . $change->value . ']', 'value' => $row['shared'] === null ? '' : '0'],
                    ) ?>
                </div>
            </div>
        <?php endforeach; ?>
    </form>
</section>
