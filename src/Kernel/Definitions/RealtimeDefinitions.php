<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Core\Logging\Logger;
use App\Core\Net\PortHolder;
use App\Core\Net\ServerPortCheck;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureSettingsFactory;
use App\Realtime\Mercure\MercureTransport;
use App\Realtime\Mercure\Presence\CachedMercurePresence;
use App\Realtime\Mercure\Presence\MercurePresenceClient;
use App\Realtime\Mercure\Presence\MercurePresenceProbe;
use App\Realtime\RowMutation\RowMutationPublisher;
use App\Tasks\Execution\TaskRegistry;

use function DI\autowire;

use DI\Container;

use function DI\factory;

/**
 * The DI definitions for the {@see \App\Realtime} domain, which is the Mercure push chain.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Entries
 * are grouped by the defined class's namespace. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 *
 * The static memos below are safe, because {@see definitions()} builds fresh closures on
 * every call and each container build gets its own memo. The returned array is never cached
 * on a static property, which would share one worker's transport across containers.
 */
final class RealtimeDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // The Mercure chain runs Config, SettingsFactory, Settings, Transport,
            // Publisher.
            //
            // SettingsFactory is a plain autowired collaborator, and the four entries below
            // are explicit singletons. In FrankenPHP worker mode the container is
            // long-lived, and MercureTransport holds a persistent cURL handle and
            // circuit-breaker state that lives once per worker. A fresh transport per call
            // would lose the keep-alive connection reuse. The static memo gives a single
            // instance whatever the container's sharing semantics are.
            MercureSettingsFactory::class => autowire(),
            MercureSettings::class        => factory(function (Container $container) {
                static $settings = null;
                if ($settings === null) {
                    $settings = self::resolve($container, MercureSettingsFactory::class)->create();
                }
                return $settings;
            }),
            MercureTransport::class       => factory(function (Container $container) {
                static $transport = null;
                if ($transport === null) {
                    $transport = new MercureTransport(
                        self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                        self::resolve($container, MercureSettings::class),
                        self::resolve($container, Logger::class),
                        // Its own check, because the check remembers the connection of this handle alone.
                        new ServerPortCheck(self::resolve($container, PortHolder::class)),
                    );
                }
                return $transport;
            }),
            // Active-subscription presence runs Settings, PresenceClient, CachedPresence.
            //
            // Both are per-worker singletons. MercurePresenceClient holds a reused cURL
            // handle, keeping the connection to the hub alive, and CachedMercurePresence
            // holds the TTL cache and metric counters. A fresh instance per call would lose
            // the amortization that makes presence gating cheap.
            MercurePresenceProbe::class   => factory(function (Container $container) {
                static $probe = null;
                if ($probe === null) {
                    $probe = new MercurePresenceClient(
                        self::resolve($container, MercureSettings::class),
                        new ServerPortCheck(self::resolve($container, PortHolder::class)),
                        self::resolve($container, MonotonicClock::class),
                    );
                }
                return $probe;
            }),
            CachedMercurePresence::class  => factory(function (Container $container) {
                static $presence = null;
                if ($presence === null) {
                    $presence = new CachedMercurePresence(
                        self::resolve($container, MercurePresenceProbe::class),
                        self::resolve($container, MonotonicClock::class),
                        self::resolve($container, ResultHandler::class),
                        self::resolve($container, Logger::class),
                    );
                }
                return $presence;
            }),
            RowMutationPublisher::class   => factory(function (Container $container) {
                static $rowMutationPublisher = null;
                if ($rowMutationPublisher === null) {
                    $rowMutationPublisher = new RowMutationPublisher(
                        self::resolve($container, MercureTransport::class),
                        self::resolve($container, ResultHandler::class),
                    );
                }
                return $rowMutationPublisher;
            }),
            MercurePublisher::class       => factory(function (Container $container) {
                static $mercurePublisher = null;
                if ($mercurePublisher === null) {
                    $mercurePublisher = new MercurePublisher(
                        self::resolve($container, MercureTransport::class),
                        self::resolve($container, RowMutationPublisher::class),
                        self::resolve($container, CachedMercurePresence::class),
                        self::resolve($container, TaskRegistry::class),
                    );
                }
                return $mercurePublisher;
            }),
        ];
    }
}
