<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\RuntimeKeyFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

final class RuntimeKeyFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = UnusedTempPath::with('runtime-key-', '.key');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testAMissingKeyIsCreatedOnlyWhenAskedTo(): void
    {
        $file = new RuntimeKeyFile($this->path);

        self::assertNull($file->key(false));
        self::assertFileDoesNotExist($this->path);

        $key = $file->key(true);
        self::assertNotNull($key);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $key);
        self::assertSame($key, (new RuntimeKeyFile($this->path))->key(false), 'every worker reads the one key');
    }

    /** A file that is not a key is never used, and the existing file is not replaced. */
    public function testAFileThatIsNotAKeyYieldsNone(): void
    {
        file_put_contents($this->path, 'short');

        self::assertNull((new RuntimeKeyFile($this->path))->key(true));
        self::assertSame('short', file_get_contents($this->path));
    }
}
