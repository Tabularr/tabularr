<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Renders the Caddyfile from Caddyfile.template plus the `server.*` settings.
 *
 * It exists because Caddy cannot read config.json, so anything the operator can change
 * about the server has to be expressed twice, once where they change it and once where
 * Caddy reads it, and the two drift without saying so. Environment placeholders close only
 * part of that gap. Verified against FrankenPHP 1.12.6, `php_ini` values accept `{env.VAR}`
 * and `num_threads` and `worker num` do not, because they are parsed as integers while the
 * config is adapted, before placeholders expand. Turning worker mode off is not a value at
 * all: it is the presence or absence of a block, which no placeholder can express.
 *
 * The file is therefore generated, and this class is where a combination that does not boot
 * is rejected at render time, with an explanation, rather than at server start.
 *
 * `num_threads` and `worker num` need no relation to each other. FrankenPHP 1.13.6 adds the
 * workers to the threads, measured on Windows and Linux, where 1.12.6 counted the workers among
 * them and refused fewer threads. `worker num 0` means twice the CPU count rather than no
 * workers, and {@see WebServerSize} never gives it.
 *
 * The Mercure hub is served from this same site, and the app publishes to it on `server.port`,
 * so the port is the one setting that moves both.
 *
 * The two Mercure JWT keys must be present and must be the ones the app signs with, which
 * is why they come from Config rather than being typed into the template.
 *
 * The hub's issuer, audience and cookie name come from {@see MercureHubIdentity}, which the
 * app's tokens read too, so the two sides cannot name different ones.
 *
 * The template owns the prose and the structure, and this owns the substitution and the
 * refusal.
 */
final class CaddyfileRenderer
{
    /** Marks the start of the region emitted only in worker mode. */
    private const string WORKER_REGION_START = '#{{IF_WORKER}}';

    /** Marks the end of that region. */
    private const string WORKER_REGION_END = '#{{END_WORKER}}';

    /** Wraps the worker's `watch` line, which needs libwatcher-c to be present. */
    private const string WATCH_REGION_START = '#{{IF_WATCH}}';

    private const string WATCH_REGION_END = '#{{END_WATCH}}';

    /** Wraps the FFI lines, kept only where the server's PHP has FFI. */
    private const string FFI_REGION_START = '#{{IF_FFI}}';

    private const string FFI_REGION_END = '#{{END_FFI}}';

    /** Wraps the site's `bind` to loopback, kept only for a Desktop Server on this computer alone. */
    private const string LOOPBACK_REGION_START = '#{{IF_LOOPBACK}}';

    private const string LOOPBACK_REGION_END = '#{{END_LOOPBACK}}';

    /** Prepended to the output so nobody edits the generated file by mistake. */
    private const string BANNER = <<<'TXT'
        # ─────────────────────────────────────────────────────────────────────────────
        # GENERATED FILE — do not edit. Your changes will be overwritten.
        #
        # Rendered from Caddyfile.template by:  php bin/render-caddyfile.php --write
        # The values come from the `server.*` keys in src/Config/config.json; see
        # App\Config\SettingsRegistry for each one's meaning, bounds and default.
        #
        # Editing a knob:   change config.json  ->  re-run the command  ->  reload Caddy
        # Editing anything else (headers, cache rules, the Mercure block): edit
        # Caddyfile.template and re-render — the template is the source for all of it.
        #
        # Indentation is tabs, which is `caddy fmt`'s canonical form: running the
        # formatter Caddy nags about on startup changes nothing here, so it cannot put
        # this file out of step with the template that generated it.
        # ─────────────────────────────────────────────────────────────────────────────

        TXT;

