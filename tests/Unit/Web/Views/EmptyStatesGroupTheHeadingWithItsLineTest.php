<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Every empty state that has a heading and a line under it keeps the two in one group, the
 * `.empty-state__text` that `App\Web\Presenters\EmptyState` and `app/empty-state` write.
 *
 * The box spaces its groups apart by one gap, so a heading and a line outside a group of their
 * own would stand as far apart as the picture and the buttons, and the line would float away
 * from the heading it explains. A view writes the group through `EmptyState::text()`, or through
 * `EmptyState::textOpen()` and `textClose()` around a heading and a line that hold markup, and a
 * script writes it only through `app/empty-state`.
 */
#[ReadsFolders('src/Web/Views', 'web/assets/js/app')]
final class EmptyStatesGroupTheHeadingWithItsLineTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    private const string HINT = 'empty-state__hint';

    public function testEveryLineUnderAHeadingInAViewSitsInTheHeadingsGroup(): void
    {
        $loose = [];
        $checked = 0;
        foreach ($this->files('src/Web/Views', 'php') as $relative => $source) {
            $offset = 0;
            while (($at = strpos($source, self::HINT, $offset)) !== false) {
                $offset = $at + 1;
                $checked++;
                $before = substr($source, 0, $at);
                $opened = strrpos($before, 'EmptyState::textOpen()');
                $closed = strrpos($before, 'EmptyState::textClose()');
                $heading = max((int) strrpos($before, 'empty-state__title'), (int) strrpos($before, 'EmptyState::busyTitle('));
                if ($opened === false || ($closed !== false && $closed > $opened) || $heading < $opened) {
                    $loose[] = $relative . ':' . (substr_count($before, "\n") + 1);
                }
            }
        }

        self::assertGreaterThan(5, $checked, 'The guard found no line under a heading to check.');
        self::assertSame([], $loose, 'These lines under a heading stand outside EmptyState::textOpen() and textClose().');
    }

    public function testAScriptWritesTheLineUnderAHeadingOnlyThroughTheEmptyStateModule(): void
    {
        $writers = [];
        foreach ($this->files('web/assets/js/app', 'js') as $relative => $source) {
            if (str_contains($source, self::HINT) && $relative !== 'web/assets/js/app/empty-state.js') {
                $writers[] = $relative;
            }
        }

        self::assertSame([], $writers, 'These scripts write a line under a heading without app/empty-state.');
    }

    /** @return iterable<string, string> */
    private function files(string $folder, string $extension): iterable
    {
        $root = (string) realpath(self::ROOT);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === $extension) {
                yield str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
