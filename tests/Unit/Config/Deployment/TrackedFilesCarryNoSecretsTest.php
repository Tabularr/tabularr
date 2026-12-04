<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * No file tracked by git may carry a live credential.
 *
 * The rendered `Caddyfile` was committed for the life of this repo with both Mercure
 * JWT keys inlined (`publisher_jwt "…" HS256`), and `src/Config/config.json` was
 * tracked until `d9ebbcde` holding the Sonarr, Radarr, Lidarr and Plex API keys. Git
 * is the worst possible place for that: a secret in a commit is in every clone and
 * every future checkout of that commit, it survives log rotation and file deletion,
 * and it is the artifact most likely to be pushed somewhere public one day.
 *
 * Both files are generated or per-machine, so nothing is lost by not tracking them.
 * `Caddyfile.template` (placeholders only) plus the active config.json render the
 * Caddyfile on demand. This test is the ratchet that keeps it that way.
 *
 * Deliberately shape-based, never value-based: hardcoding the real keys here to grep
 * for them would commit the very secrets it is guarding against.
 */
final class TrackedFilesCarryNoSecretsTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    /** Paths that must never be tracked, with why. */
    private const array FORBIDDEN_PATHS = [
        'Caddyfile'             => 'the rendered Caddyfile inlines both Mercure JWT keys — render it instead: php bin/render-caddyfile.php --write',
        'src/Config/config.json' => 'config.json holds the Mercure keys and every Servarr/Plex API key',
        'config.json'            => 'config.json holds the Mercure keys and every Servarr/Plex API key',
        'data/config.json'       => 'config.json holds the Mercure keys and every Servarr/Plex API key',
    ];

    /**
     * Every Caddy JWT key directive, whatever its value. {@see isPlaceholder()} judges it.
     * Mercure 1 nests `jwt` in the issuer block, and older Caddyfiles carry `*_jwt`.
     */
    private const string JWT_DIRECTIVE_PATTERN = '/^[ \t]*(publisher_jwt|subscriber_jwt|jwt)[ \t]+"([^"]*)"/m';

    /**
 * The two placeholder conventions in this repo, and only those: `{{MERCURE_…}}` in
 * `Caddyfile.template` (what the renderer substitutes) and `<publisher_key>` in prose
 * (`docs/MERCURE_HTMX.md`). Judging the VALUE rather than excluding a file type is
 * what keeps the check honest. A doc is exactly where a real key gets pasted "just
 * as an example", so exempting `*.md` wholesale would blind the scan to the likeliest
 * place for one.
 */
    private static function isPlaceholder(string $value): bool
    {
        $value = trim($value);

        return $value === ''
            || preg_match('/^\{\{[A-Za-z0-9_]+\}\}$/', $value) === 1
            || preg_match('/^<[A-Za-z0-9_ -]+>$/', $value) === 1;
    }

    /** @return list<string> */
    private function trackedFiles(): array
    {
        $command = 'git -C ' . escapeshellarg(realpath(self::REPO_ROOT) ?: self::REPO_ROOT) . ' ls-files 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);

        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files unavailable here (deployed copy without .git?): ' . implode(' ', $output));
        }

        return $output;
    }

    public function testTheRenderedCaddyfileAndConfigJsonAreNotTracked(): void
    {
        $tracked = $this->trackedFiles();

        // Floor first. A `git ls-files` that returned a short or empty list would make
        // every assertion below pass while proving nothing. The exact shape of a gate
        // that scans nothing and reports clean.
        self::assertGreaterThan(
            500,
            count($tracked),
            'git ls-files returned only ' . count($tracked) . ' paths; the scan is not seeing the repo.',
        );
        self::assertContains(
            'Caddyfile.template',
            $tracked,
            'Caddyfile.template must stay tracked — it is the secret-free source the Caddyfile renders from.',
        );

        foreach (self::FORBIDDEN_PATHS as $path => $why) {
            self::assertNotContains(
                $path,
                $tracked,
                sprintf('%s must not be tracked: %s. Untrack it: git rm --cached %s', $path, $why, $path),
            );
        }
    }

    public function testNoTrackedFileContainsARenderedMercureJwtKey(): void
    {
        $offenders = [];
        foreach ($this->trackedFiles() as $relative) {
            $absolute = self::REPO_ROOT . '/' . $relative;
            if (!is_file($absolute) || filesize($absolute) > 2_000_000) {
                continue;
            }
            $contents = file_get_contents($absolute);
            if ($contents === false || preg_match_all(self::JWT_DIRECTIVE_PATTERN, $contents, $all, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($all as $match) {
                if (!self::isPlaceholder($match[2])) {
                    $offenders[] = $relative . ' (' . $match[1] . ')';
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A tracked file carries a rendered Mercure JWT key:\n  " . implode("\n  ", $offenders)
            . "\nKeys belong in the active config.json (untracked). Track the template, not the render.",
        );
    }

    /**
 * The floor for the test above: it only means anything while the directive it greps
 * for still exists somewhere. If the template stopped declaring its `jwt` keys, the
 * scan would sweep a repo that cannot contain the pattern and report clean forever.
 */
    public function testTheTemplateStillDeclaresTheJwtDirectivesAsPlaceholders(): void
    {
        $template = file_get_contents(self::REPO_ROOT . '/Caddyfile.template');
        self::assertNotFalse($template, 'Caddyfile.template is missing');

        self::assertMatchesRegularExpression(
            '/^\s*publisher \{\n\s*jwt\s+"\{\{MERCURE_PUBLISHER_JWT\}\}"/m',
            $template,
            'Caddyfile.template no longer declares the publisher key as a placeholder — the leak scan above is now vacuous.',
        );
        self::assertMatchesRegularExpression(
            '/^\s*subscriber \{\n\s*jwt\s+"\{\{MERCURE_SUBSCRIBER_JWT\}\}"/m',
            $template,
            'Caddyfile.template no longer declares the subscriber key as a placeholder — the leak scan above is now vacuous.',
        );
        preg_match_all(self::JWT_DIRECTIVE_PATTERN, $template, $all, PREG_SET_ORDER);
        foreach ($all as $match) {
            self::assertTrue(
                self::isPlaceholder($match[2]),
                'Caddyfile.template carries a rendered ' . $match[1] . ' value; it must only ever hold {{PLACEHOLDER}}s.',
            );
        }
    }

    /**
 * The value judge is the whole check, so pin both directions of it: a real key must
 * be caught, and each placeholder convention must be allowed. Without this, loosening
 * isPlaceholder() into a rubber stamp would break nothing visible.
 */
    public function testThePlaceholderJudgeAcceptsOnlyPlaceholders(): void
    {
        foreach (['{{MERCURE_PUBLISHER_JWT}}', '<publisher_key>', '', '   '] as $placeholder) {
            self::assertTrue(self::isPlaceholder($placeholder), "should be a placeholder: {$placeholder}");
        }
        // Shaped like the real thing (48 chars of punctuation-heavy base64-ish), never a real value.
        foreach (['Fake=)not!a#Real*key$just%Odd^chars&(Test0000', 'hunter2', '{{ }}', '<a b'] as $secret) {
            self::assertFalse(self::isPlaceholder($secret), "should NOT be a placeholder: {$secret}");
        }
    }
}
