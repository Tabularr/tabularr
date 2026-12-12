<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\EpisodeOrderController;
use App\Web\Controllers\MetadataChoicesController;
use App\Web\Controllers\ProviderMatchController;
use App\Web\Controllers\SetEpisodeOrderController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/** Metadata Matches, the detail panel's Match block, Search Match, episode orders, and the actions on each. */
final class ProviderMatchRoutes
{
    public static function register(Router $router, ProviderMatchController $controller, EpisodeOrderController $orders, MetadataChoicesController $choices, SetEpisodeOrderController $set): void
    {
        $router->get('/partials/ctx-dialog/metadata-choices', fn(Request $request): Response => $choices->dialog($request));
        $router->post('/partials/ctx-dialog/metadata-choices', fn(Request $request): Response => $choices->save($request));
        $router->post('/partials/ctx-dialog/metadata-choices/changes', fn(Request $request): Response => $choices->changes($request));
        $router->get('/metadata-matches', fn(Request $request): Response => $controller->page($request));
        $router->get('/metadata-matches/{area}', fn(Request $request): Response => $controller->area($request));
        $router->get('/partials/metadata-matches', fn(Request $request): Response => $controller->content($request));
        $router->get('/partials/metadata-matches/menu', fn(Request $request): Response => $controller->menu($request));
        $router->get('/partials/metadata-matches/refresh', fn(Request $request): Response => $controller->refresh($request));
        $router->get('/partials/ctx-dialog/metadata-matches', fn(Request $request): Response => $controller->dialog($request));
        $router->get('/partials/title/{id}/provider-match', fn(Request $request): Response => $controller->block($request));
        $router->get('/partials/title/{id}/rematch', fn(Request $request): Response => $controller->rematch($request));
        $router->post('/ui/title/{id}/provider-match', fn(Request $request): Response => $controller->confirm($request));
        $router->post('/ui/title/{id}/provider-match/clear', fn(Request $request): Response => $controller->clear($request));
        $router->post('/ui/title/{id}/provider-match/hide', fn(Request $request): Response => $controller->hide($request));
        $router->post('/ui/title/{id}/provider-match/unhide', fn(Request $request): Response => $controller->unhide($request));
        $router->post('/ui/title/{id}/not-on-provider', fn(Request $request): Response => $controller->notOnProvider($request));
        $router->post('/ui/metadata-matches/search-missing', fn(Request $request): Response => $controller->searchMissing($request));
        $router->post('/ui/moved-titles/{id}/keep-one', fn(Request $request): Response => $controller->keepOne($request));
        $router->post('/ui/moved-titles/{id}/keep-both', fn(Request $request): Response => $controller->keepBoth($request));
        $router->get('/ui/provider-match/poster', fn(Request $request): Response => $controller->poster($request));
        $router->get('/partials/title/{id}/episode-orders', fn(Request $request): Response => $orders->tab($request));
        $router->get('/partials/title/{id}/episode-order-card', fn(Request $request): Response => $orders->cardView($request));
        $router->get('/partials/title/{id}/episode-compare', fn(Request $request): Response => $orders->compare($request));
        $router->get('/partials/title/{id}/choose-episodes', fn(Request $request): Response => $orders->choose($request));
        $router->get('/ui/title/{id}/episode-compare.csv', fn(Request $request): Response => $orders->exportCompare($request));
        $router->post('/ui/title/{id}/episode-match', fn(Request $request): Response => $orders->answer($request));
        $router->post('/ui/title/{id}/episode-match/clear', fn(Request $request): Response => $orders->clearAnswers($request));
        $router->post('/ui/title/{id}/episode-orders/use', fn(Request $request): Response => $orders->useOrder($request));
        $router->post('/ui/title/{id}/episode-orders/undo-use', fn(Request $request): Response => $orders->undoUse($request));
        $router->post('/ui/title/{id}/episode-orders/fetch', fn(Request $request): Response => $orders->fetchOrders($request));
        $router->post('/ui/title/{id}/next-episode/hide', fn(Request $request): Response => $orders->hideNextEpisode($request));
        $router->post('/ui/title/{id}/episode-orders/hide', fn(Request $request): Response => $orders->hide($request));
        $router->post('/ui/title/{id}/episode-orders/unhide', fn(Request $request): Response => $orders->unhide($request));
        $router->post('/ui/title/{id}/wrong-episodes/hide', fn(Request $request): Response => $orders->hideTitle($request));
        $router->post('/ui/wrong-episodes/{id}/unhide', fn(Request $request): Response => $orders->unhideFile($request));
        $router->get('/ui/episode-orders/listed', fn(Request $request): Response => $orders->listed($request));
        $router->get('/ui/metadata-matches/episode-orders.csv', fn(Request $request): Response => $orders->exportGroup($request));
        $router->post('/partials/set-episode-order', fn(Request $request): Response => $set->dialog($request));
        $router->get('/partials/title/{id}/set-episode-order', fn(Request $request): Response => $set->series($request));
        $router->get('/partials/title/{id}/set-episode-order/would-show', fn(Request $request): Response => $set->wouldShow($request));
        $router->get('/partials/title/{id}/set-episode-order/shows-now', fn(Request $request): Response => $set->showsNow($request));
        $router->get('/partials/title/{id}/server-shows-wrong', fn(Request $request): Response => $set->serverShowsWrong($request));
        $router->get('/partials/set-episode-order/rows', fn(Request $request): Response => $set->rows($request));
        $router->get('/partials/set-episode-order/pager', fn(Request $request): Response => $set->pager($request));
        $router->post('/ui/set-episode-order/check', fn(Request $request): Response => $set->check($request));
        $router->post('/ui/set-episode-order/forget', fn(Request $request): Response => $set->forget($request));
        $router->post('/ui/set-episode-order/new-orders', fn(Request $request): Response => $set->newOrders($request));
        $router->get('/ui/title/{id}/set-episode-order.csv', fn(Request $request): Response => $set->export($request));
        $router->post('/ui/title/{id}/set-episode-order/refresh', fn(Request $request): Response => $set->refresh($request));
        $router->post('/ui/title/{id}/set-episode-order/fetch-orders', fn(Request $request): Response => $set->fetchOrders($request));
        $router->post('/ui/set-episode-order', fn(Request $request): Response => $set->start($request));
        $router->get('/ui/metadata-matches/wrong-episodes.csv', fn(Request $request): Response => $orders->exportWrong($request));
    }
}
