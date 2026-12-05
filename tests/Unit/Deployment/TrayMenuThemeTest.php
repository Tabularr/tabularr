<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;
use Tests\Support\Deployment\BuildsTrayProgram;

/**
 * The tray icon's menu follows the Windows theme, asked of the built program.
 *
 * On a dark Windows 11 desktop the menu was drawn light, because the framework's menu has no dark look of
 * its own. The menu now draws dark when the taskbar is dark and light when it is light, and every text
 * on it, offered or not, reads at a contrast of 4.5 to 1 or more.
 */
final class TrayMenuThemeTest extends TestCase
{
    use BuildsTrayProgram;

    /** SystemUsesLightTheme 0 is a dark taskbar, and 1 or no value is a light one. */
    public function testTheThemeIsReadFromTheTaskbarsSetting(): void
    {
        self::assertSame(
            "dark True\nlight False\nnone False\ntext False",
            $this->trayCode(<<<'PS1'
                "dark $(Invoke-Internal 'TrayTheme' 'IsDark' @(,[object] [int] 0))"
                "light $(Invoke-Internal 'TrayTheme' 'IsDark' @(,[object] [int] 1))"
                "none $(Invoke-Internal 'TrayTheme' 'IsDark' @(,$null))"
                "text $(Invoke-Internal 'TrayTheme' 'IsDark' @(,[object] '0'))"
                PS1),
        );
    }

    /**
     * The menu's background, as its renderer paints it, is dark or light with the theme, and its text and
     * the text of an item that is not offered read on it.
     */
    public function testTheMenuIsDrawnInTheTheme(): void
    {
        $result = $this->trayCode(<<<'PS1'
            Add-Type -AssemblyName System.Windows.Forms, System.Drawing
            function Luminance([System.Drawing.Color] $c) {
                $parts = foreach ($v in @($c.R, $c.G, $c.B)) { $s = $v / 255; if ($s -le 0.03928) { $s / 12.92 } else { [Math]::Pow(($s + 0.055) / 1.055, 2.4) } }
                return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2]
            }
            function Contrast($a, $b) { $x = Luminance $a; $y = Luminance $b; return ([Math]::Max($x, $y) + 0.05) / ([Math]::Min($x, $y) + 0.05) }
            foreach ($dark in @($true, $false)) {
                $menu = New-Object System.Windows.Forms.ContextMenuStrip
                $offered = $menu.Items.Add('Open Tabularr')
                $status = $menu.Items.Add('Running')
                $status.Enabled = $false
                $tray.GetType('Tabularr.Tray.TrayTheme', $true).GetMethod('Apply', [System.Reflection.BindingFlags]'Static, NonPublic').Invoke($null, [object[]] @($menu.PSObject.BaseObject, [bool] $dark))
                $menu.AutoSize = $false
                $menu.Size = New-Object System.Drawing.Size 40, 40
                $bitmap = New-Object System.Drawing.Bitmap 40, 40
                $g = [System.Drawing.Graphics]::FromImage($bitmap)
                $g.Clear([System.Drawing.Color]::Magenta)
                $menu.Renderer.DrawToolStripBackground((New-Object System.Windows.Forms.ToolStripRenderEventArgs $g, $menu))
                $paper = $bitmap.GetPixel(30, 20)
                $texts = foreach ($item in @($offered, $status)) {
                    $e = New-Object System.Windows.Forms.ToolStripItemTextRenderEventArgs $g, $item, $item.Text, (New-Object System.Drawing.Rectangle 0, 0, 40, 20), ([System.Drawing.Color]::Magenta), $item.Font, ([System.Windows.Forms.TextFormatFlags]::Left)
                    $menu.Renderer.DrawItemText($e)
                    $e.TextColor
                }
                $g.Dispose()
                $shade = if ((Luminance $paper) -lt 0.1) { 'dark' } elseif ((Luminance $paper) -gt 0.8) { 'light' } else { 'neither' }
                "$(if ($dark) { 'dark theme' } else { 'light theme' }): $shade menu, text $([Math]::Round((Contrast $texts[0] $paper), 1) -ge 4.5), not offered $([Math]::Round((Contrast $texts[1] $paper), 1) -ge 4.5) and $($texts[1].ToArgb() -ne $texts[0].ToArgb())"
            }
            PS1);

        self::assertSame(
            "dark theme: dark menu, text True, not offered True and True\n"
            . 'light theme: light menu, text True, not offered True and True',
            $result,
        );
    }

    /** The icon's menu takes the theme each time it opens, so a theme changed while it runs shows. */
    public function testTheIconAppliesTheThemeAsTheMenuOpens(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/shell/tray/TrayIcon.cs');

        self::assertStringContainsString('menu.Opening += delegate { TrayTheme.Apply(menu, TrayTheme.SystemIsDark()); };', $source);
    }
}
