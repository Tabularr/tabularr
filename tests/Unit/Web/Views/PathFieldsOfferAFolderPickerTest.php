<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * Every text field whose name or id looks like a folder carries a Browse button, or is listed
 * here with the reason it is typed.
 *
 * A Browse button is `data-directory-picker`, the shared directory picker, or
 * `data-ctx-browse-trigger`, the file dialogs' destination browser. A view field passes when
 * one follows it before the next input. A field a module builds passes when that module
 * renders the picker.
 *
 * Mirrors: src/Web/Views/**\/*.php, web/assets/js/app/*.js.
 */
final class PathFieldsOfferAFolderPickerTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** A name or id that reads as a folder, a path or a path prefix. */
    private const string PATH_SHAPED = '/path|dir\b|_dir|folder|location|prefix|root|dest/i';

    /** The markers a Browse button carries. */
    private const array PICKER_MARKERS = ['data-directory-picker', 'data-ctx-browse-trigger'];

    /**
     * The path-shaped fields with no Browse button, by id, or by name when the field has no
     * id, each with the reason.
     */
    private const array TYPED_ON_PURPOSE = [
        'br-prefix' => 'Bulk Rename prefixes a file name, which is no folder.',
        'version-tag-prefix' => 'The version tag prefix is file name text, which is no folder.',
        'tasks.file_use.encoder_sibling_prefix' => 'The encoder sibling prefix is one file name character.',
        'ctx-path-rename-input' => 'Rename takes a new name for one folder or file, not a path.',
        'wizard-path-variable' => 'The field holds the name of the environment variable a path arrives in, not a path.',
        'path-nav-input' => 'The path bar navigates by its own crumbs, recent paths and favorites.',
        'media-location-old' => 'Current Location opens holding the folder every library path shares.',
        'move-path-path' => 'Move to Library shows the path it moves, which is read only, because a move keeps the path.',
        'media-location-new' => 'The whole-disk picker serves Add Library Path alone, and a new media location is typed.',
        'client_prefix[]' => 'A client root is a path on the viewing machine, which the server cannot list.',
        'server_path[]' => 'A path translation row pairs a server prefix with a client root it cannot browse.',
        'path_map_remote[]' => 'A path rule\'s remote half is a path on the calling app\'s machine.',
        'path_map_local[]' => 'A path rule\'s local half is a prefix typed beside the remote path it rewrites.',
        'naming-format-seriesfolder' => 'The Series Folder Format is a naming template of tokens, which is no folder.',
        'naming-format-seasonfolder' => 'The Season Folder Format is a naming template of tokens, which is no folder.',
        'naming-format-moviefolder' => 'The Movie Folder Format is a naming template of tokens, which is no folder.',
    ];

    public function testEveryPathFieldInAViewHasABrowseButtonOrAReason(): void
    {
        $inspected = 0;
        $missing = [];

        foreach ($this->files('src/Web/Views', 'php') as $file) {
            $source = $this->read($file);
            /* An attribute can hold a whole PHP tag, closing marker and all, so an input tag
               runs to the first `>` outside one. */
            preg_match_all('/<input\b(?:<\?.*?\?>|[^>])*>/s', $source, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$tag, $offset]) {
                $field = $this->pathField($tag);
                if ($field === null) {
                    continue;
                }
                $inspected++;

                $next = strpos($source, '<input', $offset + strlen($tag));
                $following = substr($source, $offset, ($next === false ? strlen($source) : $next) - $offset);
                if (!$this->hasPicker($following) && !array_key_exists($field, self::TYPED_ON_PURPOSE)) {
                    $missing[] = $this->relative($file) . ': ' . $field;
                }
            }
        }

        self::assertGreaterThanOrEqual(15, $inspected, 'The scan found too few path fields to have read the views.');
        self::assertSame([], $missing, $this->failureMessage());
    }

    public function testEveryPathFieldAModuleBuildsHasABrowseButtonOrAReason(): void
    {
        $inspected = 0;
        $missing = [];

        foreach ($this->files('web/assets/js/app', 'js') as $file) {
            $source = $this->read($file);
            preg_match_all('/<input\b[^>]*>/', $source, $tags);
            // A built input sets its type a line or two before its name.
            preg_match_all('/(?:\.type = "([^"]+)";\s*\n\s*)?\w+\.name = "([^"]+)"/', $source, $assigned, PREG_SET_ORDER);

            $fields = array_map(fn(string $tag): ?string => $this->pathField($tag), $tags[0]);
            foreach ($assigned as $assignment) {
                $typed = in_array($assignment[1], ['', 'text', 'search'], true);
                $fields[] = $typed && preg_match(self::PATH_SHAPED, $assignment[2]) === 1 ? $assignment[2] : null;
            }

            foreach (array_filter($fields) as $field) {
                $inspected++;
                if (!$this->hasPicker($source) && !array_key_exists($field, self::TYPED_ON_PURPOSE)) {
                    $missing[] = $this->relative($file) . ': ' . $field;
                }
            }
        }

        self::assertGreaterThanOrEqual(4, $inspected, 'The scan found too few path fields to have read the modules.');
        self::assertSame([], $missing, $this->failureMessage());
    }

    /** Every reason still names a field, so the list cannot outlive what it excuses. */
    public function testEveryReasonNamesAFieldThatStillExists(): void
    {
        $sources = '';
        foreach ([...$this->files('src/Web/Views', 'php'), ...$this->files('web/assets/js/app', 'js')] as $file) {
            $sources .= $this->read($file);
        }

        foreach (array_keys(self::TYPED_ON_PURPOSE) as $field) {
            self::assertMatchesRegularExpression(
                '/(?:id|name)="' . preg_quote($field, '/') . '"|\.name = "' . preg_quote($field, '/') . '"/',
                $sources,
                $field . ' is excused from a Browse button but no view or module renders it.',
            );
        }
    }

    /** The field's id, else its name, when either reads as a path and it takes typed text. */
    private function pathField(string $tag): ?string
    {
        if (preg_match('/\btype="(?!text"|search")[^"]*"/', $tag) === 1) {
            return null;
        }

        // An id or name built from a template or a PHP tag is read as absent.
        $id = preg_match('/\sid="([^"<$]+)"/', $tag, $idMatch) === 1 ? $idMatch[1] : '';
        $name = preg_match('/\sname="([^"<$]+)"/', $tag, $nameMatch) === 1 ? $nameMatch[1] : '';
        if (preg_match(self::PATH_SHAPED, $id . ' ' . $name) !== 1) {
            return null;
        }

        return $id !== '' ? $id : $name;
    }

    private function hasPicker(string $source): bool
    {
        foreach (self::PICKER_MARKERS as $marker) {
            if (str_contains($source, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function failureMessage(): string
    {
        return 'A field that takes a folder has no Browse button. Join the shared directory picker to it, '
            . 'see partials/settings/libraries/path-modal.php, or add it to TYPED_ON_PURPOSE with the reason.';
    }

    /** @return list<string> */
    private function files(string $directory, string $extension): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::ROOT . '/' . $directory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private function read(string $file): string
    {
        $source = file_get_contents($file);
        self::assertIsString($source);

        return $source;
    }

    private function relative(string $file): string
    {
        return str_replace('\\', '/', substr($file, strlen(self::ROOT) + 1));
    }
}
