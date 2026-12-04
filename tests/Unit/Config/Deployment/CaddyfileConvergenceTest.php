<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Deployment\CaddyfileRenderer;
use App\Config\Deployment\CaddyfileSettingsFactory;
use App\Config\Deployment\FfiSupply;
use PHPUnit\Framework\TestCase;

/**
 * The Caddyfile on disk must be exactly what config.json + Caddyfile.template render.
 *
 * Generating it is why the file exists. A generator nobody re-runs is worse than a
 * hand-edited file: the Caddyfile keeps working, config.json says something else, and
 * the next person to trust the settings gets a server that does not match them. Same
 * shape as the schema's convergence test. The artifact and its source stay in step or
 * the build fails.
 *
 * When this fails the fix is never to edit the Caddyfile:
 *
 * php bin/render-caddyfile.php --write
 *
 * The source is the *active* config.json. The one in the data root, the same file
 * `bin/render-caddyfile.php` reads. config.json is not committed (it holds the Mercure
 * secrets), so on a checkout that has never been booted there is nothing to render from
 * and this skips. It still fires everywhere it can act on the answer: the deployment
 * box and any working install.
 *
 * The rendered Caddyfile is not committed either. It inlines both Mercure JWT keys,
 * so tracking it put them in every clone and every historical commit
 * ({@see TrackedFilesCarryNoSecretsTest}, which is the ratchet keeping it untracked).
 * Its absence is therefore an ordinary state of a fresh checkout, not a failure: a
 * missing file means "nothing rendered here yet", which is a skip for the same reason a
 * missing config.json is. A *mismatched* file is still a hard failure. That is drift,
 * and drift is what this test exists to catch.
 */
final class CaddyfileConvergenceTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    public function testTheCommittedCaddyfileMatchesTheRenderedOutput(): void
    {
        $template = file_get_contents(self::REPO_ROOT . '/Caddyfile.template');
        self::assertNotFalse($template, 'Caddyfile.template is missing');

        // The template is read from the repo; the RENDERED file is read from the data
        // root, and asking AppDataRoot rather than assuming they are siblings is the point
        //. They stopped being siblings when the render moved out of the program directory
        // so a container could run as any uid.
        AppDataRoot::resetForTests();
        $caddyfilePath = AppDataRoot::caddyfilePath();
        if (!is_file($caddyfilePath)) {
            self::markTestSkipped(
                'No rendered Caddyfile at ' . $caddyfilePath . ' — it is untracked (it would carry the '
                . 'Mercure keys). Render one with: php bin/render-caddyfile.php --write',
            );
        }
        $rendered = file_get_contents($caddyfilePath);
        self::assertNotFalse($rendered, 'Caddyfile exists but could not be read');

        $configPath = AppDataRoot::configJsonPath();
        if (!is_file($configPath)) {
            self::markTestSkipped(
                'No active config.json at ' . $configPath . ' — boot the app once to create it.',
            );
        }

        // Through the same factory the CLI uses, so this really does test the shipped
        // path rather than a re-implementation of it that could drift on its own.
        $config = new Config([], $configPath);
        $settings = (new CaddyfileSettingsFactory())->fromConfig($config);

        $result = (new CaddyfileRenderer())->render($template, $settings, FfiSupply::none());
        self::assertTrue(
            $result->isSuccess(),
            "config.json does not render a valid Caddyfile:\n" . $result->getMessage(),
        );

        self::assertSame(
            $result->getValue(),
            $rendered,
            "The Caddyfile on disk is not what config.json + Caddyfile.template render.\n"
            . "Do NOT edit the Caddyfile — edit the template or the `server.*` keys, then run:\n"
            . '    php bin/render-caddyfile.php --write',
        );
    }
}
