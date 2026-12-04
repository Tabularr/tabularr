<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The window Finder opens for Tabularr's disk image, which `deploy/macos/dmg-window.DS_Store`
 * lays out and `build-app.sh` copies into the image's folder as `.DS_Store`.
 *
 * Without that file Finder sorts the two icons by name, so the Applications shortcut stood left
 * of Tabularr and a person dragged from right to left, measured on macOS 27 on 2026-12-02. The
 * test reads the file's records as Finder does, so a layout written by hand, or one whose names
 * no longer match the image's folder, fails here rather than only on a Mac.
 */
final class MacosDiskImageWindowTest extends TestCase
{
    private const string LAYOUT = '/deploy/macos/dmg-window.DS_Store';

    public function testTheImageFolderGetsTheWindowLayout(): void
    {
        $script = (string) file_get_contents(self::root() . '/deploy/macos/build-app.sh');

        self::assertStringContainsString('cp "$MACOS_DIR/dmg-window.DS_Store" "$stage/.DS_Store"', $script);
        self::assertStringContainsString('mv "$1" "$stage/Tabularr.app"', $script);
        self::assertStringContainsString('ln -s /Applications "$stage/Applications"', $script);
    }

    public function testTabularrStandsLeftOfApplicationsOnOneRow(): void
    {
        $records = self::records();
        $tabularr = self::iconCenter($records, 'Tabularr.app');
        $applications = self::iconCenter($records, 'Applications');

        self::assertLessThan($applications[0], $tabularr[0], 'A person drags Tabularr from the left onto Applications on the right.');
        self::assertSame($tabularr[1], $applications[1]);
    }

    public function testTheWindowShowsBothIconsWithNoBarsAndNoSorting(): void
    {
        $records = self::records();
        $window = $records['.']['bwsp'] ?? '';
        $view = $records['.']['icvp'] ?? '';

        if (preg_match('/\{\{\d+, \d+\}, \{(\d+), (\d+)\}\}/', $window, $bounds) !== 1) {
            self::fail('The window has no bounds.');
        }
        foreach (['Tabularr.app', 'Applications'] as $name) {
            [$x, $y] = self::iconCenter($records, $name);
            self::assertGreaterThan(64, $x, $name);
            self::assertLessThan((int) $bounds[1] - 64, $x, $name);
            self::assertLessThan((int) $bounds[2] - 64, $y, $name);
        }
        self::assertStringContainsString('ShowToolbar', $window);
        self::assertStringContainsString('arrangeBy', $view);
        self::assertStringContainsString('none', $view, 'Finder must keep the icons where the file puts them.');
        self::assertSame('icnv', $records['.']['vstl'] ?? '', 'The window opens as icons.');
    }

    public function testTheLayoutIsWhatItsScriptWrites(): void
    {
        $script = (string) file_get_contents(self::root() . '/deploy/macos/dmg-window.py');

        self::assertStringContainsString("'Tabularr.app': (150, ", $script);
        self::assertStringContainsString("'Applications': (450, ", $script);
        $records = self::records();
        self::assertSame([150, 450], [self::iconCenter($records, 'Tabularr.app')[0], self::iconCenter($records, 'Applications')[0]]);
    }

    /**
     * Every record of the file's one leaf, keyed by file name and code, as Finder's buddy
     * allocator and B-tree lay them out: the allocator's table of blocks after the header, the
     * `DSDB` entry that names the tree's header block, and the leaf that block names.
     *
     * @return array<string, array<string, string>>
     */
    private static function records(): array
    {
        $data = (string) file_get_contents(self::root() . self::LAYOUT);
        self::assertSame("\x00\x00\x00\x01Bud1", substr($data, 0, 8), 'The file starts as every .DS_Store does.');
        $body = substr($data, 4);
        $tableOffset = self::u32($body, 4);
        $count = self::u32($body, $tableOffset);
        $blocks = [];
        for ($i = 0; $i < $count; $i++) {
            $blocks[] = self::u32($body, $tableOffset + 8 + 4 * $i);
        }
        $at = $tableOffset + 8 + 4 * intdiv($count + 255, 256) * 256;
        $entries = self::u32($body, $at);
        $at += 4;
        $tree = null;
        for ($i = 0; $i < $entries; $i++) {
            $length = ord($body[$at]);
            $name = substr($body, $at + 1, $length);
            $value = self::u32($body, $at + 1 + $length);
            $at += 5 + $length;
            if ($name === 'DSDB') {
                $tree = $value;
            }
        }
        self::assertNotNull($tree);
        $treeAt = $blocks[$tree] & ~0x1F;
        self::assertSame(0, self::u32($body, $treeAt + 4), 'The tree is one leaf.');
        $leafAt = $blocks[self::u32($body, $treeAt)] & ~0x1F;
        self::assertSame(0, self::u32($body, $leafAt), 'The root is a leaf.');

        $records = [];
        $at = $leafAt + 8;
        for ($i = self::u32($body, $leafAt + 4); $i > 0; $i--) {
            $units = self::u32($body, $at);
            $name = (string) mb_convert_encoding(substr($body, $at + 4, 2 * $units), 'UTF-8', 'UTF-16BE');
            $at += 4 + 2 * $units;
            $code = substr($body, $at, 4);
            $type = substr($body, $at + 4, 4);
            $at += 8;
            [$value, $size] = match ($type) {
                'long', 'shor' => [(string) self::u32($body, $at), 4],
                'type' => [substr($body, $at, 4), 4],
                'bool' => [(string) ord($body[$at]), 1],
                'blob' => [substr($body, $at + 4, self::u32($body, $at)), 4 + self::u32($body, $at)],
                default => self::fail('A record of type ' . $type . ' is not one this file writes.'),
            };
            $records[$name][$code] = $value;
            $at += $size;
        }

        return $records;
    }

    /**
     * @param array<string, array<string, string>> $records
     * @return array{int, int}
     */
    private static function iconCenter(array $records, string $name): array
    {
        $location = $records[$name]['Iloc'] ?? '';
        self::assertSame(16, strlen($location), $name . ' has a place in the window.');

        return [self::u32($location, 0), self::u32($location, 4)];
    }

    private static function u32(string $bytes, int $offset): int
    {
        $value = unpack('N', $bytes, $offset);
        self::assertIsArray($value);
        self::assertIsInt($value[1]);

        return $value[1];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
