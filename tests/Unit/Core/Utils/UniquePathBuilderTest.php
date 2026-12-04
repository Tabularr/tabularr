<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\UniquePathBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see UniquePathBuilder}. The "this path is taken, give me the next free one"
 * helper used when moving files into a shared destination (the trash root, mainly).
 *
 * {@see UniquePathBuilder::buildUniquePathWithSuffix} is exercised against a real temp directory so
 * the `file_exists` collision loop actually runs; {@see UniquePathBuilder::splitFilenameAndExtension}
 * is a pure function and is table-driven.
 */
final class UniquePathBuilderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private UniquePathBuilder $builder;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('upb');
        $this->builder = new UniquePathBuilder();
    }

    private function touch(string $basename): string
    {
        $path = $this->tempDir . '/' . $basename;
        file_put_contents($path, 'x');

        return $path;
    }

    //  buildUniquePath

    //  splitFilenameAndExtension

    /**
     * @param array{string, string} $expected
     */
    #[DataProvider('splitCases')]
    public function testSplitFilenameAndExtension(string $basename, array $expected): void
    {
        self::assertSame($expected, $this->builder->splitFilenameAndExtension($basename));
    }

    /**
     * @return array<string, array{string, array{string, string}}>
     */
    public static function splitCases(): array
    {
        return [
            'empty string'          => ['', ['', '']],
            'simple name + ext'     => ['ep.mkv', ['ep', 'mkv']],
            'no extension'          => ['README', ['README', '']],
            'multiple dots'         => ['a.b.c.mkv', ['a.b.c', 'mkv']],
            'trailing dot'          => ['name.', ['name', '']],
            'dotfile single dot'    => ['.gitignore', ['.gitignore', '']],
            'dotfile with real ext' => ['.env.local', ['.env', 'local']],
        ];
    }
    public function testStorageSuffixKeepsCountersBeforeTheOriginalExtension(): void
    {
        $path = $this->tempDir . '/a.mkv';
        self::assertSame($path . '.trashed', $this->builder->buildUniquePathWithSuffix($path, '.trashed'));
        $this->touch('a.mkv.trashed');
        $this->touch('a_1.mkv.trashed');
        self::assertSame($this->tempDir . '/a_2.mkv.trashed', $this->builder->buildUniquePathWithSuffix($path, '.trashed'));
        self::assertSame($this->tempDir . '/a_2.mkv.trashed', $this->builder->buildUniquePathWithSuffix($path . '.trashed', '.trashed'));
    }

    /** A 254-character episode made a 262-character trash name, which Windows refused as invalid. */
    public function testASuffixOnANameNearTheLimitStillFitsOneName(): void
    {
        $path = $this->tempDir . '/' . str_repeat('n', 250) . '.mkv';

        $first = basename($this->builder->buildUniquePathWithSuffix($path, '.trashed'));
        file_put_contents($this->tempDir . '/' . $first, '');
        $second = basename($this->builder->buildUniquePathWithSuffix($path, '.trashed'));

        foreach ([$first, $second] as $name) {
            self::assertLessThanOrEqual(255, strlen($name));
            self::assertStringEndsWith('.mkv.trashed', $name);
        }
        self::assertNotSame($first, $second);
    }
}
