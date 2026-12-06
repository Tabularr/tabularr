<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * A text field that holds a file path, a folder path, or a file, folder, or library name takes
 * its direction from its own value through dir="auto".
 *
 * The value of a field cannot hold isolate marks, because a person edits and submits it and the
 * marks would be saved with it. So a right-to-left name in a field that reads left to right
 * turns the words beside it around, and dir="auto" lets the browser read the value in the
 * direction of its first letter instead, while the value a person submits stays as typed.
 */
#[ReadsFolders('src/Web/Views')]
final class NameAndPathFieldsReadInTheirOwnDirectionTest extends TestCase
{
    /**
     * Marks in an input's tag that make it a field for a path or a name: a settings folder, the
     * program paths, a folder the settings show read only, a folder chooser, the Move and Copy
     * destination, the rename field, the media location prefixes, the path translation rows,
     * and the library name. A settings field for an address or a network list is neither.
     */
    private const array NAME_OR_PATH = [
        '/name="[a-z_.]*_dir"/',
        '/settings-input-path.*hx-post="\/settings\/validate-tool"/s',
        '/settings-input-path.*\sreadonly\b/s',
        '/name="(?:destination_path|path|new_name|old_prefix|new_prefix|server_path\[\]|client_prefix\[\])"/',
        '/data-setup-map|task-picker-outside-input|id="(?:move-path-path|library-name|setup-library-name)"/',
    ];

    /** Fields every scan must find, so a renamed mark cannot leave the guard checking nothing. */
    private const array MUST_FIND = [
        'src/Web/Views/partials/ctx-dialog-dest-field.php',
        'src/Web/Views/partials/ctx-dialog-path-rename.php',
        'src/Web/Views/partials/settings/libraries/path-modal.php',
        'src/Web/Views/partials/settings/libraries/library-modal.php',
        'src/Web/Views/partials/settings/tools/section-executables.php',
        'src/Web/Views/partials/setup/library-suggestions.php',
    ];

    public function testEveryNameOrPathFieldTakesItsDirectionFromItsValue(): void
    {
        $root = dirname(__DIR__, 4);
        $found = [];
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Web/Views', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            foreach ($this->inputTags((string) file_get_contents($file->getPathname())) as $tag) {
                if (!$this->holdsANameOrAPath($tag)) {
                    continue;
                }
                $found[$relative] = true;
                if (!str_contains($tag, 'dir="auto"')) {
                    $missing[] = $relative . ': ' . preg_replace('/\s+/', ' ', $tag);
                }
            }
        }

        self::assertSame([], array_values(array_diff(self::MUST_FIND, array_keys($found))), 'The guard found none of these fields.');
        self::assertSame([], $missing, 'These name or path fields need dir="auto".');
    }

    private function holdsANameOrAPath(string $tag): bool
    {
        if (str_contains($tag, 'type="hidden"')) {
            return false;
        }
        foreach (self::NAME_OR_PATH as $mark) {
            if (preg_match($mark, $tag) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each `<input …>` tag of a view, whether written as markup or inside a PHP string. A quoted
     * attribute, a PHP `->`, and a PHP block's closing `?>` hold a `>` that does not end the tag.
     *
     * @return list<string>
     */
    private function inputTags(string $source): array
    {
        preg_match_all('/<input\b(?:->|\?>|"[^"]*"|[^>"])*>/s', $source, $matches);

        return $matches[0];
    }
}
