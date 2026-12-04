<?php

declare(strict_types=1);

namespace Tests\Support\Site;

use Site\Content\AppNames;
use Site\Content\ContentChecker;
use Site\Content\Covers;
use Site\Content\TaskCatalog;
use Site\Content\UiNames;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Writes a disposable site root whose `content/` holds the given pages.
 */
trait WritesSiteContent
{
    use CreatesTemporaryDirectories;

    /**
     * @param array<string, string> $files Contents by path under `content/`, such as `guides/a/_group.md`.
     * @param list<string> $shots Shot names that get a file in the dark theme.
     * @return string The site root, holding `content/`, `templates/` and `public/shots/`.
     */
    protected function writeSite(array $files, array $shots = []): string
    {
        $root = $this->createTemporaryDirectory('site');
        foreach ($files as $path => $source) {
            $file = $root . '/content/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }
            file_put_contents($file, $source);
        }

        mkdir($root . '/public/shots/dark', 0o777, true);
        foreach ($shots as $shot) {
            file_put_contents($root . '/public/shots/dark/' . $shot . '.jpg', 'jpeg');
        }

        return $root;
    }

    /**
     * The page check of a site `writeSite()` wrote, with the given app names and UI names.
     *
     * A covers path is read under the site root, and the API description has no route.
     *
     * @param list<string> $uiNames
     */
    protected function contentChecker(string $root, ?AppNames $names = null, array $uiNames = [], ?TaskCatalog $tasks = null): ContentChecker
    {
        $names ??= new AppNames([]);

        return new ContentChecker(
            $root . '/content',
            $root . '/public/shots',
            $names,
            UiNames::of([...$uiNames, ...$names->labels()]),
            new Covers($root, $names, []),
            $tasks,
        );
    }

    protected static function group(string $title, int $order): string
    {
        return "---\ntitle: {$title}\norder: {$order}\n---\n";
    }

    /**
     * A page whose header covers the site's own `content` folder, unless `$extra` sets covers.
     */
    protected static function page(string $title, int $order, string $body = '', string $extra = ''): string
    {
        $covers = str_contains($extra, 'covers:') ? '' : "covers: content\n";

        return "---\ntitle: {$title}\ndescription: About {$title}.\norder: {$order}\n{$covers}{$extra}---\n\n{$body}";
    }
}