    /**
     * The rendered Caddyfile, or a failure naming the combination that would not boot.
     *
     * @return Result<string>
     */
    public function render(string $template, CaddyfileSettings $settings, FfiSupply $ffi): Result
    {
        $rejection = $this->reject($settings);
        if ($rejection !== null) {
            return Result::invalidArgumentFailure($rejection, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        $body = $this->applyRegion(
            $template,
            self::WORKER_REGION_START,
            self::WORKER_REGION_END,
            $settings->workerMode,
        );
        // The worker's `watch` directive is backed by libwatcher-c, which the official
        // Windows bundle ships as a separate unsigned DLL. That is the one antivirus
        // heuristics quarantine, after which frankenphp.exe dies at startup with a
        // DLL-not-found code and no explanation. It buys hot reload on a source edit
        // alone, so a deployment must be able to run without it.
        $body = $this->applyRegion(
            $body,
            self::WATCH_REGION_START,
            self::WATCH_REGION_END,
            $settings->workerWatch,
        );
        $body = $this->applyRegion($body, self::FFI_REGION_START, self::FFI_REGION_END, $ffi->available);
        $body = $this->applyRegion($body, self::LOOPBACK_REGION_START, self::LOOPBACK_REGION_END, $settings->loopbackOnly);
        $body = strtr($body, [
            '{{PHP_THREADS}}'             => (string) $settings->phpThreads,
            '{{MEMORY_LIMIT_MB}}'         => (string) $settings->memoryLimitMb,
            '{{MAX_EXECUTION_TIME}}'      => (string) $settings->maxExecutionTime,
            '{{PORT}}'                    => (string) $settings->port,
            '{{ADMIN}}'                   => self::adminAddress($settings->adminSocket),
            '{{APP_ROOT}}'                => rtrim($settings->appRoot, '/'),
            '{{WORKER_COUNT}}'            => (string) $settings->workerCount,
            '{{SHUTDOWN_GRACE_SECONDS}}'  => (string) $settings->shutdownGraceSeconds,
            '{{HUB_DRAIN_MILLISECONDS}}'  => (string) SettingsRegistry::LIVE_UPDATES_DRAIN_MILLISECONDS,
            '{{LOG_LEVEL}}'               => $settings->logLevel,
            '{{MERCURE_PUBLISHER_JWT}}'   => $settings->mercurePublisherJwt,
            '{{MERCURE_SUBSCRIBER_JWT}}'  => $settings->mercureSubscriberJwt,
            '{{MERCURE_ISSUER}}'          => MercureHubIdentity::ISSUER,
            '{{MERCURE_RESOURCE}}'        => MercureHubIdentity::RESOURCE_IDENTIFIER,
            '{{MERCURE_COOKIE_NAME}}'     => MercureHubIdentity::cookieName(),
            '{{MERCURE_HISTORY_PATH}}'    => $settings->mercureHistoryPath,
        ]);

        $unresolved = $this->unresolvedTokens($body);
        if ($unresolved !== []) {
            return Result::invalidArgumentFailure(sprintf(
                'The template has placeholders this renderer does not know: %s. '
                . 'Add them to render() or remove them from Caddyfile.template.',
                implode(', ', $unresolved),
            ), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<string> $result */
        $result = Result::successWithString(
            self::BANNER . $body,
            'Caddyfile rendered.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));

        return $result;
    }

    /**
     * The reason this combination must not be written, or null when it is sound.
     */
    private function reject(CaddyfileSettings $settings): ?string
    {
        if ($settings->mercurePublisherJwt === '' || $settings->mercureSubscriberJwt === '') {
            return 'mercure_publisher_jwt_key and mercure_subscriber_jwt_key must both be set in '
                . 'config.json. They are rendered into the hub block, and Tabularr signs with the same '
                . 'values. An empty one means every publish and every subscription is rejected.';
        }

        return null;
    }

    /**
     * The port a rendered Caddyfile's site listens on, or null when it names none. The site line
     * is `:PORT {`, as this class and tools/dev-server.php write it.
     */
    public static function servedPort(string $rendered): ?int
    {
        if (preg_match('/^:(\d{1,5}) \{$/m', $rendered, $match) !== 1) {
            return null;
        }
        $port = (int) $match[1];

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * The `admin` global option's value: a Unix socket only the folder's owners reach, or
     * `off`. A loopback port would take a configuration from any local account and from the
     * app's own outbound requests, so the endpoint never listens on TCP.
     */
    private static function adminAddress(?string $socket): string
    {
        if ($socket === null) {
            return 'off';
        }

        return '"unix/' . str_replace('"', '\\"', $socket) . '|0600"';
    }

    /**
     * Keep or drop a marked region, and in either case remove its marker lines.
     */
    private function applyRegion(string $template, string $startMarker, string $endMarker, bool $keep): string
    {
        // This lists the newline alternatives explicitly rather than using `\R`. Outside
        // UTF-8 mode PCRE's `\R` also matches the bare byte 0x85, which is NEL, and 0x85 is
        // the third byte of many ordinary UTF-8 characters. Splitting on it tears a
        // template comment in half and emits a line with no leading tab and no `#`, which
        // is a syntax error Caddy refuses at startup. The template is mostly prose and
        // keeps acquiring characters like that.
        $lines = preg_split('/\r\n|\n|\r/', $template);
        if ($lines === false) {
            return $template;
        }

        $out = [];
        $inRegion = false;
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === $startMarker) {
                $inRegion = true;
                continue;
            }
            if ($trimmed === $endMarker) {
                $inRegion = false;
                continue;
            }
            if ($inRegion && !$keep) {
                continue;
            }
            $out[] = $line;
        }

        // It always joins with a line feed. This file is deployed to Linux, and a
        // CRLF Caddyfile written from a Windows checkout is a diff that never settles.
        return implode("\n", $out);
    }

    /**
     * Any `{{TOKEN}}` the substitution left behind. A typo in the template would otherwise
     * ship a literal placeholder into a live server config.
     *
     * @return list<string>
     */
    private function unresolvedTokens(string $body): array
    {
        // `< 1` covers both no placeholder surviving, which is 0, and preg's own failure,
        // which is false and compares as 0. A guard of `!== 1 && $matches[0] === []` has
        // its first clause implied by the second: exactly one match is the only case it
        // excludes, and that case has a non-empty $matches[0] anyway. Mutation testing
        // found it as four mutants nothing could kill, because a redundant condition has no
        // input that distinguishes it.
        if (preg_match_all('/\{\{[A-Z_]+\}\}/', $body, $matches) < 1) {
            return [];
        }

        return array_values(array_unique($matches[0]));
    }
}
