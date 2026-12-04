<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * Holds the desktop window's icon and the Windows installer to the files `brand/logo/icons.py`
 * writes from the logo kit.
 *
 * Tauri bakes the icon into the binary at compile time and tells cargo to rebuild for a changed
 * icon only when `bundle.icon` names it. A build with a warm `target/` otherwise keeps the old
 * icon, which is how the first Linux lab build of the new logo came out.
 */
final class DesktopIconTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The sizes Windows picks from by display scale, as `icons.py` writes them. */
    private const array ICO_SIZES = [16, 20, 24, 32, 40, 48, 64, 96, 128, 256];

    public function testTauriNamesBothIconsSoAChangedIconRebuildsTheWindow(): void
    {
        $config = json_decode((string) file_get_contents(self::ROOT . '/desktop/tauri.conf.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertIsArray($config);
        self::assertIsArray($config['bundle'] ?? null);
        self::assertSame(['icons/icon.png', 'icons/icon.ico'], $config['bundle']['icon'] ?? null);
    }

    public function testTheIcoCarriesEverySizeWindowsAsksFor(): void
    {
        $ico = (string) file_get_contents(self::ROOT . '/desktop/icons/icon.ico');
        $head = unpack('vreserved/vtype/vcount', $ico);

        self::assertSame(['reserved' => 0, 'type' => 1, 'count' => count(self::ICO_SIZES)], $head);
        $sizes = [];
        for ($i = 0; $i < $head['count']; $i++) {
            $entry = unpack('Cwidth/Cheight', $ico, 6 + 16 * $i);
            self::assertIsArray($entry);
            self::assertSame($entry['width'], $entry['height']);
            $sizes[] = $entry['width'] === 0 ? 256 : $entry['width'];
        }
        self::assertSame(self::ICO_SIZES, $sizes);
        self::assertSame([512, 512], array_slice((array) getimagesize(self::ROOT . '/desktop/icons/icon.png'), 0, 2));
    }

    public function testTheSplashDrawsTheAppIconInTheKitsColors(): void
    {
        $splash = (string) file_get_contents(self::ROOT . '/desktop/assets/index.html');
        $icon   = (string) file_get_contents(self::ROOT . '/desktop/icons/hicolor/scalable/apps/com.tabularr.tabularr.svg');

        self::assertMatchesRegularExpression('/<div class="mark" aria-hidden="true">(<span><\/span>){9}<\/div>/', $splash);
        // The slate ground, the paper rows, the teal row and the gold cell are the icon's own fills.
        foreach (['#39424c', '#f2f2f2', '#1c998d', '#f8c143'] as $fill) {
            self::assertStringContainsString('fill="' . $fill . '"', $icon, 'The app icon no longer uses ' . $fill . '.');
            self::assertStringContainsString('background: ' . $fill . ';', $splash, 'The splash mark does not paint ' . $fill . '.');
        }
    }

    public function testTheSplashSetsTheKitsWordmarkUnderTheGrid(): void
    {
        $splash = (string) file_get_contents(self::ROOT . '/desktop/assets/index.html');

        self::assertMatchesRegularExpression(
            '/<div class="lockup">\s*<div class="mark"[^>]*>(<span><\/span>){9}<\/div>\s*<img class="wordmark" src="tabularr-wordmark\.svg"[^>]*alt="Tabularr">/',
            $splash,
        );
        self::assertFileEquals(
            self::ROOT . '/brand/logo/kit/svg/wordmark/tabularr-wordmark-dark.svg',
            self::ROOT . '/desktop/assets/tabularr-wordmark.svg',
            'The splash wordmark is not the one icons.py copies from the logo kit.',
        );
    }

    /**
     * The macOS icon holds the hicolor PNGs as they are, and its 16 and 32 pixel entries are
     * run-length ARGB, because macOS draws a PNG there as noise in System Settings' lists.
     */
    public function testTheMacIconHoldsTheAppIconInTheTypesIconutilWrites(): void
    {
        $icns = (string) file_get_contents(self::ROOT . '/desktop/icons/icon.icns');
        self::assertSame('icns', substr($icns, 0, 4));
        self::assertSame(strlen($icns), self::bigEndian($icns, 4));
        $entries = [];
        for ($at = 8; $at < strlen($icns); $at += $length) {
            $length = self::bigEndian($icns, $at + 4);
            self::assertGreaterThan(8, $length);
            $entries[substr($icns, $at, 4)] = substr($icns, $at + 8, $length - 8);
        }

        $pngs = ['ic11' => 32, 'ic12' => 64, 'ic07' => 128, 'ic13' => 256, 'ic08' => 256, 'ic14' => 512, 'ic09' => 512];
        self::assertSame(['ic04', 'ic05', ...array_keys($pngs), 'ic10'], array_keys($entries));
        foreach ($pngs as $type => $size) {
            $png = (string) file_get_contents(self::ROOT . "/desktop/icons/hicolor/{$size}x{$size}/apps/com.tabularr.tabularr.png");
            self::assertSame($png, $entries[$type], "{$type} is not the {$size} px app icon. Run python brand/logo/build.py.");
        }
        self::assertStringStartsWith("\x89PNG", $entries['ic10']);
        foreach (['ic04' => 16, 'ic05' => 32] as $type => $size) {
            self::assertStringStartsWith('ARGB', $entries[$type]);
            self::assertSame(self::hicolorPixels($size), self::argbPixels($entries[$type], $size), "{$type} is not the {$size} px app icon. Run python brand/logo/build.py.");
        }
    }

    public function testTheKitCarriesTheIconsTheAppShips(): void
    {
        $kit   = self::ROOT . '/brand/logo/kit';
        $pairs = [
            $kit . '/ico/icon/tabularr-icon-app.ico' => self::ROOT . '/desktop/icons/icon.ico',
            $kit . '/png/icon/tabularr-icon-app-512x512.png' => self::ROOT . '/desktop/icons/icon.png',
            $kit . '/svg/icon/tabularr-icon-app.svg' => self::ROOT . '/desktop/icons/hicolor/scalable/apps/com.tabularr.tabularr.svg',
        ];
        foreach (glob(self::ROOT . '/desktop/icons/hicolor/*x*/apps/com.tabularr.tabularr.png') ?: [] as $png) {
            $size = basename(dirname($png, 2));
            $pairs[$kit . "/png/icon/tabularr-icon-app-{$size}.png"] = $png;
        }
        $tray = self::ROOT . '/deploy/windows/tray-icons';
        $pairs[$kit . '/ico/icon/tabularr-icon-stopped.ico'] = $tray . '/tabularr-tray-stopped.ico';
        $pairs[$kit . '/ico/icon/tabularr-icon-starting.ico'] = $tray . '/tabularr-tray-starting-0.ico';
        $pairs[$kit . '/ico/icon/tabularr-icon-stopping.ico'] = $tray . '/tabularr-tray-stopping-0.ico';
        $pairs[$kit . '/png/icon/tabularr-icon-app-40x40.png'] = self::ROOT . '/desktop/icons/tray/running.png';
        $pairs[$kit . '/png/icon/tabularr-icon-stopped-40x40.png'] = self::ROOT . '/desktop/icons/tray/stopped.png';

        self::assertGreaterThan(10, count($pairs), 'Too few hicolor sizes were read, so this check reads none.');
        foreach ($pairs as $kitFile => $shipped) {
            self::assertFileEquals($kitFile, $shipped, 'The kit and the app hold different icons. Run python brand/logo/build.py.');
        }
    }

    public function testEverySpinTheTrayTurnsHasItsEightFramesAtOneLapInTwoSeconds(): void
    {
        $program = (string) file_get_contents(self::ROOT . '/deploy/windows/shell/tray/TrayIcon.cs');
        $tray    = self::ROOT . '/deploy/windows/tray-icons';

        self::assertStringContainsString('new string[] { "task", "starting", "stopping" }', $program);
        self::assertStringContainsString('SpinMilliseconds = 250;', $program, 'Eight frames of 250 ms go around every two seconds.');
        self::assertStringContainsString('SpinFrames = 8;', $program);
        foreach (['task', 'starting', 'stopping'] as $spin) {
            self::assertStringContainsString("Draw(\"{$spin}\", ", $program);
            for ($step = 0; $step < 8; $step++) {
                self::assertFileExists("{$tray}/tabularr-tray-{$spin}-{$step}.ico");
            }
            self::assertFileDoesNotExist("{$tray}/tabularr-tray-{$spin}-8.ico");
        }
        self::assertFileDoesNotExist($tray . '/tabularr-tray-starting.ico', 'Starting is a spin now, so a still starting icon is left over.');
        self::assertFileDoesNotExist($tray . '/tabularr-tray-stopping.ico', 'Stopping is a spin now, so a still stopping icon is left over.');
    }

    public function testSetupTheUninstallEntryAndEveryShortcutShowTheAppsIcon(): void
    {
        $iss = (string) file_get_contents(self::ROOT . '/deploy/windows/installer/tabularr.iss');

        self::assertStringContainsString('#define SetupIcon SourcePath + "..\..\..\desktop\icons\icon.ico"', $iss);
        self::assertFileExists(self::ROOT . '/deploy/windows/installer/../../../desktop/icons/icon.ico');
        self::assertStringContainsString('#define AppIcon "{app}\deploy\windows\shell\TabularrShell.exe"', $iss);
        self::assertStringContainsString("\nSetupIconFile={#SetupIcon}\n", $iss);
        self::assertStringContainsString("\nUninstallDisplayIcon={#AppIcon}\n", $iss);

        preg_match('/^\[Icons\]\n(.*?)^\[/ms', $iss, $section);
        $entries = preg_split('/\n(?=Name: )/', (string) preg_replace('/^;.*\n/m', '', $section[1] ?? '')) ?: [];
        $entries = array_values(array_filter(array_map(trim(...), $entries), static fn(string $e): bool => str_starts_with($e, 'Name: ')));
        self::assertGreaterThanOrEqual(5, count($entries), 'Too few shortcuts were read, so this check reads none.');
        foreach ($entries as $entry) {
            self::assertTrue(
                str_contains($entry, 'IconFilename: "{#AppIcon}"')
                || str_contains($entry, 'Filename: "{app}\deploy\windows\shell\TabularrShell.exe"')
                || str_contains($entry, 'Filename: "{app}\deploy\windows\shell\TabularrTray.exe"'),
                "A shortcut shows another icon than the app's:\n{$entry}",
            );
        }
        $build = (string) file_get_contents(self::ROOT . '/deploy/windows/shell/build-shell.ps1');
        self::assertStringContainsString('$appIcon = Join-Path $appRoot \'desktop\icons\icon.ico\'', $build);
        self::assertSame(
            2,
            substr_count($build, '(\'/win32icon:"\' + $appIcon + \'"\')'),
            'The launcher or the tray program shows another icon than the app\'s.',
        );
    }
    /**
     * An icns ARGB entry's pixels in GD's form, alpha 0 opaque to 127 clear, each channel
     * unpacked from its run-length form.
     *
     * @return list<int>
     */
    private static function argbPixels(string $entry, int $size): array
    {
        $count = $size * $size;
        $planes = '';
        for ($at = 4; strlen($planes) < 4 * $count;) {
            $byte = ord($entry[$at]);
            if ($byte < 0x80) {
                $planes .= substr($entry, $at + 1, $byte + 1);
                $at += $byte + 2;
            } else {
                $planes .= str_repeat($entry[$at + 1], $byte - 0x80 + 3);
                $at += 2;
            }
        }
        self::assertSame(strlen($entry), $at, 'The entry ends where its four channels do.');
        $pixels = [];
        for ($i = 0; $i < $count; $i++) {
            $alpha = 127 - (ord($planes[$i]) >> 1);
            $pixels[] = ($alpha << 24) | (ord($planes[$count + $i]) << 16) | (ord($planes[2 * $count + $i]) << 8) | ord($planes[3 * $count + $i]);
        }

        return $pixels;
    }

    /** @return list<int> A hicolor PNG's pixels as GD reads them. */
    private static function hicolorPixels(int $size): array
    {
        $image = imagecreatefrompng(self::ROOT . "/desktop/icons/hicolor/{$size}x{$size}/apps/com.tabularr.tabularr.png");
        self::assertNotFalse($image);
        $pixels = [];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                self::assertIsInt($pixel);
                $pixels[] = $pixel;
            }
        }

        return $pixels;
    }

    /** The four bytes at an offset, read as a big-endian length. */
    private static function bigEndian(string $bytes, int $at): int
    {
        return (ord($bytes[$at]) << 24) | (ord($bytes[$at + 1]) << 16) | (ord($bytes[$at + 2]) << 8) | ord($bytes[$at + 3]);
    }
}
