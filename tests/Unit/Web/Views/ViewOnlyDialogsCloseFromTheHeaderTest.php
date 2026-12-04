<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A dialog that only shows something closes from its header's X and Escape, so its footer
 * carries no Close button of its own. A dialog with other footer actions keeps its buttons.
 */
final class ViewOnlyDialogsCloseFromTheHeaderTest extends TestCase
{
    public function testNoFooterHoldsOnlyACloseButton(): void
    {
        $offenders = [];
        $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src/Web/Views'));
        foreach ($views as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all('~<div class="modal-footer[^"]*"[^>]*>(.*?)</div>~s', $source, $footers) === false) {
                continue;
            }
            foreach ($footers[1] as $footer) {
                $buttons = preg_match_all('~<(?:button|a)\b~', $footer);
                $onlyClose = preg_match('~^\s*<button\b[^>]*>\s*Close\s*</button>\s*$~', $footer) === 1;
                if ($buttons === 1 && $onlyClose) {
                    $offenders[] = $file->getFilename();
                }
            }
        }

        self::assertSame([], $offenders);
    }

    /** The task monitor is a view of a run, so its footer holds only actions on the run. */
    public function testTheTaskMonitorFooterHasNoClose(): void
    {
        $footer = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/task-monitor-footer.php');

        self::assertStringNotContainsString('task-monitor.close', $footer);
    }
}
