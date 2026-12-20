<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * The files of one group of folder events, as items of its list. A group with more ends in an
 * item that swaps itself for the next page.
 *
 * @param string $path Canonical folder path.
 * @param string $key The group's key.
 * @param list<array{old: string, name: string, detail: string}> $lines
 * @param int $next_offset Where the next page starts, or 0 when nothing follows.
 * @param int $remaining How many files follow this page.
 */

$path = Cast::toString($path ?? '');
$key = Cast::toString($key ?? '');
$lines = $lines ?? [];
/** @var list<array{old: string, name: string, detail: string}> $lines */
$nextOffset = Cast::toInt($next_offset ?? 0);
$remaining = Cast::toInt($remaining ?? 0);
?>
<?php foreach ($lines as $line): ?>
    <li class="history-event-line">
        <?php if ($line['old'] !== ''): ?>
            <span class="history-event-name history-event-name--old"<?= ValueTitle::attribute($line['old']) ?>><?= ViewEscape::escape($line['old']); ?></span>
        <?php endif; ?>
        <span class="history-event-name"<?= ValueTitle::attribute($line['name']) ?>><?php if ($line['old'] !== ''): ?><i class="<?= Icon::ChangedTo->classes(); ?>" aria-label="became"></i><?php endif; ?><?= ViewEscape::name($line['name']); ?></span>
        <?php if ($line['detail'] !== ''): ?>
            <span class="history-event-name history-event-name--old"><?= OptionName::marked($line['detail']); ?></span>
        <?php endif; ?>
    </li>
<?php endforeach; ?>
<?php if ($nextOffset > 0): ?>
    <li>
        <button type="button" class="btn btn--sm"
                hx-get="<?= ViewEscape::escape('/partials/history/folder/events/files?path=' . rawurlencode($path) . '&key=' . rawurlencode($key) . '&offset=' . $nextOffset); ?>"
                hx-target="closest li"
                hx-swap="outerHTML">Show <?= ViewEscape::escape(CountFormatter::format(min($remaining, SettingsRegistry::FOLDER_EVENTS_FILE_PAGE))); ?> More Files</button>
    </li>
<?php endif; ?>
