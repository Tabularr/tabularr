<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Database\Migration\MigrationState;
use App\Core\Logging\LoggerInterface;
use App\Web\Http\Request;
use App\Web\Security\ResponseHeaderPolicy;
use App\Web\Services\MigrationGate;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The pages the app serves when it cannot serve itself carry the nonce their own policy
 * names.
 *
 * {@see ViewsCarryTheCspNonceTest} reads the views and cannot see this. Every gate view
 * already spells `nonce="<?= $cspNonce ?>"`, which is what a source scan asks for, and the
 * defect was one render path that never populated that global: {@see MigrationGate} runs
 * ahead of {@see \App\Web\Services\WebRuntimeBootstrapper::beginRequest()}, so the gate went
 * out with `nonce=""` while the header named a real one. The browser refused the cascade and
 * the status poll, and the page shown when the app is already in trouble arrived as unstyled
 * serif text. A scan of the tags cannot tell a populated global from an empty one, so these
 * cases render the page and compare it against the policy that ships with it.
 *
 * The comparison is the assertion, not the presence of an attribute. A nonce is only worth
 * anything when it is the one the header carries, so an empty nonce and a stale nonce fail
 * here the same way, which is how a browser treats them.
 */
final class GateShellCarriesTheRequestNonceTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /**
     * Every `nonce="…"` in a rendered document.
     *
     * @return list<string>
     */
    private static function nonces(string $html): array
    {
        preg_match_all('/<(?:style|script)\b[^>]*\bnonce="([^"]*)"/i', $html, $matches);

        return $matches[1];
    }

    /** The nonce the policy admits, read back out of the header it sent. */
    private static function admittedNonce(string $policy): string
    {
        preg_match('/\'nonce-([^\']+)\'/', $policy, $matches);

        return $matches[1] ?? '';
    }

    public function testTheMigrationGateStampsTheNonceItsOwnPolicyAdmits(): void
    {
        $statePath = $this->createTemporaryDirectory('gate-nonce') . '/gate-state.json';
        $state = new MigrationState($statePath);
        self::assertSucceeded($state->markRunning(76, 77, 'Add mediamanager_custom_formats.include_when_renaming.'));

        $nonce = ResponseHeaderPolicy::mintNonce();
        $launcher = self::createStub(\App\Core\Database\Migration\MigrationRunnerLauncher::class);
        $launcher->method('ensureRunning')->willReturn(\App\Core\Models\Result::success('A migration runner is already active.')->withCategory('test'));
        $gate = new MigrationGate(
            $state,
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            self::createStub(LoggerInterface::class),
            \App\Core\Files\AppStorageVerdict::fromBootProbes([]),
            $launcher,
            self::createStub(\App\Core\Files\AppDiskSpace::class),
        );

        $response = $gate->blockingResponse(new Request('GET', '/media'), $nonce);
        self::assertNotNull($response);

        $response = (new ResponseHeaderPolicy())->apply($response, false, $nonce);
        $html = (string) $response->getBody();
        $policy = (string) ($response->getHeaders()[ResponseHeaderPolicy::CSP_HEADER] ?? '');

        self::assertNotSame('', $policy, 'The gate page is a document, so it ships with a policy.');

        $found = self::nonces($html);
        self::assertNotSame([], $found, 'The gate shell inlines a style cascade and a status poll.');
        self::assertSame(
            [$nonce],
            array_values(array_unique($found)),
            "The migration gate stamped a nonce the policy does not admit, so the browser refuses\n"
            . "the whole cascade and the page renders as unstyled serif text. Thread this request's\n"
            . 'nonce into every render the gate makes.',
        );
        self::assertSame($nonce, self::admittedNonce($policy));
    }

    /**
     * The call sites, because a second gate page is written by copying the first.
     *
     * Two classes render `layout-gate.php` and both run before the template global exists,
     * so the nonce reaches the shell as data or not at all. A third one added later inherits
     * the defect rather than the fix, and its symptom is a page nobody renders until the day
     * the app is broken, which is the worst moment to discover it.
     */
    public function testEveryGateShellRenderPassesANonce(): void
    {
        $offenders = [];
        $appRoot = dirname(__DIR__, 4) . '/src';

        /** @var \SplFileInfo $file */
        foreach (new \RegexIterator(
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($appRoot)),
            '/\.php$/',
        ) as $file) {
            $source = (string) file_get_contents($file->getPathname());
            if (!str_contains($source, "layout-gate.php'")) {
                continue;
            }

            // The render and the array literal that follows it, up to the closing `]);`.
            preg_match_all('/render\(\s*\'layout-gate\.php\'.*?\]\s*\)/s', $source, $calls);
            foreach ($calls[0] as $call) {
                if (!str_contains($call, "'cspNonce'")) {
                    $offenders[] = $file->getPathname();
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A gate shell rendered without a `cspNonce` key goes out with `nonce=\"\"`. The template\n"
            . "global every other page reads is published by beginRequest(), which the gate paths run\n"
            . 'ahead of, so this one arrives as data or not at all:' . "\n  "
            . implode("\n  ", array_unique($offenders)),
        );
    }
}
