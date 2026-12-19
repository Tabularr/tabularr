<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Events\EventDomain;
use App\Core\Events\EventEntry;
use App\Core\Models\LogLevel;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\DataTable;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * One page of the event history, GET /settings/events/table.
 *
 * It fills `#events-table` on Settings → Events as the shell's table
 * (docs/SETTINGS_UI.md): the time, the level, the area as a tag, the message on
 * one line, the repeat count of a coalesced row and a chevron. Color belongs to the level
 * alone, so a warning or an error wears a toned badge, an info row leaves the cell empty,
 * and the area is the plain badge. The message is a button that opens the detail row
 * under it, which carries the whole message and its origin. The area column leaves below
 * 960px. Each column but the message reserves in its head the widest value it can show, so
 * the columns keep their widths from page to page. The foot is the shared pager. A read
 * that failed shows `$readProblem` as an alert in place of the rows, because the sentence for
 * an empty list would tell a person the search looked and found nothing.
 *
 * @param list<EventEntry> $rows
 * @param int $total
 * @param int $page
 * @param int $perPage
 * @param int $totalPages
 * @param bool $filtered
 * @param string $readProblem Why the events could not be read, or '' when the read worked.
 * @var DateFormatter $dateFormatter
 */


/** @var list<EventEntry> $rows */
$rows = $rows ?? [];
$total = Cast::toInt($total ?? 0);
$page = Cast::toInt($page ?? 1);
$perPage = Cast::toInt($perPage ?? SettingsRegistry::EVENTS_DEFAULT_PER_PAGE);
$totalPages = Cast::toInt($totalPages ?? 1);
$filtered = (bool) ($filtered ?? false);
$readProblem = Cast::toString($readProblem ?? '');
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = isset($dateFormatter) && $dateFormatter instanceof DateFormatter ? $dateFormatter : null;
$areaBadges = [];
foreach (EventDomain::cases() as $domain) {
    $areaBadges[$domain->label()] = BadgeTone::Neutral;
}
?>
<?php if ($readProblem !== ''): ?>
    <div class="data-table-caption">
        <?= Callout::html(ViewEscape::escape($readProblem), CalloutTone::Danger, Icon::ErrorAlert, small: true, attributes: ['role' => 'alert']) ?>
    </div>
<?php elseif ($rows === []): ?>
    <p class="data-table-caption">
        <?= $filtered ? 'No events match these filters.' : 'No events yet.' ?>
    </p>
