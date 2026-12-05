<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Web\Config\SettingsDestination;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Fails on a settings path a person reads that joins its steps with anything but an arrow.
 *
 * PHP goes through the tokenizer, so a comment or a docblock keeps its comma as the prose
 * rules ask. Other languages have no tokenizer here, so a line that opens with a comment is
 * skipped and a comment trailing code counts as text. SiteNavigationPathsTest reads the site.
 */
#[ReadsFolders(
    'site/src',
    'site/templates',
    'bin/windows',
    'deploy/windows/installer',
    'desktop/src',
    'web/assets/js/app',
)]
final class SettingsPathArrowsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** `Settings, Tasks`, `Settings > Tasks`, `Settings -> Tasks` and their HTML spellings. */
    private const string WRONG_JOIN = '/\bSettings\s*(?:,|>|->|&gt;|-&gt;)\s*[A-Z][A-Za-z]*/';

    /** A settings page, a comma, and a name of two or more capitalized words, as in `Settings → Security, Allowed Host Names`. */
    private const string SETTING_AFTER_PAGE = '/Settings → [A-Z][A-Za-z]*(?: [A-Z][A-Za-z]*)*, (?!Settings)[A-Z][A-Za-z]*(?: [A-Z][A-Za-z]*)+/u';

    /** Folders whose PHP files are read, with the floor of files each must yield. */
    private const array PHP_FOLDERS = [
        'bin' => 5,
        'deploy' => 1,
        'examples' => 1,
        'site/src' => 3,
        'site/templates' => 3,
        'src' => 500,
        'tools' => 3,
        'web' => 2,
    ];

    /** Folders read line by line: the extensions, the floor, and what opens a comment line. */
    private const array TEXT_FOLDERS = [
        '.github/ISSUE_TEMPLATE' => ['extensions' => ['yml'], 'floor' => 1, 'comments' => ['#']],
        'bin/windows' => ['extensions' => ['ps1'], 'floor' => 1, 'comments' => ['#']],
        'deploy' => ['extensions' => ['ps1', 'py', 'sh'], 'floor' => 10, 'comments' => ['#']],
        'deploy/windows/installer' => ['extensions' => ['iss'], 'floor' => 1, 'comments' => [';', '//']],
        'desktop/src' => ['extensions' => ['rs'], 'floor' => 1, 'comments' => ['//', '/*', '*']],
        'web/assets/js/app' => ['extensions' => ['js'], 'floor' => 50, 'comments' => ['//', '/*', '*']],
    ];

    /**
     * Settings paths of other apps, which this app's pages do not name. `SettingsPath::of()` and
     * `navigationPath()` write them, and a name that is also one of Tabularr's pages, such as
     * Sonarr's General, is listed here so a path to Tabularr's own page goes through its case.
     */
    private const array OTHER_APPS_MENUS = [
        'src/Connections/Bazarr/BazarrModule.php: Application',
        'src/Connections/Bazarr/BazarrModule.php: General',
        'src/Connections/Jellyfin/JellyfinModule.php: API Keys',
        'src/Connections/Plex/ProviderSetup/PlexProviderSetup.php: Metadata Agents',
        'src/Connections/Servarr/ServarrModule.php: General',
        'src/Connections/Tmdb/TmdbModule.php: API',
        'src/Core/Utils/SettingsPath.php: UI',
        'src/MediaManager/PlexmatchWarnings.php: Metadata',
        'src/Nfo/OtherWriters/NfoOtherWriterText.php: Metadata',
        'src/Web/Services/MediaManagerTriggerWebhook.php: Connect',
        'src/Web/Services/SubtitleManagerTriggerWebhook.php: Application',
        'src/Web/Services/SubtitleManagerTriggerWebhook.php: General',
        'src/Web/Views/partials/settings/metadata/plex-provider-dialog.php: Metadata Agents',
        'src/Web/Views/partials/settings/triggers/wizard-modal.php: Application',
        'src/Web/Views/partials/settings/triggers/wizard-modal.php: Connect',
        'src/Web/Views/partials/settings/triggers/wizard-modal.php: General',
        'web/assets/js/app/core.js: UI',
    ];

    /** A Settings page a file names: as written, through `SettingsPath::of()`, or through the page's helpers. */
    private const string NAMED_PAGE = '/(?<!System )Settings → ([A-Z][A-Za-z]*(?: [A-Z][A-Za-z]*)*)'
        . "|SettingsPath::of\\('Settings', '([^']+)'"
        . '|(?:settingsPath|settingsLinkHtml)\\("([^"]+)"'
        . '|navigationPath\\("Settings", "([^"]+)"/u';

    /** A call that writes another app's path, with the page it names. */
    private const string OTHER_APP_PAGE = "/SettingsPath::of\\('Settings', '([^']+)'|navigationPath\\(\"Settings\", \"([^\"]+)\"/u";

    public function testNoStringJoinsTheStepsOfASettingsPathWithAnythingButAnArrow(): void
    {
        $offenders = [];
        foreach (self::PHP_FOLDERS as $folder => $floor) {
            $files = $this->filesIn($folder, ['php']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->pathsInPhp($this->read($file)) as $problem) {
                    $offenders[] = $file . ': ' . $problem;
                }
            }
        }
        foreach (self::TEXT_FOLDERS as $folder => $rule) {
            $files = $this->filesIn($folder, $rule['extensions']);
            self::assertGreaterThanOrEqual($rule['floor'], count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->pathsInText($this->read($file), $rule['comments']) as $problem) {
                    $offenders[] = $file . ': ' . $problem;
                }
            }
        }

        self::assertSame([], $offenders, "Write a settings path as Settings → Libraries:\n" . implode("\n", $offenders));
    }

    /** A message that sends a reader to a page that does not exist leaves them looking for it. */
    public function testEverySettingsPathNamesAPageOfThisAppOrAnotherAppsMenu(): void
    {
        $pages = array_map(static fn(SettingsDestination $page): string => $page->label(), SettingsDestination::pages());
        $offenders = [];
        $checked = 0;
        foreach (['src' => 'php', 'web/assets/js/app' => 'js'] as $folder => $extension) {
            foreach ($this->filesIn($folder, [$extension]) as $file) {
                preg_match_all(self::NAMED_PAGE, $this->read($file), $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $name = implode('', array_slice($match, 1));
                    $checked++;
                    $known = array_filter($pages, static fn(string $page): bool => $name === $page || str_starts_with($name, $page . ' '));
                    if ($known === [] && !in_array($file . ': ' . $name, self::OTHER_APPS_MENUS, true)) {
                        $offenders[] = $file . ': Settings → ' . $name;
                    }
                }
            }
        }

        self::assertGreaterThan(150, $checked);
        self::assertSame([], $offenders, "No settings page has these names:\n" . implode("\n", $offenders));
    }

    /**
     * `SettingsPath::of()` and `navigationPath()` write another app's path, so a path to one of
     * Tabularr's own pages that goes through them instead of the page's case is refused, unless
     * the other app's page has the same name and is listed.
     */
    public function testAnotherAppsPathNamesOnlyAPageOfThatApp(): void
    {
        $pages = array_map(static fn(SettingsDestination $page): string => $page->label(), SettingsDestination::pages());
        $offenders = [];
        foreach (['src' => 'php', 'web/assets/js/app' => 'js'] as $folder => $extension) {
            foreach ($this->filesIn($folder, [$extension]) as $file) {
                preg_match_all(self::OTHER_APP_PAGE, $this->read($file), $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $name = implode('', array_slice($match, 1));
                    if (in_array($name, $pages, true) && !in_array($file . ': ' . $name, self::OTHER_APPS_MENUS, true)) {
                        $offenders[] = $file . ': ' . $name;
                    }
                }
            }
        }

        self::assertSame([], $offenders, "Name Tabularr's own page through its SettingsPath case or settingsPath():\n" . implode("\n", $offenders));
    }

    /**
     * A setting is named as a setting on its page, never set after the page with a comma.
     *
     * "Settings → Security, Allowed Host Names" leaves a newcomer to guess what the second name
     * is. "the Allowed Host Names setting on the Settings → Security page" says it.
     */
    public function testNoTextNamesASettingAfterItsPageWithAComma(): void
    {
        $offenders = [];
        foreach (['src' => 'php', 'web/assets/js/app' => 'js', 'desktop/src' => 'rs'] as $folder => $extension) {
            foreach ($this->filesIn($folder, [$extension]) as $file) {
                preg_match_all(self::SETTING_AFTER_PAGE, $this->read($file), $matches);
                foreach ($matches[0] as $text) {
                    $offenders[] = $file . ': ' . $text;
                }
            }
        }

        self::assertSame([], $offenders, "Name the setting and then its page, as in \"the Allowed Host Names setting on the Settings → Security page\":\n" . implode("\n", $offenders));
    }

    public function testTheSettingAfterPagePatternFindsTheCommaAndSparesASentence(): void
    {
        self::assertSame(1, preg_match(self::SETTING_AFTER_PAGE, 'add the name under Settings → Security, Allowed Host Names.'));
        self::assertSame(0, preg_match(self::SETTING_AFTER_PAGE, 'On Settings → Status, remove the libraries on hold.'));
        self::assertSame(0, preg_match(self::SETTING_AFTER_PAGE, 'add it to the Allowed Host Names setting on the Settings → Security page.'));
        self::assertSame(0, preg_match(self::SETTING_AFTER_PAGE, 'Settings → Libraries, Settings → Connections'));
    }

    public function testThePhpScanReadsEveryStringFormAndNoComment(): void
    {
        $source = <<<'PHP'
            <?php
            // Settings, Comment
            /** Settings, Docblock */
            $a = 'Open Settings, Single.';
            $b = "Open Settings > Double.";
            $c = 'Open Settings,'
                . ' Joined.';
            $d = <<<TEXT
            Open Settings -> Heredoc.
            TEXT;
            $e = 'Open Settings → Arrow.';
            $f = ['Settings', 'Tasks'];
            ?>
            <span>Open Settings, Markup.</span>
            <span>Open Settings &gt; Entity.</span>
            PHP;

        self::assertSame([
            'line 4 writes Settings, Single',
            'line 5 writes Settings > Double',
            'line 6 writes Settings, Joined',
            'line 9 writes Settings -> Heredoc',
            'line 14 writes Settings, Markup',
            'line 14 writes Settings &gt; Entity',
        ], $this->pathsInPhp($source));
    }

    public function testTheTextScanSkipsACommentLineAndABlockComment(): void
    {
        $text = "# Settings, Comment\n"
            . "<#\n"
            . "Settings > Block\n"
            . "#>\n"
            . "Write-Host \"Settings > Desktop\"\n"
            . "Write-Host \"Settings \$settingsArrow Desktop\"\n"
            . "Its settings, such as the port\n";

        self::assertSame(['line 5 writes Settings > Desktop'], $this->pathsInText($text, ['#']));
    }

    /**
     * Each string in PHP source that holds a wrong join. Pieces joined with a dot read as one.
     *
     * @return list<string>
     */
    private function pathsInPhp(string $source): array
    {
        $problems = [];
        $run = '';
        $runLine = 0;
        foreach (token_get_all($source) as $token) {
            [$id, $text, $line] = is_array($token) ? $token : [0, $token, 0];
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $text = substr($text, 1, -1);
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML) {
                $runLine = $run === '' ? $line : $runLine;
                $run .= $text;
                continue;
            }
            if ($id === T_WHITESPACE || $id === T_COMMENT || $text === '.' || $text === '"') {
                continue;
            }
            array_push($problems, ...$this->wrongJoins($run, $runLine));
            $run = '';
        }
        array_push($problems, ...$this->wrongJoins($run, $runLine));

        return $problems;
    }

    /**
     * Each line outside a comment that holds a wrong join.
     *
     * @param list<string> $comments What opens a comment line.
     * @return list<string>
     */
    private function pathsInText(string $text, array $comments): array
    {
        $problems = [];
        $inBlock = false;
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $trimmed = ltrim($line);
            if ($inBlock) {
                $inBlock = !str_contains($line, '#>');
                continue;
            }
            if (str_starts_with($trimmed, '<#')) {
                $inBlock = !str_contains($line, '#>');
                continue;
            }
            foreach ($comments as $comment) {
                if (str_starts_with($trimmed, $comment)) {
                    continue 2;
                }
            }
            array_push($problems, ...$this->wrongJoins($line, $index + 1));
        }

        return $problems;
    }

    /**
     * What each wrong join in the text wrote, with white space folded.
     *
     * @return list<string>
     */
    private function wrongJoins(string $text, int $line): array
    {
        if (preg_match_all(self::WRONG_JOIN, $text, $matches) === 0) {
            return [];
        }

        return array_map(
            static fn(string $match): string => 'line ' . $line . ' writes ' . preg_replace('/\s+/', ' ', $match),
            $matches[0],
        );
    }

    /**
     * Every file under the folder with one of the extensions, relative to the repository.
     *
     * @param list<string> $extensions
     * @return list<string>
     */
    private function filesIn(string $folder, array $extensions): array
    {
        $root = self::ROOT . '/' . $folder;
        if (!is_dir($root)) {
            return [];
        }

        $directories = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['node_modules', 'target', 'vendor'], true),
        );

        $files = [];
        foreach (new RecursiveIteratorIterator($directories) as $file) {
            if ($file instanceof SplFileInfo && in_array($file->getExtension(), $extensions, true)) {
                $files[] = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $file);
    }
}
