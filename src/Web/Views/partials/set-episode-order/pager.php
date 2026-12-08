<?php

declare(strict_types=1);

/**
 * The pager under the series of the Set Episode Order in Media Servers dialog for several, the shared one,
 * which `app/set-episode-order` asks for again from GET /partials/set-episode-order/pager when a
 * person moves to another page or picks a filter. Nothing shows while every series fits one page.
 *
 * @var int $page The page shown, from 1.
 * @var int $total How many series the filter shows.
 * @var int $pageSize Series on one page.
 */
$perPage = max(1, $pageSize);
$totalPages = max(1, (int) ceil($total / $perPage));
if ($totalPages > 1) {
    $page = min(max(1, $page), $totalPages);
    $pagination = [
        'id'            => 'set-episode-order-pages',
        'ariaLabel'     => 'Pages of series',
        'page'          => $page,
        'perPage'       => $perPage,
        'total'         => $total,
        'totalPages'    => $totalPages,
        'rangeStart'    => ($page - 1) * $perPage + 1,
        'rangeEnd'      => min($total, $page * $perPage),
        'itemSingular'  => 'series',
        'itemPlural'    => 'series',
        'showPageSize'  => false,
        'pageAttributes' => ['data-action' => 'set-episode-order.page', 'data-set-order-page' => '{page}'],
    ];
    require __DIR__ . '/../pagination.php';
}
