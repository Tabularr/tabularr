<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\Kernel32DirectoryChanges;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Calls the real kernel32 binding on a temporary folder, so it runs only on Windows. */
#[RequiresOperatingSystemFamily('Windows')]
final class Kernel32DirectoryChangesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private Kernel32DirectoryChanges $binding;

    private \FFI $kernel32;

    private string $root = '';

    /** @var list<int> */
    private array $handles = [];

    protected function setUp(): void
    {
        $binding = Kernel32DirectoryChanges::shared();
        if ($binding === null) {
            self::markTestSkipped('FFI cannot reach kernel32 in this PHP.');
        }
        $this->binding = $binding;
        $this->kernel32 = \FFI::cdef('typedef intptr_t HANDLE;
            HANDLE CreateFileW(const void *name, uint32_t access, uint32_t share, void *attributes, uint32_t disposition, uint32_t flags, HANDLE template);', 'kernel32.dll');
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('kernel32-watch'));
    }

    protected function tearDown(): void
    {
        foreach ($this->handles as $handle) {
            $this->binding->close($handle);
        }
    }

    public function testAnArmedReadCompletesWithTheChangeAndCarriesItsAttributes(): void
    {
        $handle = $this->open();
        self::assertSame(0, $this->binding->arm($handle, true));
        self::assertNull($this->binding->collect($handle), 'A read with no change is pending.');

        file_put_contents($this->root . '/probe.txt', 'x');
        $this->binding->wait([$handle], 2000);
        $read = $this->binding->collect($handle);

        self::assertNotNull($read);
        self::assertSame(0, $read['error']);
        self::assertGreaterThanOrEqual(84, strlen($read['bytes']), 'An extended entry has an 84-byte header.');
        self::assertStringContainsString('probe.txt', mb_convert_encoding(substr($read['bytes'], 84), 'UTF-8', 'UTF-16LE'));
    }

    public function testAWaitReturnsAtItsTimeoutWhenNothingChanges(): void
    {
        $handle = $this->open();
        $this->binding->arm($handle, false);

        $startedAt = hrtime(true);
        $this->binding->wait([$handle], 200);
        $elapsed = (hrtime(true) - $startedAt) / 1e6;

        self::assertGreaterThanOrEqual(150, $elapsed);
        self::assertLessThan(1000, $elapsed);
        self::assertNull($this->binding->collect($handle));
    }

    /**
     * A read completes on the first change, and the changes that follow before the next arm
     * collect in the kernel. More than the 64 KB buffer holds complete that next read with
     * zero bytes and no error.
     */
    public function testChangesThatOverflowTheBufferCompleteTheNextReadEmpty(): void
    {
        $handle = $this->open();
        $this->binding->arm($handle, true);
        for ($i = 0; $i < 1500; $i++) {
            file_put_contents(sprintf('%s/overflowing-file-%04d.txt', $this->root, $i), 'x');
        }
        $this->binding->wait([$handle], 2000);
        self::assertNotSame('', $this->binding->collect($handle)['bytes'] ?? '', 'The first read holds the first change.');
        $this->binding->arm($handle, true);
        $this->binding->wait([$handle], 2000);

        self::assertSame(['bytes' => '', 'error' => 0], $this->binding->collect($handle));
        self::assertSame(0, $this->binding->arm($handle, true), 'The next read arms normally.');
    }

    public function testACloseCancelsWithoutWaitingAndIsSafeTwice(): void
    {
        $handle = $this->open();
        $this->binding->arm($handle, true);
        $this->handles = [];

        $startedAt = hrtime(true);
        $this->binding->close($handle);
        $this->binding->close($handle);

        self::assertLessThan(100, (hrtime(true) - $startedAt) / 1e6);
        self::assertNotSame(0, $this->binding->collect($handle)['error'] ?? 0, 'A closed directory has no read to collect.');
    }

    public function testArmingAHandleThatIsNotADirectoryFails(): void
    {
        self::assertNotSame(0, $this->binding->arm(-1, false));
        $this->binding->close(-1);
    }

    /** A directory handle opened the way the opener child opens one. */
    private function open(): int
    {
        $wide = mb_convert_encoding($this->root, 'UTF-16LE', 'UTF-8') . "\0\0";
        $name = $this->kernel32->new('char[' . strlen($wide) . ']');
        \FFI::memcpy($name, $wide, strlen($wide));
        // @phpstan-ignore method.notFound (bound dynamically by the cdef in setUp())
        $handle = $this->kernel32->CreateFileW($name, 1, 7, null, 3, 0x42000000, 0);
        self::assertIsInt($handle);
        self::assertNotSame(-1, $handle);
        $this->handles[] = $handle;

        return $handle;
    }
}
