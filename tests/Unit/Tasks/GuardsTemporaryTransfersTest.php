<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\Models\Result;
use Infection\StreamWrapper\IncludeInterceptor;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\GuardsTemporaryTransfers;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies that native transfer scopes preserve the existing file wrapper. */
final class GuardsTemporaryTransfersTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use GuardsTemporaryTransfers;

    private function intercepted(): bool
    {
        $stream = fopen(__FILE__, 'rb');
        self::assertIsResource($stream);
        $intercepted = (stream_get_meta_data($stream)['wrapper_data'] ?? null) instanceof IncludeInterceptor;
        fclose($stream);
        return $intercepted;
    }

    public function testLoadingTheInterceptorDoesNotEnableItAfterATransfer(): void
    {
        $source = $this->createTemporaryFile('native-wrapper', 'source.php');
        IncludeInterceptor::intercept($source, $source);
        self::assertFalse($this->intercepted());
        try {
            $result = self::withNativeFileStreams(static fn(): Result => Result::success());
            self::assertTrue($result->isSuccess());
            self::assertFalse($this->intercepted());
        } finally {
            if ($this->intercepted()) {
                IncludeInterceptor::disable();
            }
        }
    }

    public function testAnActiveInterceptorIsRestoredAfterATransfer(): void
    {
        $source = $this->createTemporaryFile('active-wrapper', 'source.php');
        IncludeInterceptor::intercept($source, $source);
        IncludeInterceptor::enable();
        try {
            self::assertTrue($this->intercepted());
            $result = self::withNativeFileStreams(function (): Result {
                self::assertFalse($this->intercepted());
                return Result::success();
            });
            self::assertTrue($result->isSuccess());
            self::assertTrue($this->intercepted());
        } finally {
            IncludeInterceptor::disable();
        }
    }
}