<?php else: ?>
    <table class="data-table data-table--share data-table--log data-table--inset data-table--sticky">
        <thead>
            <tr>
                <th class="data-table__fit">Time<?= DataTable::reserve($dateFormatter?->widestEventTimes() ?? []) ?></th>
                <th class="data-table__fit">Level<?= DataTable::reserveBadges(['Warning' => BadgeTone::Warning, 'Error' => BadgeTone::Danger]) ?></th>
                <th class="data-table__fit settings-col-standard">Area<?= DataTable::reserveBadges($areaBadges) ?></th>
                <th>Event</th>
                <th class="data-table__num"><?= DataTable::reserveBadges(['×' . CountFormatter::format(99999) => BadgeTone::Neutral]) ?></th>
                <th class="data-table__fit"></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $entry): ?>
                <?php
                $detailId = 'event-detail-' . Cast::toString($entry->id ?? 0);
                $type = $entry->eventType();
                $level = LogLevel::tryFrom($entry->level);
                $when = $dateFormatter !== null
                    ? $dateFormatter->eventHtml($entry->createdAt)
                    : ViewEscape::escape($entry->createdAt);
                $lastWhen = $dateFormatter !== null
                    ? $dateFormatter->eventHtml($entry->lastAt)
                    : ViewEscape::escape($entry->lastAt);
                ?>
                <tr id="event-<?= (int) $entry->id ?>">
                    <td class="data-table__fit data-table__muted"><?= $when ?></td>
                    <td class="data-table__fit">
                        <?php if ($level === LogLevel::Error): ?>
                            <?= Badge::html('Error', BadgeTone::Danger) ?>
                        <?php elseif ($level === LogLevel::Warning): ?>
                            <?= Badge::html('Warning', BadgeTone::Warning) ?>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit settings-col-standard">
                        <?= Badge::html($type?->domain()->label() ?? 'Health') ?>
                    </td>
                    <td class="data-table__fill events-event">
                        <button type="button" class="events-message" data-event-toggle aria-expanded="false" aria-controls="<?= ViewEscape::escape($detailId) ?>"
                                data-tooltip="<?= ViewEscape::escape($entry->message) ?>">
                            <span class="events-message-text"><?= OptionName::marked($entry->message) ?></span>
                        </button>
                    </td>
                    <td class="data-table__num">
                        <?php if ($entry->repeatCount > 1): ?>
                            <?= Badge::html('×' . CountFormatter::format($entry->repeatCount), attributes: ['data-tooltip' => 'Occurrences']) ?>
                        <?php endif; ?>
                    </td>
                    <td class="data-table__fit data-table__muted">
                        <button type="button" class="btn btn--icon btn--quiet" data-event-toggle="chevron"
                                aria-expanded="false" aria-controls="<?= ViewEscape::escape($detailId) ?>"
                                aria-label="Show event details">
                            <i class="<?= Icon::ExpandRow->classes() ?> events-message-chevron" aria-hidden="true"></i>
                        </button>
                    </td>
                </tr>
                <?php // The detail row spans the table, because it is the open state of the row
                      // above rather than a row of columns.?>
                <tr id="<?= ViewEscape::escape($detailId) ?>" class="data-table__detail" hidden>
                    <td colspan="6">
                        <dl class="events-detail">
                            <dt>Message</dt>
                            <dd><?= OptionName::marked($entry->message) ?></dd>
                            <dt>Event</dt>
                            <dd><?= ViewEscape::escape($type?->label() ?? $entry->type) ?></dd>
                            <?php if ($entry->repeatCount > 1): ?>
                                <dt>First seen</dt>
                                <dd><?= $when ?></dd>
                                <dt>Last seen</dt>
                                <dd><?= $lastWhen ?></dd>
                            <?php endif; ?>
                            <?php if ($entry->origin !== null): ?>
                                <dt>Origin</dt>
                                <dd><?= ViewEscape::escape($entry->origin) ?></dd>
                            <?php endif; ?>
                            <dt>Source</dt>
                            <dd><?= ViewEscape::escape($entry->sourceTag) ?>:<?= ViewEscape::escape(Cast::toString($entry->pid)) ?></dd>
                            <?php if ($entry->jobId !== null): ?>
                                <dt>Task</dt>
                                <dd><?= Badge::html('Task #' . (int) $entry->jobId, BadgeTone::Accent, icon: Icon::Tasks, attributes: [
                                    'href' => AppLink::url(AppDestination::Tasks, query: ['job' => $entry->jobId]),
                                    'data-tooltip' => 'Open this task in the task monitor',
                                ], tag: 'a') ?></dd>
                            <?php endif; ?>
                        </dl>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    $rangeStart = (($page - 1) * $perPage) + 1;
    $rangeEnd = min($page * $perPage, $total);
    $pageSizeOptions = [];
    foreach (SettingsRegistry::SETTINGS_TABLE_PAGE_SIZES as $size) {
        $pageSizeOptions[] = ['value' => (string) $size, 'label' => (string) $size];
    }
    $pagination = [
        'id' => 'events-pagination',
        'ariaLabel' => 'Event pages',
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'totalPages' => $totalPages,
        'rangeStart' => $rangeStart,
        'rangeEnd' => $rangeEnd,
        'itemSingular' => 'event',
        'itemPlural' => 'events',
        'pageSizeOptions' => $pageSizeOptions,
        'pageSizeName' => 'per_page',
        'pageSizeComboId' => 'events-page-size',
        'pageSizeAttributes' => [
            'hx-get' => '/settings/events/table',
            'hx-target' => '#events-table',
            'hx-include' => '#events-filters',
            'hx-trigger' => 'change',
            'hx-vals' => '{"page":"1"}',
        ],
        'pageAttributes' => [
            'hx-get' => '/settings/events/table?page={page}',
            'hx-target' => '#events-table',
            'hx-include' => '#events-filters',
        ],
    ];
    require __DIR__ . '/pagination.php';
    ?>
<?php endif; ?>
