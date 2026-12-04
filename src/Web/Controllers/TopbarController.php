<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\TopbarCounts;
use App\Web\Templating\ViewRenderer;

/** The top bar's alerts and the rows of its Pages menu, which the bar fetches again after a count changes. */
final readonly class TopbarController
{
    public function __construct(
        private TopbarCounts $counts,
        private ViewRenderer $viewRenderer,
    ) {}

    /**
     * GET /partials/topbar-alerts, the alerts, the Pages button, and the menu's rows.
     *
     * The query's `active` names the page that asked, because the endpoint cannot tell which page
     * that is and its alert keeps its mark there.
     */
    public function alerts(Request $request): Response
    {
        $alerts = $this->counts->alerts();

        return Response::html($this->viewRenderer->render('partials/topbar-alerts.php', [
            'alertCounts'  => $alerts->counts,
            'alertPages'   => $alerts->pages,
            'alertLinks'   => $alerts->links,
            'alertNames'   => $alerts->names,
            'alertWatched' => $alerts->watched,
            'activeNav'    => $request->getStringQuery('active'),
            'withMenuRows' => true,
        ]));
    }
}
