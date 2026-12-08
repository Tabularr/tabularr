<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\SearchField;
use App\Web\Presenters\ViewEscape;

/**
 * Event History section of the Events settings page: the severity, area and search
 * filters in the table toolbar, and the table under them. The card is `#events-filters`,
 * the container every request includes, so the filters and the pager's rows-per-page
 * travel with each fetch. The table fetches `/settings/events/table` on the `refresh`
 * event `app/events-page` fires when new events arrive, and the Refresh button in the
 * section header appears when they arrive while a filter is set. The card holds no field
 * of the page form. All variables and closures below are inherited from the page.
 *
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var list<array{value: string, label: string}> $levelOptions
 * @var list<array{value: string, label: string}> $domainOptions
 * @var string $minLevel
 * @var string $domain
 * @var string $search
 */


/** @var string $historyActionsHtml The Refresh button of the section header, built below. */
ob_start();
?>
<button type="button" id="events-refresh" class="btn btn--sm btn--primary" data-recheck="events-table" hidden
        hx-get="/settings/events/table" hx-target="#events-table" hx-include="#events-filters"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh</button>
<?php
$historyActionsHtml = Cast::toString(ob_get_clean());
?>
<section class="settings-section" id="history">
    <?= $sectionHead('history', $historyActionsHtml) ?>
    <div id="events-filters" class="card card--flush card--clip" data-settings-form-exclude>
        <div class="list-toolbar list-toolbar--inset list-toolbar--pinned">
            <div id="events-filter-level" data-tooltip="Severity"
                 data-combo="<?= ViewEscape::jsonAttribute(['name' => 'level', 'options' => $levelOptions, 'value' => $minLevel, 'className' => 'combobox--sm']) ?>"
                 hx-get="/settings/events/table" hx-target="#events-table" hx-include="#events-filters" hx-trigger="change"></div>
            <div id="events-filter-domain" data-tooltip="Area"
                 data-combo="<?= ViewEscape::jsonAttribute(['name' => 'domain', 'options' => $domainOptions, 'value' => $domain, 'className' => 'combobox--sm']) ?>"
                 hx-get="/settings/events/table" hx-target="#events-table" hx-include="#events-filters" hx-trigger="change"></div>
            <?= SearchField::open(small: true) ?>
            <input id="events-filter-q" class="search-field-input" type="search" name="q" value="<?= ViewEscape::escape($search) ?>" placeholder="Search events…"
                   aria-label="Search events" autocomplete="off"
                   hx-get="/settings/events/table" hx-target="#events-table" hx-include="#events-filters"
                   hx-trigger="input changed delay:400ms, search">
            <?= SearchField::close() ?>
        </div>
        <?php // data-live-morph patches each refresh in place, so a live event draws only the new rows,
        // and app/events-page opens again the details the person opened.?>
        <div id="events-table" data-live-morph
             hx-get="/settings/events/table"
             hx-target="this" hx-disinherit="hx-target" hx-trigger="refresh"
             hx-include="#events-filters"
             hx-swap="innerHTML">
            <?php require __DIR__ . '/../../events-table.php'; ?>
        </div>
    </div>
</section>
