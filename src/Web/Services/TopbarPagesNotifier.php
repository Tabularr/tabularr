<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TopbarPagesChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\Feature;

/**
 * Tells the top bar of every open page that a feature switch changed which pages it shows or
 * what it counts, so the bar and its Pages menu follow at once rather than on the next page load.
 *
 * The save that changed the switch calls it. It publishes on the tasks topic, which every page
 * subscribes to, and mercure.js turns the event into the body event {@see self::EVENT} that the
 * bar's region follows. The save's own answer carries the same body event in `HX-Trigger`, so the
 * tab that saved refreshes its bar even while the Mercure hub is away.
 */
final readonly class TopbarPagesNotifier
{
    /** The body event after which the top bar fetches its pages again. */
    public const string EVENT = 'topbar-pages-changed';

    /**
     * The `hx-trigger` entry of a region that follows the event, the top bar and Metadata Matches'
     * view switch, whose counts a switch saved in another tab changes too.
     */
    public const string TRIGGER = self::EVENT . ' from:body delay:150ms';

    public function __construct(
        private MercurePublisher $publisher,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Whether a setting is a switch whose change changes what the top bar shows: a switch of a
     * feature with a page of its own, which adds or removes that page, or one of the wrong episode
     * guard's switches, which changes what Metadata Matches counts while matching is off. A feature
     * such as Online Presets changes nothing there.
     */
    public static function isTopbarSwitch(string $key): bool
    {
        foreach (Feature::shapingTheTopBar() as $feature) {
            foreach ($feature->switches() as $switch) {
                if ($switch->key === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Tells every open page's top bar to fetch its pages again. A publish that fails is logged and the next page load catches up. */
    public function changed(): void
    {
        $this->publisher->publishEvent(MercureTopics::tasks(), new TopbarPagesChangedEvent())
            ->log($this->resultHandler, __METHOD__);
    }
}
