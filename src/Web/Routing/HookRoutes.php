<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Controllers\TriggerHookController;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The inbound webhooks, which other apps call with a payload they define and a URL a user
 * pasted into them. They sit outside the versioned API so that neither ever changes. See
 * docs/API.md "Four prefixes".
 */
final class HookRoutes
{
    /** Every hook path starts here, and each one authenticates with a token of its own. */
    public const string PREFIX = '/hooks/';

    /** The path of a trigger's URL, before its uid. */
    public const string TRIGGER_PREFIX = '/hooks/triggers/';

    /**
     * Bazarr's Test button requests the part of a webhook URL before `/triggers/` with
     * `/stats` appended, so every trigger's URL is tested here.
     */
    public const string STATS_PATH = '/hooks/stats';

    /** Where Setup's address check asks a media manager to send its test message. */
    public const string CHECK_PATH = '/hooks/check';

    public static function register(Router $router, TriggerHookController $triggerHookController): void
    {
        // Bazarr's source sends a GET and every other source a POST, and the controller
        // refuses the method the trigger does not take. The wizard ends the URL with the
        // trigger's name so a reader knows what it is for. Only the uid finds the trigger, so
        // a renamed trigger's old URL still fires it.
        foreach ([self::TRIGGER_PREFIX . '{uid}', self::TRIGGER_PREFIX . '{uid}/{name}'] as $trigger) {
            $router->post($trigger, fn(Request $r): Response => $triggerHookController->fire($r));
            $router->get($trigger, fn(Request $r): Response => $triggerHookController->fire($r));
        }
        $router->get(self::STATS_PATH, fn(Request $r): Response => $triggerHookController->stats($r));
        $router->post(self::CHECK_PATH, fn(Request $r): Response => $triggerHookController->check($r));
    }
}
