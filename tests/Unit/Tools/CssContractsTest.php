<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The five CSS contracts pass on this tree, so the merge gate enforces them.
 *
 * A landing runs Stylelint itself, and the rest of `npm run lint:css` runs only when a session
 * remembers it. A missing `node` fails rather than skips, because a skipped gate
 * reads like a passing one. docs/STYLE_GUIDELINES.md sections 0 and 2 have the rules.
 */
final class CssContractsTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function contracts(): array
    {
        return [
            'token contract' => ['tools/css-token-contract.mjs', 'CSS token contract passed'],
            'module contract' => ['tools/css-module-contract.mjs', 'CSS module contract passed'],
            'class ownership' => ['tools/css-class-ownership.mjs', 'CSS class ownership passed'],
            'color roles' => ['tools/css-color-roles.mjs', 'CSS color roles passed'],
            'tone contrast' => ['tools/css-tone-contrast.mjs', 'CSS tone contrast passed'],
        ];
    }

    #[DataProvider('contracts')]
    public function testTheContractPasses(string $script, string $passMessage): void
    {
        [$exit, $stdout, $stderr] = self::runNode($script);

        self::assertSame(0, $exit, "node $script failed:\n" . $stdout . $stderr);
        self::assertStringContainsString($passMessage, $stdout);
    }

    /**
     * Runs one contract script with node from PATH, in the repository root.
     *
     * @return array{int, string, string}
     */
    private static function runNode(string $script): array
    {
        $root = dirname(__DIR__, 3);
        $environment = ProcessEnvironment::forChild();
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $stderrPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'css-contract-' . bin2hex(random_bytes(6)) . '.err';

        $process = @proc_open(
            ['node', $root . '/' . $script],
            [1 => ['pipe', 'w'], 2 => ['file', $stderrPath, 'w']],
            $pipes,
            $root,
            $environment->getValue(),
        );
        if (!is_resource($process)) {
            @unlink($stderrPath);
            self::fail('node is not on PATH, so the CSS contracts cannot run. Install Node.js; this test does not skip.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $stderr = (string) @file_get_contents($stderrPath);
        @unlink($stderrPath);

        return [$exit, $stdout, $stderr];
    }
}
