<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Fails on a navigation path in the site's text that joins its steps with a comma.
 *
 * A path reads `Settings → Libraries` on every page, in the names file and in the API
 * description, as site/README.md "Prose on the site" and CODING_STANDARDS write it. The
 * changelog keeps the wording each release shipped with, so its highlights are not read.
 */
final class SiteNavigationPathsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** `Settings, Libraries`, `*Settings*, *Libraries*` as two UI names, and either over a line wrap. */
    private const string COMMA_PATH = '/\*?\bSettings\*?,\s+\*?[A-Z][A-Za-z]*\*?/';

    public function testNoPageWritesAPathWithACommaBetweenItsSteps(): void
    {
        $files = $this->files();
        self::assertGreaterThan(100, count($files), 'Too few files found, so this gate is checking nothing.');

        $offenders = [];
        foreach ($files as $file) {
            foreach ($this->commaPaths((string) file_get_contents(self::ROOT . '/' . $file)) as $problem) {
                $offenders[] = $file . ': ' . $problem;
            }
        }

        self::assertSame([], $offenders, "Write a navigation path as Settings → Libraries:\n" . implode("\n", $offenders));
    }

    public function testTheScanFindsEachCommaForm(): void
    {
        $text = "Open Settings, Libraries.\nOpen Settings → Libraries.\nOpen *Settings*, *Security*.\n"
            . "Its settings, such as the port.\nSettings, then the page.\nValidated as Settings,\n    Triggers validates it.\n";

        self::assertSame([
            'line 1 writes Settings, Libraries',
            'line 3 writes *Settings*, *Security*',
            'line 6 writes Settings, Triggers',
        ], $this->commaPaths($text));
    }

    /**
     * Every file whose text the site or the app's help shows, relative to the repository.
     *
     * @return list<string>
     */
    private function files(): array
    {
        $files = ['site/README.md', 'site/data/app-names.json', 'api/openapi.yaml'];
        foreach (glob(self::ROOT . '/site/templates/*.php') ?: [] as $template) {
            $files[] = 'site/templates/' . basename($template);
        }

        $content = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/site/content', \FilesystemIterator::SKIP_DOTS));
        foreach ($content as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT . '/')));
            if ($file->getExtension() === 'md' && !str_starts_with($path, 'site/content/changelog/')) {
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Each path written with a comma, with the line it starts on and the words it wrote.
     *
     * @return list<string>
     */
    private function commaPaths(string $text): array
    {
        $problems = [];
        preg_match_all(self::COMMA_PATH, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$match, $offset]) {
            $line = substr_count(substr($text, 0, $offset), "\n") + 1;
            $problems[] = 'line ' . $line . ' writes ' . preg_replace('/\s+/', ' ', $match);
        }

        return $problems;
    }
}
