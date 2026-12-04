<?php

declare(strict_types=1);

namespace Tests\Unit\Web;

use App\Core\Utils\TitleNormalizer;
use App\Web\WebKernel;
use PHPUnit\Framework\TestCase;

/**
 * A web worker compiles the title transliterator, and has ICU load its tables, once after its first
 * response, so the first Title Matching page a newly started worker serves does not wait 84 ms for
 * them. The checks read what the code does rather than time it, so the machine's load cannot change
 * a verdict.
 */
final class WorkerWarmsBetweenRequestsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The worker loop's body runs only in worker mode, after the response is sent, and warms once. */
    public function testTheWorkerLoopWarmsOnceAfterItsFirstResponse(): void
    {
        $entry = file_get_contents(self::ROOT . '/web/index.php');
        self::assertIsString($entry);

        self::assertMatchesRegularExpression(
            '/while \(frankenphp_handle_request\(\$workerHandler\)\) \{.*?if \(!\$warmedBetweenRequests\) \{\s*\$warmedBetweenRequests = true;\s*\$kernel->warmBetweenRequests\(\);/s',
            $entry,
        );
        self::assertSame(1, substr_count($entry, '$kernel->warmBetweenRequests()'), 'Boot runs on every request outside worker mode, so the warm stays in the loop.');
    }

    public function testTheKernelWarmsTheTitleTransliterator(): void
    {
        $method = new \ReflectionMethod(WebKernel::class, 'warmBetweenRequests');
        $file = $method->getFileName();
        self::assertIsString($file);
        $lines = array_slice((array) file($file), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        self::assertStringContainsString('TitleNormalizer::warm();', implode('', $lines));
    }

    /** After the warm, a title in Han characters folds without compiling or loading anything. */
    public function testTheWarmCompilesTheTransliterator(): void
    {
        TitleNormalizer::warm();

        self::assertTrue(TitleNormalizer::isWarm());
        self::assertSame('kongno jing jie', TitleNormalizer::normalize("\u{7A7A}\u{306E}\u{5883}\u{754C}"));
    }
}
