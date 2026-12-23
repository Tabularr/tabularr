<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettings;
use App\Config\Deployment\FfiSupply;
use App\Config\Deployment\MercureHubIdentity;
use App\Config\Deployment\StartedWebServerSize;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\FrankenPhpRuntime;
use App\Web\Routing\HookRoutes;
use App\Web\Runtime\RequestTimingPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The Caddyfile renderer. Substitution, the conditional worker block, and above all
 * the combinations it must refuse.
 *
 * The refusals are the point of generating this file at all: each one corresponds to a
 * server that starts and then does not work, or does not start with a message that
 * names the setting responsible. They are asserted against the real template, so a
 * template edit that drops a placeholder fails here rather than in production.
 */
final class CaddyfileRendererTest extends TestCase
{
    private const string TEMPLATE_PATH = __DIR__ . '/../../../../Caddyfile.template';

    private CaddyfileRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CaddyfileRenderer();
    }

    private function template(): string
    {
        $template = file_get_contents(self::TEMPLATE_PATH);
        self::assertNotFalse($template, 'Caddyfile.template is missing');

        return $template;
    }

    /**
 * `watch` needs libwatcher-c beside frankenphp. The official Windows bundle ships it
 * as a separate unsigned DLL, which antivirus heuristics have quarantined more than
 * once on the development host. And frankenphp then dies at startup with nothing but a
 * DLL-not-found code. A deployment must be able to render the file without it.
 */
    public function testWorkerWatchOffDropsOnlyTheWatchLine(): void
    {
        $withWatch = (new CaddyfileRenderer())->render($this->template(), $this->settings(), FfiSupply::none());
        $withoutWatch = (new CaddyfileRenderer())->render(
            $this->template(),
            $this->settings(workerWatch: false),
            FfiSupply::none(),
        );

        self::assertTrue($withWatch->isSuccess(), $withWatch->getMessage());
        self::assertTrue($withoutWatch->isSuccess(), $withoutWatch->getMessage());

        // Matched on the directive with its rendered path, not the bare word: the
        // template's Mercure comment mentions "watch real file paths", so a looser
        // needle passes the positive case and can never fail the negative one.
        self::assertStringContainsString('watch "/srv/app/**', $withWatch->getValue());
        self::assertStringNotContainsString('watch "/srv/app/**', $withoutWatch->getValue());
        // The rest of worker mode must survive. This switches off reloading, not workers.
        self::assertStringContainsString('worker {', $withoutWatch->getValue());
        self::assertStringContainsString('num 2', $withoutWatch->getValue());
    }

    private function settings(
        bool $workerMode = true,
        int $workerCount = 2,
        int $phpThreads = 4,
        int $port = 7676,
        ?string $adminSocket = '/srv/data/runtime/admin.sock',
        string $appRoot = '/srv/app',
        bool $workerWatch = true,
        string $publisherJwt = 'pub-key',
        string $subscriberJwt = 'sub-key',
        int $shutdownGraceSeconds = 5,
        bool $loopbackOnly = false,
        string $logLevel = 'INFO',
        string $mercureHistoryPath = '/srv/data/runtime/mercure-history.db',
    ): CaddyfileSettings {
        return new CaddyfileSettings(
            $workerMode,
            $workerCount,
            $phpThreads,
            256,
            300,
            $port,
            $adminSocket,
            $appRoot,
            $workerWatch,
            $publisherJwt,
            $subscriberJwt,
            $shutdownGraceSeconds,
            $mercureHistoryPath,
            $loopbackOnly,
            $logLevel,
        );
    }

    /** The server's own log keeps its level and the hub's exclusion in one block. */
    public function testTheServerLogsAtItsLevel(): void
    {
        foreach (['INFO', 'WARN'] as $level) {
            self::assertStringContainsString(
                "\tlog default {\n\t\tlevel {$level}\n\t\texclude http.handlers.mercure\n\t}\n",
                $this->render($this->settings(logLevel: $level)),
            );
        }
    }

    /** A Desktop Server that answers this computer alone binds the loopback addresses. */
    public function testLoopbackOnlyBindsTheSiteToThisComputer(): void
    {
        $loopback = $this->render($this->settings(loopbackOnly: true));
        $network = $this->render($this->settings());

        self::assertMatchesRegularExpression('/^\tbind 127\.0\.0\.1 \[::1\]$/m', $loopback);
        self::assertStringNotContainsString('bind 127.0.0.1', $network);
        self::assertStringNotContainsString('IF_LOOPBACK', $loopback);
        self::assertStringNotContainsString('IF_LOOPBACK', $network);
    }

    /**
     * A runtime without FFI gets no FFI lines, because `ffi.enable` for an extension that is
     * not loaded changes nothing and reads as a working trim.
     */
    public function testNoFfiRendersNeitherFfiLine(): void
    {
        $rendered = $this->render($this->settings());

        self::assertStringNotContainsString('ffi.enable', $rendered);
        self::assertStringNotContainsString('php_ini extension', $rendered);
        self::assertStringNotContainsString('{{IF_FFI', $rendered);
    }

    public function testBuiltInFfiEnablesIt(): void
    {
        $rendered = $this->render($this->settings(), FfiSupply::builtIn());

        self::assertMatchesRegularExpression('/^\t\tphp_ini ffi\.enable 1$/m', $rendered);
        self::assertStringNotContainsString('php_ini extension', $rendered);
    }

    private function render(CaddyfileSettings $settings, ?FfiSupply $ffi = null): string
    {
        $result = $this->renderer->render($this->template(), $settings, $ffi ?? FfiSupply::none());
        self::assertTrue($result->isSuccess(), 'render failed: ' . $result->getMessage());

        return $result->getValue();
    }

    // Substitution

    public function testEveryPlaceholderIsSubstituted(): void
    {
        $rendered = $this->render($this->settings(
            workerCount: 3,
            phpThreads: 8,
            port: 8080,
            appRoot: '/opt/media',
            publisherJwt: 'PUBLISH-ME',
            subscriberJwt: 'SUBSCRIBE-ME',
        ));

        self::assertStringNotContainsString('{{', $rendered, 'an unsubstituted placeholder reached the output');
        self::assertStringContainsString('num_threads 8', $rendered);
        self::assertStringContainsString('php_ini memory_limit 256M', $rendered);
        self::assertStringContainsString('php_ini max_execution_time 300', $rendered);
        self::assertStringContainsString(':8080 {', $rendered);
        self::assertStringContainsString("\tadmin \"unix//srv/data/runtime/admin.sock|0600\"\n", $rendered);
        self::assertStringContainsString('root * "/opt/media/web"', $rendered);
        self::assertStringContainsString('num 3', $rendered);
        self::assertStringContainsString("\t\t\tpublisher {\n\t\t\t\tjwt \"PUBLISH-ME\" HS256\n\t\t\t}", $rendered);
        self::assertStringContainsString("\t\t\tsubscriber {\n\t\t\t\tjwt \"SUBSCRIBE-ME\" HS256\n\t\t\t}", $rendered);
    }

    /**
     * A stop with a Mercure subscriber connected ends after the grace period instead of
     * waiting for the supervisor's SIGKILL, and the directive belongs in the global block.
     */
    public function testTheShutdownGracePeriodIsAGlobalOption(): void
    {
        $rendered = $this->render($this->settings(shutdownGraceSeconds: 7));

        self::assertSame(1, substr_count($rendered, 'grace_period '), 'grace_period must be rendered once.');
        $globalBlock = substr($rendered, 0, (int) strpos($rendered, "\n}\n"));
        self::assertMatchesRegularExpression('/^\tgrace_period 7s$/m', $globalBlock);
    }

    /**
     * The live connection of an open page never ends on its own, so the hub ends it when the stop
     * begins. Without the line every stop with a page open waits for the whole grace period and
     * logs an error for each connection it cuts.
     */
    public function testAStopEndsTheLiveConnectionsOfOpenPagesWellWithinTheGracePeriod(): void
    {
        $rendered = $this->render($this->settings());

        $hub = substr($rendered, (int) strpos($rendered, "\n\tmercure {\n"));
        $hub = substr($hub, 0, (int) strpos($hub, "\n\t}\n"));
        self::assertMatchesRegularExpression('/^\t\tdrain_timeout ' . SettingsRegistry::LIVE_UPDATES_DRAIN_MILLISECONDS . 'ms$/m', $hub);
        self::assertGreaterThan(0, SettingsRegistry::LIVE_UPDATES_DRAIN_MILLISECONDS, 'Zero turns the drain off.');
        self::assertLessThan(SettingsRegistry::SERVER_SHUTDOWN_GRACE_SECONDS_IN_CONTAINER * 1000, SettingsRegistry::LIVE_UPDATES_DRAIN_MILLISECONDS * 2);
    }

    /**
     * A trigger's call reaches the worker, which is in memory, without a look for index.php, because
     * pacman removes that file for some seconds of an update. A worker that names paths serves only
     * those, so the file every other address is rewritten to is named too.
     */
    public function testATriggersCallReachesTheWorkerWithoutALookForTheFile(): void
    {
        $rendered = $this->render($this->settings(workerMode: true));

        self::assertMatchesRegularExpression('#^\t\t\tmatch ' . preg_quote(HookRoutes::TRIGGER_PREFIX, '#') . '\* /index\.php /index\.php/\*$#m', $rendered);
        self::assertStringNotContainsString('match ' . HookRoutes::TRIGGER_PREFIX, $this->render($this->settings(workerMode: false)));
    }

    /**
     * PHP's default adds `X-Powered-By` with its version to every answer, and every packaged
     * install serves through this file, so the PHP block turns it off for all of them.
     */
    public function testThePhpBlockKeepsThePhpVersionOffEveryAnswer(): void
    {
        $rendered = $this->render($this->settings());

        $globalBlock = substr($rendered, 0, (int) strpos($rendered, "\n}\n"));
        self::assertMatchesRegularExpression('/^\t\tphp_ini expose_php 0$/m', $globalBlock);
        self::assertSame(1, substr_count($rendered, 'php_ini expose_php'), 'expose_php must be set once.');
    }

    /**
     * The site stamps the time each request arrives in the header the slow request line reads, so
     * the line says how long a request waited for a busy worker, which FrankenPHP's worker mode
     * hides from `REQUEST_TIME_FLOAT`. Setting the header replaces whatever the sender put there.
     */
    public function testTheSiteStampsTheTimeEachRequestArrived(): void
    {
        $rendered = $this->render($this->settings());

        $site = substr($rendered, (int) strpos($rendered, "\n}\n"));
        self::assertMatchesRegularExpression('/^\trequest_header ' . RequestTimingPolicy::ARRIVED_HEADER . ' \{time\.now\.unix_ms\}$/m', $site);
        self::assertLessThan(strpos($site, 'php_server {'), strpos($site, 'request_header ' . RequestTimingPolicy::ARRIVED_HEADER));
    }

    /** The admin endpoint listens on a socket only its folder's owners reach, and on no TCP port. */
    public function testTheAdminEndpointIsASocketAndNeverATcpPort(): void
    {
        $rendered = $this->render($this->settings(adminSocket: 'C:/ProgramData/Tabularr/runtime/admin.sock'));

        self::assertSame(1, substr_count($rendered, "\tadmin "), 'one admin line');
        self::assertStringContainsString("\tadmin \"unix/C:/ProgramData/Tabularr/runtime/admin.sock|0600\"\n", $rendered);
        self::assertDoesNotMatchRegularExpression('/^\s*admin\s+[^\s"]*:\d+/m', $rendered, 'no admin line may name a TCP address');
    }

    /** A data root too deep for a socket turns the endpoint off rather than opening a port. */
    public function testNoAdminSocketTurnsTheEndpointOff(): void
    {
        $rendered = $this->render($this->settings(adminSocket: null));

        self::assertStringContainsString("\tadmin off\n", $rendered);
    }

    /** A quote in the data root path stays inside the quoted address. */
    public function testAQuoteInTheSocketPathIsEscaped(): void
    {
        $rendered = $this->render($this->settings(adminSocket: '/srv/a"b/runtime/admin.sock'));

        self::assertStringContainsString('admin "unix//srv/a\\"b/runtime/admin.sock|0600"', $rendered);
    }

    public function testATrailingSlashOnAppRootDoesNotDoubleUp(): void
    {
        $rendered = $this->render($this->settings(appRoot: '/opt/media/'));

        self::assertStringContainsString('root * "/opt/media/web"', $rendered);
        self::assertStringNotContainsString('//web', $rendered);
    }

    /**
 * An app root containing a space must survive into a Caddyfile that parses.
 *
 * This is the default on Windows. The installer's `{app}` is
 * `C:\Program Files\Tabularr`. And unquoted it made Caddy reject the file
 * outright:
 *
 * parsing caddyfile tokens for 'root': too many arguments;
 * should only be a matcher and a path
 *
 * Measured from a real install: the service registered, started, exited 1, and the
 * only explanation was in a log the user has no reason to open. Every path derived
 * from the app root is quoted now, unconditionally. Caddy accepts a quoted token
 * everywhere, so there is no case worth branching on.
 */
    public function testAnAppRootWithSpacesIsQuotedInEveryPathDirective(): void
    {
        $rendered = $this->render($this->settings(
            appRoot: 'C:/Program Files/Tabularr',
            workerMode: true,
            workerWatch: true,
        ));

        self::assertStringContainsString('root * "C:/Program Files/Tabularr/web"', $rendered);
        self::assertStringContainsString('root "C:/Program Files/Tabularr/web"', $rendered);
        self::assertStringContainsString('watch "C:/Program Files/Tabularr/**', $rendered);

        // The failure mode was a bare path, so assert its absence directly: a token
        // followed by the drive letter with no opening quote is what Caddy split on.
        self::assertStringNotContainsString('root * C:/Program', $rendered);
        self::assertStringNotContainsString('watch C:/Program', $rendered);
    }

    public function testTheOutputIsLfOnlyAndCarriesTheGeneratedBanner(): void
    {
        $rendered = $this->render($this->settings());

        self::assertStringNotContainsString("\r", $rendered, 'a CRLF Caddyfile is a diff that never settles');
        self::assertStringContainsString('GENERATED FILE', $rendered);
        self::assertStringContainsString('bin/render-caddyfile.php', $rendered);
    }

    /**
 * Tabs, because that is what `caddy fmt` emits. And Caddy prints "Caddyfile input is not
 * formatted; run 'caddy fmt --overwrite' to fix inconsistencies" on every start until it
 * gets them. An operator who follows that advice reformats a generated file, and the next
 * CaddyfileConvergenceTest run fails on an edit nobody made to the template. That happened.
 */
    public function testTheOutputIsTabIndentedSoCaddyFmtIsANoOp(): void
    {
        foreach ([true, false] as $workerMode) {
            $rendered = $this->render($this->settings(workerMode: $workerMode));

            $spaceIndented = array_filter(
                preg_split('/\n/', $rendered) ?: [],
                static fn(string $line): bool => str_starts_with($line, ' ') && trim($line) !== '',
            );

            self::assertSame(
                [],
                array_values($spaceIndented),
                'These lines are space-indented; `caddy fmt` would rewrite them and break convergence.',
            );
        }
    }

    /**
 * The renderer splits the template into lines to find the worker region, and the
 * obvious pattern for that. PCRE's `\R`. Is wrong on a UTF-8 template. Outside UTF
 * mode `\R` also matches the bare byte 0x85, which is the third byte of U+2605
 * (E2 98 85) and of a whole family of ordinary characters. It really happened: a ``
 * in a template comment was cut in half, and the tail landed in the Caddyfile as a
 * line with no leading tab and no `#`. Bare text inside the `worker` block, which
 * Caddy refuses at startup. The template is almost entirely prose, so it will keep
 * acquiring characters like this one.
 */
    public function testAMultiByteCharacterInTheTemplateIsNotSplitAcrossLines(): void
    {
        $template = "site {\n\tphp_server {\n\t\t# ★ starred note\n#{{IF_WORKER}}\n\t\tworker {\n\t\t\tnum {{WORKER_COUNT}}\n\t\t}\n#{{END_WORKER}}\n\t}\n}\n";

        $result = $this->renderer->render($template, $this->settings(), FfiSupply::none());
        self::assertTrue($result->isSuccess(), 'render failed: ' . $result->getMessage());

        self::assertStringContainsString("\t\t# ★ starred note\n", $result->getValue());
    }

    // The conditional worker block

    public function testWorkerModeOnEmitsTheWorkerBlock(): void
    {
        $rendered = $this->render($this->settings(workerMode: true));

        self::assertStringContainsString('worker {', $rendered);
        self::assertStringContainsString('file index.php', $rendered);
        self::assertStringContainsString('watch "/srv/app/**/*.{php,env,yaml,yml}"', $rendered);
    }

    /**
 * The worker block declares the mode marker itself rather than relying on FrankenPHP to
 * set one. FrankenPHP's own `FRANKENPHP_WORKER` is present on 1.12.6 and absent on the
 * build this repo is deployed against, and a detector that trusted it took the production
 * server offline. This is only the *hint*. {@see \App\Core\Diagnostics\FrankenPhpRuntime}
 * discovers the mode by entering the loop. But it is what lets the scheduler and watcher
 * start at boot rather than on first traffic.
 */
    public function testTheWorkerBlockDeclaresTheModeMarkerItself(): void
    {
        $rendered = $this->render($this->settings(workerMode: true));

        self::assertStringContainsString(
            'env ' . FrankenPhpRuntime::APP_WORKER_ENV . ' 1',
            $rendered,
            'The worker block must set the marker the app reads; see FrankenPhpRuntime.',
        );
    }

    public function testTheModeMarkerIsAbsentWithoutWorkers(): void
    {
        $rendered = $this->render($this->settings(workerMode: false));

        self::assertStringNotContainsString(
            FrankenPhpRuntime::APP_WORKER_ENV,
            $rendered,
            'A classic deployment must not advertise itself as a worker.',
        );
    }

    public function testWorkerModeOffRemovesTheBlockButKeepsThePhpServer(): void
    {
        $rendered = $this->render($this->settings(workerMode: false));

        self::assertStringNotContainsString('worker {', $rendered);
        self::assertStringNotContainsString('file index.php', $rendered);
        self::assertStringContainsString('php_server {', $rendered, 'PHP must still be served without workers');
        self::assertStringContainsString('root * "/srv/app/web"', $rendered);
    }

    /**
     * The running server hands every request the numbers it was started with, so the settings page
     * says when a restart changes them, and a server with worker mode off names no workers.
     */
    public function testTheServerHandsEachRequestTheSizeItWasStartedWith(): void
    {
        $rendered = $this->render($this->settings(workerCount: 16, phpThreads: 6));

        self::assertStringContainsString("\t\tenv " . StartedWebServerSize::THREADS_VARIABLE . " 6\n", $rendered);
        self::assertStringContainsString("\t\t\tenv " . StartedWebServerSize::WORKERS_VARIABLE . " 16\n", $rendered);

        $classic = $this->render($this->settings(workerMode: false, phpThreads: 6));

        self::assertStringContainsString("\t\tenv " . StartedWebServerSize::THREADS_VARIABLE . " 6\n", $classic);
        self::assertStringNotContainsString(StartedWebServerSize::WORKERS_VARIABLE, $classic);
    }

    public function testTheRegionMarkersNeverReachTheOutput(): void
    {
        foreach ([true, false] as $workerMode) {
            $rendered = $this->render($this->settings(workerMode: $workerMode));
            self::assertStringNotContainsString('IF_WORKER', $rendered);
            self::assertStringNotContainsString('END_WORKER', $rendered);
        }
    }

    // Mercure

    /** The hub and the app's tokens read one identity, so a 401 cannot come from a spelling. */
    public function testTheHubBlockCarriesTheIdentityTheTokensUse(): void
    {
        $rendered = $this->render($this->settings());

        self::assertStringContainsString("\t\tissuer " . MercureHubIdentity::ISSUER . " {\n", $rendered);
        self::assertStringContainsString("\t\tresource_identifier " . MercureHubIdentity::RESOURCE_IDENTIFIER . "\n", $rendered);
        self::assertStringContainsString("\t\tcookie_name " . MercureHubIdentity::cookieName() . "\n", $rendered);
    }

    /** The hub reads the cookie of its own installation, which another on the host name never writes. */
    public function testTheHubReadsTheCookieOfItsOwnInstallation(): void
    {
        $previous = getenv(AppDataRoot::ENV_VAR);
        try {
            $names = [];
            foreach (['install-one', 'install-two'] as $root) {
                putenv(AppDataRoot::ENV_VAR . '=' . sys_get_temp_dir() . '/' . $root);
                AppDataRoot::resetForTests();
                self::assertSame(1, preg_match('/^\t\tcookie_name (\S+)$/m', $this->render($this->settings()), $match));
                self::assertSame(MercureHubIdentity::cookieName(), $match[1] ?? '');
                $names[] = $match[1] ?? '';
            }
            self::assertNotSame($names[0], $names[1]);
        } finally {
            putenv($previous === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $previous);
            AppDataRoot::resetForTests();
        }
    }

    /**
     * The hub's Bolt store keeps every update when no size is set, so a server that runs for
     * weeks grows its history file without end. 20,000 updates made 84 MB unbounded and 8 MB
     * with a size of 1,000, measured on the bundled FrankenPHP 1.13.6.
     */
    public function testTheHubKeepsABoundedHistory(): void
    {
        $rendered = $this->render($this->settings());

        self::assertMatchesRegularExpression(
            '/^\t\ttransport bolt \{\n\t\t\tpath "[^"\n]+"\n\t\t\tsize ([1-9][0-9]*)\n\t\t\}$/m',
            $rendered,
            'The mercure block needs a Bolt transport with a named file and a positive size.',
        );
    }

    /**
     * The hub's history is the file the start empties, so the Caddyfile names it rather than
     * leaving it to Caddy's own data folder, which differs by account and platform.
     */
    public function testTheHubKeepsItsHistoryInTheFileTheStartEmpties(): void
    {
        $rendered = $this->render($this->settings(mercureHistoryPath: '/srv/data/runtime/mercure-history.db'));

        self::assertStringContainsString("\t\t\tpath \"/srv/data/runtime/mercure-history.db\"\n", $rendered);
    }

    /** Mercure 1 refuses the 0.x key directives outside compatibility mode, which is gone. */
    public function testTheHubBlockCarriesNoZeroProtocolDirective(): void
    {
        $rendered = $this->render($this->settings());

        self::assertStringNotContainsString('protocol_version_compatibility', $rendered);
        self::assertStringNotContainsString('publisher_jwt', $rendered);
        self::assertStringNotContainsString('subscriber_jwt', $rendered);
    }

    // Refusals

    /**
     * FrankenPHP 1.13.6 adds the workers to the threads, so fewer threads than workers start.
     * Measured on Windows and Linux: 8 workers with 1 thread answered 8 requests at once.
     */
    public function testAnyThreadsStartBesideAnyWorkers(): void
    {
        foreach ([[2, 2], [8, 4], [32, 2]] as [$workers, $threads]) {
            $rendered = $this->render($this->settings(workerCount: $workers, phpThreads: $threads));

            self::assertStringContainsString("num_threads {$threads}\n", $rendered);
            self::assertStringContainsString("num {$workers}\n", $rendered);
        }
    }

    public function testAMissingMercureKeyIsRefused(): void
    {
        foreach ([['', 'sub'], ['pub', '']] as $pair) {
            [$publisher, $subscriber] = $pair;
            $result = $this->renderer->render(
                $this->template(),
                $this->settings(publisherJwt: $publisher, subscriberJwt: $subscriber),
                FfiSupply::none(),
            );

            self::assertTrue($result->isFailure(), 'an empty JWT key must not be rendered into the hub');
            self::assertStringContainsString('must both be set', $result->getMessage());
        }
    }

    /**
 * A placeholder added to the template but not to the renderer would otherwise ship a
 * literal `{{TOKEN}}` into a live server config.
 */
    public function testAnUnknownPlaceholderInTheTemplateIsRefused(): void
    {
        $result = $this->renderer->render(
            "{\n\tfoo {{NOT_A_REAL_TOKEN}}\n}\n",
            $this->settings(),
            FfiSupply::none(),
        );

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('{{NOT_A_REAL_TOKEN}}', $result->getMessage());
    }


    // Round 8-b. The region stripper's own edges

    // Every test above renders the real `Caddyfile.template`, whose markers sit at
    // column 0 and whose worker region is the last thing in the file. That shape
    // cannot distinguish "clear the flag at the end marker" from "leave it set", nor
    // "skip this line" from "stop reading". So those mutants survived. These use
    // small synthetic templates to reach the edges the real one has none of.


    /**
 * Content after a dropped region survives. Kills `198:FalseValue`, which never
 * clears the in-region flag, so with worker mode off everything from the marker to
 * the end of the file disappears. Including the plain `php_server` fallback.
 */
    public function testContentAfterADroppedRegionIsKept(): void
    {
        $template = "before\n#{{IF_WORKER}}\ninside\n#{{END_WORKER}}\nafter\n";

        $result = $this->renderer->render($template, $this->settings(workerMode: false, workerCount: 0), FfiSupply::none());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = $result->getValue();
        self::assertStringContainsString('before', $body);
        self::assertStringNotContainsString('inside', $body);
        self::assertStringContainsString('after', $body, 'the end marker must close the region');
    }

    /**
 * The marker lines are skipped, and the walk continues past them. Kills
 * `199:Continue_` and `202:Continue_`. As `break`, the first marker encountered
 * truncates the file at that point.
 */
    public function testTheWalkContinuesPastBothMarkerLines(): void
    {
        $template = "before\n#{{IF_WORKER}}\ninside\n#{{END_WORKER}}\nafter\n";

        $result = $this->renderer->render($template, $this->settings(), FfiSupply::none());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = $result->getValue();
        self::assertStringContainsString('before', $body);
        self::assertStringContainsString('inside', $body, 'a kept region survives the start marker');
        self::assertStringContainsString('after', $body, 'the walk did not stop at a marker');
        self::assertStringNotContainsString('{{IF_WORKER}}', $body);
        self::assertStringNotContainsString('{{END_WORKER}}', $body);
    }

    /**
 * A marker is recognized whatever it is indented by. The template is tab-indented
 * and `caddy fmt` may re-indent it. Kills `192:UnwrapTrim`: without the trim an
 * indented marker is just a comment line, so the region is never opened and its
 * contents ship in a build that asked for them to be dropped.
 */
    public function testAnIndentedMarkerIsStillAMarker(): void
    {
        $template = "before\n\t#{{IF_WORKER}}\n\tinside\n\t#{{END_WORKER}}\nafter\n";

        $result = $this->renderer->render($template, $this->settings(workerMode: false, workerCount: 0), FfiSupply::none());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $body = $result->getValue();
        self::assertStringNotContainsString('inside', $body);
        self::assertStringNotContainsString('IF_WORKER', $body);
        self::assertStringContainsString('after', $body);
    }

    /**
 * The unresolved-token report names each token once, as a packed list. Kills
 * `224:UnwrapArrayUnique` (the same typo repeated is reported twice) and
 * `224:UnwrapArrayValues` (`array_unique` leaves gaps in the keys, which the
 * `list<string>` return type promises are gone).
 */
    public function testARepeatedUnknownPlaceholderIsReportedOnce(): void
    {
        $result = $this->renderer->render(
            "{\n\ta {{NOT_A_REAL_TOKEN}}\n\tb {{NOT_A_REAL_TOKEN}}\n\tc {{ALSO_NOT_REAL}}\n}\n",
            $this->settings(),
            FfiSupply::none(),
        );

        self::assertTrue($result->isFailure());
        $message = $result->getMessage();
        self::assertSame(1, substr_count($message, '{{NOT_A_REAL_TOKEN}}'), 'reported once, not per occurrence');
        self::assertStringContainsString('{{ALSO_NOT_REAL}}', $message);
    }

    /**
 * Exactly one surviving placeholder is still a refusal. Kills `220:LessThan`
 * (`< 1` to `<= 1`), the guard that decides "nothing survived". The single-token
 * case is the only one that separates the two.
 */
    public function testASingleUnknownPlaceholderIsStillRefused(): void
    {
        $result = $this->renderer->render("{\n\tfoo {{ONLY_ONE}}\n}\n", $this->settings(), FfiSupply::none());

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('{{ONLY_ONE}}', $result->getMessage());
    }

    public function testTheGeneratedWarningPrecedesTheSiteConfiguration(): void
    {
        $result = $this->renderer->render('site-body', $this->settings(), FfiSupply::none());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rendered = $result->getValue();
        self::assertStringStartsWith('#', $rendered);
        self::assertStringEndsWith('site-body', $rendered);
        self::assertLessThan(strpos($rendered, 'site-body'), strpos($rendered, 'GENERATED FILE'));
    }

}
