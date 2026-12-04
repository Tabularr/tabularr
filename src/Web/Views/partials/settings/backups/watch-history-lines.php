<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaServer\WatchHistory\WatchRestorePreview;
use App\Web\Presenters\ViewEscape;
use App\Web\Presenters\WatchStateText;

/**
 * What a restore would do, mark by mark, as the last dry run found it. The preview route answers it
 * out of band of the accounts.
 *
 * @var string $service The service's name.
 * @var WatchRestorePreview $preview
 */
$service = Cast::toString($service ?? '');
$groups = [
    ...($preview->total(WatchRestorePreview::LOSE) === 0 ? [] : [WatchRestorePreview::LOSE => 'Will Lose Marks']),
    WatchRestorePreview::CHANGE  => 'Will Change',
    WatchRestorePreview::LEFT    => 'Left Alone',
    WatchRestorePreview::MISSING => 'Not Found',
];
?>
<div class="field" id="watch-history-lines" hx-swap-oob="true">
    <div class="list-toolbar">
        <div class="segmented-control segmented-control--sm" role="group" aria-label="What a restore would do">
            <?php foreach ($groups as $group => $label): ?>
                <button type="button" class="segmented-control__item" aria-pressed="<?= $group === array_key_first($groups) ? 'true' : 'false' ?>" data-action="watch-history.group" data-watch-group="<?= ViewEscape::escape($group) ?>"><?= ViewEscape::escape($label) ?> <span class="segmented-control__count"><?= ViewEscape::escape(CountFormatter::format($preview->total($group))) ?></span></button>
            <?php endforeach; ?>
        </div>
    </div>
    <?php foreach (array_keys($groups) as $group): ?>
        <?php $lines = $preview->lines($group); ?>
        <div data-watch-lines="<?= ViewEscape::escape($group) ?>"<?= $group === array_key_first($groups) ? '' : ' hidden' ?>>
            <?php if ($lines === []): ?>
                <p class="data-table-caption">None.</p>
            <?php else: ?>
                <div class="data-table-stack">
                <table class="data-table data-table--sm data-table--stack">
                    <thead>
                    <tr>
                        <th>Title</th>
                        <th>Account</th>
                        <th>On <?= ViewEscape::escape($service) ?> Now</th>
                        <th>In the Save</th>
                        <th>What Happens</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($lines as $line): ?>
                        <tr>
                            <td class="data-table__wrap data-table__main"><?= ViewEscape::escape($line->label) ?></td>
                            <td data-label="Account"><?= ViewEscape::escape($line->account) ?></td>
                            <td class="data-table__muted" data-label="On <?= ViewEscape::escape($service) ?> Now"><?= ViewEscape::escape(WatchStateText::of($line->now)) ?></td>
                            <td data-label="In the Save"><?= ViewEscape::escape(WatchStateText::of($line->saved)) ?></td>
                            <td class="data-table__whole" data-label="What Happens"><?= ViewEscape::escape(WatchStateText::happens($line)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php if ($preview->total($group) > count($lines)): ?>
                    <p class="data-table-caption"><?= ViewEscape::escape('The first ' . CountFormatter::format(count($lines)) . ' of ' . CountFormatter::format($preview->total($group)) . '.') ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
