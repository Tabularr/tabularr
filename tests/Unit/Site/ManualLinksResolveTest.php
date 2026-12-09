<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every link into the manual names a page that exists, so a manual page that moves to another
 * group, as the five tasks of the Connections category moved out of Manage, fails here at each
 * topic doc, guide, or manual page that still names its old address.
 *
 * A topic doc links a manual page by its file, as `../site/content/manual/<group>/<page>.md`, and
 * a site page links one by its address, as `/manual/<group>/<page>`, or by a file path relative
 * to itself. An anchor after `#` is left to the site check, which reads the page's headings.
 */
final class ManualLinksResolveTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** The tasks of the Connections category, each with the manual page it has. */
    private const array CONNECTIONS_PAGES = [
        'add-release-group-tags',
        'add-streaming-service-tags',
        'set-audio-languages-in-media-manager',
        'add-titles-back-to-media-manager',
        'ask-connections-to-rescan',
    ];

    public function testEveryLinkIntoTheManualNamesAPageThatExists(): void
    {
        $broken  = [];
        $checked = 0;
        foreach ($this->sources() as $file) {
            $text = (string) file_get_contents($file);
            if (preg_match_all('/\]\(([^)\s#]+)(?:#[^)\s]*)?\)/', $text, $matches) === false) {
                continue;
            }
            foreach ($matches[1] as $target) {
                $page = $this->manualPage($file, $target);
                if ($page === null) {
                    continue;
                }
                $checked++;
                if (!is_file($page)) {
                    $broken[] = $this->relative($file) . ' links ' . $target;
                }
            }
        }

        self::assertGreaterThan(500, $checked, 'The docs, the guides, and the manual link many manual pages.');
        self::assertSame([], $broken, 'Each of these links names a manual page that does not exist.');
    }

    #[DataProvider('connectionsPages')]
    public function testEachConnectionsTaskHasItsPageInTheConnectionsGroupAndNoneInManage(string $page): void
    {
        $manual = self::ROOT . '/site/content/manual/';

        self::assertFileExists($manual . 'connection-tasks/' . $page . '.md');
        self::assertFileDoesNotExist($manual . 'manage-tasks/' . $page . '.md');
    }

    /** @return iterable<string, array{string}> */
    public static function connectionsPages(): iterable
    {
        foreach (self::CONNECTIONS_PAGES as $page) {
            yield $page => [$page];
        }
    }

    public function testAnOldAddressIsFoundAndACurrentOneIsNot(): void
    {
        $doc = self::ROOT . '/docs/CONNECTIONS.md';

        self::assertFileDoesNotExist((string) $this->manualPage($doc, '../site/content/manual/manage-tasks/ask-connections-to-rescan.md'));
        self::assertFileExists((string) $this->manualPage($doc, '../site/content/manual/connection-tasks/ask-connections-to-rescan.md'));
        self::assertFileExists((string) $this->manualPage(self::ROOT . '/site/content/guides/connections/bazarr.md', '/manual/connection-tasks/add-release-group-tags'));
        self::assertNull($this->manualPage($doc, 'https://example.com/manual/manage-tasks/x'));
    }

    /**
     * The manual page file a link names, or null for a link that does not lead into the manual.
     */
    private function manualPage(string $from, string $target): ?string
    {
        if (str_starts_with($target, '/manual/')) {
            return self::ROOT . '/site/content' . rtrim($target, '/') . '.md';
        }
        if (preg_match('#^[a-z]+:#', $target) === 1 || !str_ends_with($target, '.md')) {
            return null;
        }
        // The dots resolve without asking the disk, so a link to a missing page still resolves.
        $path = PathNormalizer::collapseTraversal(dirname($from) . '/' . $target);
        $manual = PathNormalizer::collapseTraversal(self::ROOT . '/site/content/manual') . '/';

        return str_starts_with($path, $manual) ? $path : null;
    }

    /** @return list<string> the topic docs, this repository's guidance, and every site page */
    private function sources(): array
    {
        $files = [self::ROOT . '/AGENTS.md', ...(glob(self::ROOT . '/docs/*.md') ?: [])];
        $pages = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/site/content', \FilesystemIterator::SKIP_DOTS));
        foreach ($pages as $page) {
            if ($page instanceof \SplFileInfo && $page->getExtension() === 'md') {
                $files[] = $page->getPathname();
            }
        }

        return $files;
    }

    private function relative(string $file): string
    {
        return substr(PathNormalizer::collapseTraversal($file), strlen(PathNormalizer::collapseTraversal(self::ROOT)) + 1);
    }
}
