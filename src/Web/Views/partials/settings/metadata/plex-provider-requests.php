<?php
declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use App\Web\Presenters\ViewEscape;

/**
 * The Recent Requests list of the Custom Metadata Provider for Plex section,
 * GET /partials/settings/plex-provider/requests: the server and outcome filters, one page of the
 * requests Plex made, newest first, and the pager. A filter or a page swaps the whole list.
 *
 * A request that came from the address of a Plex Tabularr has a connection to is named as that
 * connection is. Any other request is named by what it called itself, which anyone can claim, and
 * says that it did not come from a connection's address while Tabularr has a Plex connection.
 *
 * @var list<ProviderRequestRow> $rows
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var array<string, string> $connections The name of each connected Plex, by its connection's key.
 * @var list<array{value: string, label: string}> $serverOptions
 * @var list<array{value: string, label: string}> $outcomeOptions
 * @var string $server
 * @var string $outcome
 * @var string $problem Why the requests could not be read, or ''.
 * @var DateFormatter|null $dateFormatter
 */
/** @var list<ProviderRequestRow> $rows */
$rows = $rows ?? [];
$total = (int) ($total ?? 0);
$page = (int) ($page ?? 1);
$perPage = max(1, (int) ($perPage ?? 25));
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var array<string, string> $connections */
$connections = $connections ?? [];
$swap = ['hx-get' => '/partials/settings/plex-provider/requests', 'hx-target' => '#plex-provider-requests-list', 'hx-swap' => 'innerHTML', 'hx-include' => '#plex-provider-requests-filters'];
$totalPages = max(1, (int) ceil($total / $perPage));
?>
<div id="plex-provider-requests-filters" class="list-toolbar">
    <div id="plex-provider-requests-server" data-tooltip="Server"
         data-combo="<?= ViewEscape::jsonAttribute(['name' => 'server', 'options' => $serverOptions ?? [], 'value' => $server ?? '', 'className' => 'combobox--sm']) ?>"
         hx-get="/partials/settings/plex-provider/requests" hx-target="#plex-provider-requests-list" hx-include="#plex-provider-requests-filters" hx-trigger="change"></div>
    <div id="plex-provider-requests-outcome" data-tooltip="Outcome"
         data-combo="<?= ViewEscape::jsonAttribute(['name' => 'outcome', 'options' => $outcomeOptions ?? [], 'value' => $outcome ?? '', 'className' => 'combobox--sm']) ?>"
         hx-get="/partials/settings/plex-provider/requests" hx-target="#plex-provider-requests-list" hx-include="#plex-provider-requests-filters" hx-trigger="change"></div>
    <button type="button" class="btn btn--sm" data-recheck="plex-provider-requests" hx-get="/partials/settings/plex-provider/requests" hx-target="#plex-provider-requests-list" hx-include="#plex-provider-requests-filters"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh</button>
</div>
<?php if (($problem ?? '') !== ''): ?>
    <p class="field-help"><?= ViewEscape::escape((string) $problem) ?></p>
<?php elseif ($rows === []): ?>
    <p class="field-help"><?= ($server ?? '') === '' && ($outcome ?? '') === '' ? 'Plex has asked Tabularr nothing in the last seven days.' : 'No request of the last seven days matches these filters.' ?></p>
<?php else: ?>
    <table class="data-table data-table--lg">
        <thead>
        <tr>
            <th>Time</th>
            <th>Server</th>
            <th>Plex Asked For</th>
            <th>Name or ID</th>
            <th>Item in Tabularr</th>
            <th>Answer</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr>
                <td class="data-table__muted"><?= ViewEscape::escape($dateFormatter?->absolute($row->askedAt) ?? (string) $row->askedAt) ?></td>
                <?php if ($row->connection !== '' && isset($connections[$row->connection])): ?>
                    <td><?= ViewEscape::escape($connections[$row->connection]) ?></td>
                <?php else: ?>
                    <td><?= ViewEscape::escape($row->server !== '' ? $row->server : 'A server with no name') ?><?= $row->connection === '' && $connections !== [] ? '<span class="data-table__muted">, not from the address of a Plex connection</span>' : '' ?></td>
                <?php endif; ?>
                <td class="data-table__wrap"><?= ViewEscape::escape($row->asked()) ?></td>
                <?php $nameOrId = $row->nameOrId(); ?>
                <td class="data-table__wrap data-table__whole<?= $nameOrId === '' ? ' data-table__muted' : '' ?>"><?= ViewEscape::escape($nameOrId !== '' ? $nameOrId : '—') ?></td>
                <td class="data-table__wrap"><?= ViewEscape::escape($row->item() !== '' ? $row->item() : '—') ?></td>
                <td class="data-table__wrap"><?= ViewEscape::escape($row->answer()) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    $pagination = [
        'id' => 'plex-provider-requests-pages',
        'ariaLabel' => 'Pages of requests',
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'totalPages' => $totalPages,
        'rangeStart' => ($page - 1) * $perPage + 1,
        'rangeEnd' => min($total, $page * $perPage),
        'itemSingular' => 'request',
        'itemPlural' => 'requests',
        'showPageSize' => false,
        'pageAttributes' => $swap + ['hx-vals' => '{"page": "{page}"}'],
    ];
    require __DIR__ . '/../../pagination.php';
    ?>
<?php endif; ?>
