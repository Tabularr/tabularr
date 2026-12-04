<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds `public/index.php` to its own tree's `vendor/`, so a release tree never runs on
 * packages that happen to sit above it.
 */
final class SiteFrontControllerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string INDEX = __DIR__ . '/../../../site/public/index.php';

    public function testATreeWithNoVendorFolderAnswers500RatherThanLoadingTheOneAboveIt(): void
    {
        $root = $this->createTemporaryDirectory('site-tree');
        mkdir($root . '/vendor');
        file_put_contents($root . '/vendor/autoload.php', "<?php\nprint 'loaded the vendor above the tree';\n");
        mkdir($root . '/site/public', 0o777, true);
        file_put_contents($root . '/site/public/index.php', (string) file_get_contents(self::INDEX));

        $output = $this->runScript($root . '/site/public/index.php');

        self::assertStringNotContainsString('loaded the vendor above the tree', $output);
        self::assertStringContainsString('The site has no vendor folder.', $output);
    }

    private function runScript(string $script): string
    {
        $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }
}
