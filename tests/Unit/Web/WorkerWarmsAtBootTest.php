<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Core\Utils\TitleNormalizer;
use App\Web\WebKernel;
use PHPUnit\Framework\TestCase;

/**
 * A web worker compiles the title transliterator, and has ICU load its tables, at its boot, before
 * it takes a request, so the first Title Matching page a newly started worker serves does not wait
 * 84 ms for them. The checks read what the code does rather than time it, so the machine's load
 * cannot change a verdict.
 */
final class WorkerWarmsAtBootTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The warm runs once per worker, at boot, before the loop takes its first request. */
    public function testTheWorkerWarmsBeforeItsLoop(): void
    {
        $entry = file_get_contents(self::ROOT . '/web/index.php');
        self::assertIsString($entry);

        self::assertMatchesRegularExpression('/\$startBackgroundServices\(\);\s*(?:\/\/[^\n]*\n\s*)*\$kernel->warmWorker\(\);/', $entry);
        self::assertSame(1, substr_count($entry, '$kernel->warmWorker()'));
        self::assertLessThan(strpos($entry, 'while (frankenphp_handle_request('), strpos($entry, '$kernel->warmWorker()'));
    }

    /**
     * The kernel warms the title transliterator, and only when this server runs workers, because
     * boot runs again on every request in classic mode.
     */
    public function testTheKernelWarmsTheTitleTransliteratorInWorkerModeOnly(): void
    {
        $method = new \ReflectionMethod(WebKernel::class, 'warmWorker');
        $file = $method->getFileName();
        self::assertIsString($file);
        $body = implode('', array_slice((array) file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

        self::assertStringContainsString('TitleNormalizer::warm();', $body);
        self::assertStringContainsString("fileSettingBool('server.worker_mode')", $body);
        self::assertStringContainsString('FrankenPhpRuntime::extensionAvailable()', $body);
    }

    /**
     * The warm builds the router with every controller once the worker has booted, which took about
     * 550 ms of a new worker's first page on Windows, and a request reads the router it built.
     */
    public function testTheKernelBuildsTheRouterInTheWarm(): void
    {
        $warm = self::body('warmWorker');
        $handle = self::body('dispatchRequest');
        $router = self::body('router');

        self::assertMatchesRegularExpression('/if \(\$this->booted\) \{\s*\$this->router\(\$this->bootstrap->getContainer\(\)\);/', $warm);
        self::assertStringContainsString('$router = $this->router($container);', $handle);
        self::assertStringNotContainsString('RouteTable::register(', $handle);
        self::assertStringContainsString('RouteTable::register(', $router);
        self::assertStringContainsString('if ($this->cachedRouter !== null) {', $router);
    }

    /** After the warm, a title in Han characters folds without compiling or loading anything. */
    public function testTheWarmCompilesTheTransliterator(): void
    {
        TitleNormalizer::warm();

        self::assertTrue(TitleNormalizer::isWarm());
        self::assertSame('kongno jing jie', TitleNormalizer::normalize("\u{7A7A}\u{306E}\u{5883}\u{754C}"));
    }

    private static function body(string $name): string
    {
        $method = new \ReflectionMethod(WebKernel::class, $name);
        $file = $method->getFileName();
        self::assertIsString($file);

        return implode('', array_slice((array) file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
    }
}
