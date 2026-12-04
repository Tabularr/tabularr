<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Each package shape ships the Composer class map its update path needs.
 *
 * The `.deb` and the `.rpm` ship an optimized map that is not authoritative, because an
 * installed package can be updated by syncing a checkout over `/opt/tabularr`. An
 * authoritative map never finds a class added after the build, and PHP-DI then answers 500
 * with "No entry or class found". The Windows installer and the image keep the authoritative
 * map, because nothing syncs a checkout over either. Asserted against the build scripts'
 * source, as `StagedPayloadComposerScriptsTest` is.
 */
final class ShippedClassMapTest extends TestCase
{
    private const string LINUX_STAGE = 'deploy/linux/stage-payload.sh';

    /** The builders whose program tree changes only through a newer build. */
    private const array AUTHORITATIVE_BUILDERS = [
        'deploy/windows/installer/build-installer.ps1',
        'deploy/docker/Dockerfile',
    ];

    public function testTheLinuxPackagesShipAMapThatFallsBackToPsr4(): void
    {
        $invocation = $this->autoloaderInvocation(self::LINUX_STAGE);

        self::assertStringContainsString(
            '--optimize-autoloader',
            $invocation,
            self::LINUX_STAGE . " no longer optimizes the shipped class map:\n  $invocation",
        );
        self::assertStringNotContainsString(
            '--classmap-authoritative',
            $invocation,
            self::LINUX_STAGE . ' ships an authoritative class map, so a class synced into '
            . "/opt/tabularr after the build is never found and the app answers 500:\n  $invocation",
        );
    }

    public function testComposerJsonDoesNotMakeEveryClassMapAuthoritative(): void
    {
        $composer = json_decode($this->read('composer.json'), true);
        self::assertIsArray($composer, 'composer.json is not readable JSON.');

        $config = is_array($composer['config'] ?? null) ? $composer['config'] : [];

        self::assertNotTrue(
            $config['classmap-authoritative'] ?? false,
            'composer.json sets config.classmap-authoritative, which overrides the Linux '
            . "stage's --optimize-autoloader and makes the .deb and .rpm map authoritative.",
        );
    }

    public function testTheInstallerAndTheImageKeepTheAuthoritativeMap(): void
    {
        foreach (self::AUTHORITATIVE_BUILDERS as $builder) {
            $invocation = $this->autoloaderInvocation($builder);

            self::assertStringContainsString(
                '--classmap-authoritative',
                $invocation,
                "$builder changed its class map. If this shape can now be updated by a synced "
                . "checkout, move it into the Linux test above and update its comment:\n  $invocation",
            );
        }
    }

    /**
     * The extractor finds a real command and skips comments, log strings and vendor-only installs.
     */
    public function testTheExtractorFindsOnlyCommandsThatWriteTheAutoloader(): void
    {
        $source = implode("\n", [
            '# composer install --no-dev --classmap-authoritative',
            'log "composer install --no-dev (this is the shipped vendor/)"',
            "Write-Log 'composer install --no-dev'",
            'RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction',
            'if ! run_composer install "--working-dir=$HELP_SITE" --no-dev --no-scripts >&2; then',
            '(cd "$APP_STAGE" && run_composer install --no-dev --optimize-autoloader >&2)',
            'RUN composer dump-autoload --no-dev --classmap-authoritative',
        ]);

        self::assertSame(
            [
                '(cd "$APP_STAGE" && run_composer install --no-dev --optimize-autoloader >&2)',
                'RUN composer dump-autoload --no-dev --classmap-authoritative',
            ],
            self::autoloaderInvocations($source),
        );
    }

    /**
     * The one command in a builder that writes `vendor/autoload.php`.
     *
     * A builder with none or several fails here, because the assertions above would then
     * check a line the build does not run.
     */
    private function autoloaderInvocation(string $builder): string
    {
        $found = self::autoloaderInvocations($this->read($builder));

        self::assertCount(
            1,
            $found,
            "$builder should hold exactly one composer command that writes the autoloader, "
            . 'found ' . count($found) . '. The build moved or its spelling changed.',
        );

        return $found[0];
    }

    /**
     * Lines that run `composer install` or `composer dump-autoload` and write the autoloader.
     *
     * A match inside a quoted string is a log line, so a line counts only when an even number
     * of quotes precedes the match. `--no-autoloader` marks an install that writes none, and
     * `--working-dir` one into another tree, such as the help build's copy of the site.
     *
     * @return list<string>
     */
    private static function autoloaderInvocations(string $source): array
    {
        $found = [];

        foreach (explode("\n", $source) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || str_contains($line, '--no-autoloader') || str_contains($line, '--working-dir=')) {
                continue;
            }

            if (preg_match('/composer (?:install|dump-autoload)\b/', $line, $match, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $before = substr($line, 0, $match[0][1]);

            if ((substr_count($before, '"') + substr_count($before, "'")) % 2 === 0) {
                $found[] = $line;
            }
        }

        return $found;
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        self::assertFileExists($path, "$relative has moved, so this test checks nothing.");

        return (string) file_get_contents($path);
    }
}
