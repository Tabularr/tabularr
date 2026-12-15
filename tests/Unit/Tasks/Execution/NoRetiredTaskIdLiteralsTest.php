<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Database\Migration\Steps\V133TaskKeys;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fails when a retired task id appears as a quoted literal in `src/` or `web/assets/js/`.
 *
 * A comparison with an old id fails without a sound, because it simply stops matching, so
 * this test is what finds a missed one. The ids are every id the frozen map of
 * {@see V133TaskKeys} knows. The migration steps describe stored ids and are not read.
 * Comments are not read either. {@see ALLOWED} names each literal that is another word
 * spelled the same, by file.
 */
final class NoRetiredTaskIdLiteralsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../../..';

    /** The folders of PHP and JavaScript that may not spell a retired id. */
    private const array FOLDERS = ['src', 'web/assets/js'];

    /** The folder whose files describe stored ids, which the test does not read. */
    private const string MIGRATION_STEPS = 'src/Core/Database/Migration/Steps/';

    /**
     * Literals that spell a retired id and mean something else, by file, with the reason.
     *
     * A path ending in `/` covers every file below it. The test fails on an entry that no
     * longer matches a literal.
     *
     * @var array<string, array{ids: list<string>, reason: string}>
     */
    public const array ALLOWED = [
        'src/Core/Database/Migration/RuntimeSteps/R56ScanActionHandles.php' => ['ids' => ['rescan-in-media-manager', 'rescan-in-media-servers'], 'reason' => 'The stored event sources the step renames.'],
        'src/Core/Database/Migration/RuntimeSteps/R59TaskHandles.php' => ['ids' => ['system-mediainfo-sync', 'system-library-stats', 'system-database-optimize', 'system-database-backup', 'system-support-export', 'system-support-logs-export'], 'reason' => 'The stored event sources the step renames.'],
        'src/Core/Database/Migration/RuntimeSteps/R64SevenTaskHandles.php' => ['ids' => ['system-maintenance'], 'reason' => 'The stored event sources the step renames.'],
        'src/Core/Database/Migration/RuntimeSteps/R65TaskCatalogHandles.php' => ['ids' => ['add-locking-tags', 'clean-track-titles', 'convert-ass-to-srt', 'convert-subtitles', 'convert-vtt-to-srt', 'fix-incompatible-aac', 'remove-non-english-audio', 'remove-non-english-subtitles', 'rename-subtitles', 'repair-unreadable-containers', 'split-multi-episode-file', 'strip-special-characters', 'sync-title-folder-name', 'trim-subtitles-to-video-duration', 'shorten-filenames', 'update-media-manager-file-languages'], 'reason' => 'The stored event sources the step renames.'],
        'src/Core/Database/Migration/RuntimeSteps/R110TemporaryEpisodeTitlesHandle.php' => ['ids' => ['rename-temporary-episode-names'], 'reason' => 'The stored event source the step renames.'],
        'src/Tasks/Execution/TaskRegistry.php' => ['ids' => ['rescan-in-media-servers'], 'reason' => 'The name a retired key was issued for.'],
        'src/Tasks/User/Report/ListLibraryFiles.php' => ['ids' => ['find'], 'reason' => 'The Find category the task declares.'],
        'src/Tasks/User/Rename/TitleFolderReport.php' => ['ids' => ['find'], 'reason' => 'The Find category the task declares.'],
        'src/Connections/Servarr/Models/ServarrQualityChoice.php' => ['ids' => ['remux'], 'reason' => 'A Servarr quality source.'],
        'src/Library/Release/' => ['ids' => ['remux'], 'reason' => 'A release source a filename names.'],
        'src/Library/Scanner/TitleMetadataParser.php' => ['ids' => ['remux'], 'reason' => 'A release tag stripped from a title.'],
        'src/Tasks/TrackEdit/TrackEditApplier.php' => ['ids' => ['remux'], 'reason' => 'A track edit mode.'],
        'src/Web/Services/RetiredStarterRuleForms.php' => ['ids' => ['remux'], 'reason' => 'The word an earlier form of the Remux by File Name starter looks for in a file name.'],
        'src/Library/Libraries/FolderGroupCountCacheRepository.php' => ['ids' => ['find'], 'reason' => 'The statement label of the repository method find().'],
        'src/Tasks/Staging/StagedOutputRepository.php' => ['ids' => ['find'], 'reason' => 'The statement label of the repository method find().'],
        'src/Tasks/Scripts/ScriptTaskRepository.php' => ['ids' => ['find'], 'reason' => 'The statement label of the repository method find().'],
        'src/Tasks/Scripts/ScriptTaskInspector.php' => ['ids' => ['find'], 'reason' => 'The Find category.'],
        'src/Tasks/Execution/TaskCategories.php' => ['ids' => ['find'], 'reason' => 'The Find category.'],
        'src/Library/Rename/RenameRules.php' => ['ids' => ['find'], 'reason' => 'The find field of a rename rule.'],
        'src/MediaTable/Presets/UiPresetDefaults.php' => ['ids' => ['find'], 'reason' => 'The find field of a rename rule.'],
        'src/MediaTable/Presets/UiPresetRepository.php' => ['ids' => ['find'], 'reason' => 'The find field of a rename rule.'],
        'src/Web/Controllers/FileDialogController.php' => ['ids' => ['find'], 'reason' => 'The find field of a rename rule.'],
        'src/Web/Views/partials/ctx-dialog-bulk-rename.php' => ['ids' => ['find'], 'reason' => 'The find field of a rename rule.'],
        'src/Library/Watch/ChildProcessWatchScopeCounter.php' => ['ids' => ['find'], 'reason' => 'The find program.'],
        'src/Tasks/Execution/Support/BatchRunStages.php' => ['ids' => ['find'], 'reason' => 'The find stage of a batch run.'],
        'src/Tasks/User/Find/' => ['ids' => ['find'], 'reason' => 'The Find category.'],
        'src/Web/Presenters/TaskChoiceOptions.php' => ['ids' => ['find'], 'reason' => 'The Find category.'],
        'src/Web/Config/Icon.php' => ['ids' => ['edit-tracks'], 'reason' => 'An Icon value.'],
        'web/assets/js/app/icons.js' => ['ids' => ['edit-tracks'], 'reason' => 'An icon name.'],
        'web/assets/js/app/font-awesome-solid-catalog.js' => ['ids' => ['find'], 'reason' => 'A search term Font Awesome publishes for an icon.'],
        'src/Web/Views/layout.php' => ['ids' => ['edit-tracks', 'convert-to-mkv'], 'reason' => 'A stylesheet name and a script module name.'],
        'src/Web/Controllers/TrackEditorController.php' => ['ids' => ['edit-tracks'], 'reason' => 'The Ask Connections to Rescan context of the track editor.'],
        'src/Web/Views/partials/ctx-dialog-edit-tracks.php' => ['ids' => ['edit-tracks'], 'reason' => 'The Ask Connections to Rescan context of the track editor.'],
        'web/assets/js/app/context-menus.js' => ['ids' => ['edit-tracks'], 'reason' => 'A context menu action and an icon name.'],
        'web/assets/js/app/title-tag-panel.js' => ['ids' => ['delete-title'], 'reason' => 'A title menu action.'],
        'web/assets/js/app/title-edit-modal.js' => ['ids' => ['delete-title'], 'reason' => 'The title menu action the Delete title button hands off to.'],
    ];

    public function testNoSourceSpellsARetiredTaskId(): void
    {
        $ids = array_fill_keys(self::retiredIds(), true);
        $found = [];
        $used = [];
        foreach (self::sourceFiles() as $path) {
            foreach (self::literals($path) as [$line, $value]) {
                if (!isset($ids[$value])) {
                    continue;
                }
                $entry = self::allowance($path, $value);
                if ($entry !== null) {
                    $used[$entry . ' ' . $value] = true;
                    continue;
                }
                $found[] = $path . ':' . $line . ' spells "' . $value . '"';
            }
        }

        self::assertSame([], $found, 'Name the task by its class or its key role, not its retired id. See CODING_STANDARDS.md "Task identity".');

        $stale = [];
        foreach (self::ALLOWED as $entry => $allowed) {
            foreach ($allowed['ids'] as $id) {
                if (!isset($used[$entry . ' ' . $id])) {
                    $stale[] = $entry . ' no longer spells "' . $id . '"';
                }
            }
        }
        self::assertSame([], $stale, 'Remove the allowlist entry that matches nothing.');
    }

    public function testTheIdsComeFromTheFrozenMap(): void
    {
        $ids = self::retiredIds();

        self::assertContains('edit-tracks', $ids);
        self::assertContains('system-library-scan', $ids);
        self::assertContains('fix-subtitles', $ids, 'the renamed ids count');
        self::assertContains('check-video-truncation', $ids, 'the Check plan ids count');
    }

    public function testCommentsAndTemplatePlaceholdersAreNotLiterals(): void
    {
        $file = $this->createTemporaryDirectory('retired-ids') . '/sample';
        file_put_contents($file . '.js', <<<'JS'
            // 'edit-tracks'
            /* "edit-tracks" */
            const a = "move-files";
            const b = `copy-files`;
            const url = "https://example.com";
            const c = `x ${"y"}`;
            JS);
        file_put_contents($file . '.php', <<<'PHP'
            <?php
            // 'edit-tracks'
            $a = "move-files";
            ?>
            <div data-task="copy-files"></div>
            PHP);

        self::assertSame([[3, 'move-files'], [4, 'copy-files'], [5, 'https://example.com']], self::literals($file . '.js'));
        self::assertSame([[3, 'move-files'], [5, 'copy-files']], self::literals($file . '.php'));
    }

    /** @return list<string> */
    private static function retiredIds(): array
    {
        $ids = array_keys(V133TaskKeys::TASK_KEYS);
        foreach (['RENAMED_IDS', 'CHECK_PLAN_IDS'] as $constant) {
            $map = (new \ReflectionClassConstant(V133TaskKeys::class, $constant))->getValue();
            self::assertIsArray($map);
            $ids = [...$ids, ...array_keys($map)];
        }

        return array_values(array_unique(array_map(strval(...), $ids)));
    }

    /** @return list<string> repository-relative paths */
    private static function sourceFiles(): array
    {
        $files = [];
        foreach (self::FOLDERS as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                \assert($file instanceof \SplFileInfo);
                if (!\in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), \strlen(self::ROOT . '/' . $folder) + 1));
                if (!str_starts_with($relative, self::MIGRATION_STEPS)) {
                    $files[] = $relative;
                }
            }
        }
        sort($files);

        return $files;
    }

    /** The allowlist entry that covers this literal in this file, or null. */
    private static function allowance(string $path, string $id): ?string
    {
        foreach (self::ALLOWED as $entry => $allowed) {
            $covers = str_ends_with($entry, '/') ? str_starts_with($path, $entry) : $path === $entry;
            if ($covers && \in_array($id, $allowed['ids'], true)) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Every quoted literal in a file, with its line.
     *
     * @return list<array{int, string}>
     */
    private static function literals(string $path): array
    {
        $file = is_file($path) ? $path : self::ROOT . '/' . $path;
        $source = (string) file_get_contents($file);

        return str_ends_with($file, '.js') ? self::jsLiterals($source) : self::phpLiterals($source);
    }

    /**
     * The string literals of PHP source, and the quoted attribute values of its inline HTML.
     *
     * @return list<array{int, string}>
     */
    private static function phpLiterals(string $source): array
    {
        $literals = [];
        foreach (token_get_all($source) as $token) {
            if (!\is_array($token)) {
                continue;
            }
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literals[] = [$token[2], substr($token[1], 1, -1)];
            } elseif ($token[0] === T_INLINE_HTML) {
                foreach (self::quotedIn($token[1]) as [$offset, $value]) {
                    $literals[] = [$token[2] + $offset, $value];
                }
            }
        }

        return $literals;
    }

    /**
     * The quoted values in a run of HTML, with the line offset of each.
     *
     * @return list<array{int, string}>
     */
    private static function quotedIn(string $html): array
    {
        preg_match_all('/(["\'])([^"\'<>\n]*)\1/', $html, $matches, PREG_OFFSET_CAPTURE);
        $values = [];
        foreach ($matches[2] as [$value, $offset]) {
            $values[] = [substr_count($html, "\n", 0, $offset), $value];
        }

        return $values;
    }

    /**
     * The string literals of JavaScript source, skipping comments and template placeholders.
     *
     * A template literal counts only when it holds no placeholder. A regular expression
     * literal is read as code, which is safe while none contains a quote that opens a string.
     *
     * @return list<array{int, string}>
     */
    private static function jsLiterals(string $source): array
    {
        $literals = [];
        $line = 1;
        $length = \strlen($source);
        for ($i = 0; $i < $length; $i++) {
            $char = $source[$i];
            $next = $source[$i + 1] ?? '';
            if ($char === "\n") {
                $line++;
            } elseif ($char === '/' && $next === '/') {
                $end = strpos($source, "\n", $i);
                $i = ($end === false ? $length : $end) - 1;
            } elseif ($char === '/' && $next === '*') {
                $end = strpos($source, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $line += substr_count($source, "\n", $i, $end - $i);
                $i = $end - 1;
            } elseif ($char === '"' || $char === "'" || $char === '`') {
                $start = $line;
                $value = '';
                $placeholder = false;
                for ($i++; $i < $length && $source[$i] !== $char; $i++) {
                    if ($source[$i] === '\\') {
                        $value .= $source[$i] . ($source[$i + 1] ?? '');
                        $i++;
                        continue;
                    }
                    if ($char === '`' && $source[$i] === '$' && ($source[$i + 1] ?? '') === '{') {
                        $placeholder = true;
                    }
                    if ($source[$i] === "\n") {
                        $line++;
                    }
                    $value .= $source[$i];
                }
                if (!$placeholder) {
                    $literals[] = [$start, $value];
                }
            }
        }

        return $literals;
    }
}
