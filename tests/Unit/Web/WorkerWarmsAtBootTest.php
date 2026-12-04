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

    /** After the warm, a title in Han characters folds without compiling or loading anything. */
    public function testTheWarmCompilesTheTransliterator(): void
    {
        TitleNormalizer::warm();

        self::assertTrue(TitleNormalizer::isWarm());
        self::assertSame('kongno jing jie', TitleNormalizer::normalize("\u{7A7A}\u{306E}\u{5883}\u{754C}"));
    }
}
