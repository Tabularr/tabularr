<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/**
 * Fails on text a person reads that calls Tabularr "the app", "this app", or "the application".
 *
 * PHP goes through the tokenizer, so comments and docblocks stay out, and pieces joined with a
 * dot read as one string. Other files are read line by line, and a line that opens with a
 * comment is skipped. A phrase that starts on one line of prose and ends on the next is read too.
 * In the installers' scripts and the desktop shell only quoted strings count.
 * CODING_STANDARDS "Prose — text the user reads" states the rule.
 */
#[ReadsFolders(
    'deploy/docker',
    'deploy/linux',
    'deploy/windows',
    'desktop/src',
    'feedback/bin',
    'feedback/public',
    'feedback/src',
    'feedback/templates',
    'presets/bin',
    'presets/public',
    'presets/src',
    'presets/templates',
    'site/content',
    'site/public',
    'site/src',
    'site/templates',
    'web/assets/js/app',
    'web/assets/templates',
)]
final class UserTextNamesTabularrTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /**
     * "the app", "this app's", "the installed app", "your application", "App memory", and the
     * like, as a whole phrase across a line break. An app tag is a tag in a connected app, so
     * "this app tag" stays, "the app icon" names the icon a platform shows for a program, so it
     * stays too, and "that app" names the program the sentence just named, such as Sonarr.
     */
    private const string APP_PHRASE = "/\\b(?:(?:(?:the|this|our|your)\\s+(?:(?:web|whole|entire|installed|running)\\s+)?|a\\s+running\\s+)app(?:lication)?(?:'s|’s)?(?![\\w-])(?!\\s+(?:tags?|icons?)\\b)|app\\s+(?:memory|version)\\b)/i";

    /**
     * "app" as an adjective or after another word: "app preferences", "App Setting", "the
     * aggregate app log", "app's data root", "the restarted app", and "Application started". The
     * desktop app and the Mac app are window names, and "each app's", "that app's" and the like
     * name another program.
     */
    private const string APP_WORD = "/(?<!desktop\\s)(?<!mac\\s)\\bapp\\s+(?:preferences?|settings?|logs?|data|folders?|director(?:y|ies)|details|updates?|windows?)\\b"
        . "|(?<!each\\s)(?<!that\\s)(?<!other\\s)(?<!calling\\s)(?<!linked\\s)(?<!its\\s)(?<!one\\s)(?<!any\\s)\\bapp(?:'s|’s)\\s+(?:own\\s+)?(?:data\\s+root|\\w+\\s+director(?:y|ies)|director(?:y|ies)|logs?|settings|preferences)\\b"
        . "|\\b(?:restarted|upgraded|updated|reinstalled)\\s+app\\b(?!\\s+tags?\\b)"
        . "|\\bapplication\\s+(?:started|updated|stopped|restarted|upgraded)\\b"
        . "|(?<![\\w*])\\*Application\\*(?![\\w*])/iu";

    /** A whole string in single or double quotes on one line. */
    private const string QUOTED = '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/';

    /** Folders whose PHP files are read, with the floor of files each must yield. */
    private const array PHP_FOLDERS = [
        'src' => 4000,
        'bin' => 15,
        'web' => 2,
        'deploy/docker' => 1,
        'site/src' => 100,
        'site/templates' => 15,
        'site/public' => 1,
        'presets/src' => 150,
        'presets/templates' => 30,
        'presets/public' => 2,
        'presets/bin' => 8,
        'feedback/src' => 40,
        'feedback/templates' => 6,
        'feedback/public' => 1,
        'feedback/bin' => 4,
    ];

    /**
     * Folders and single files read line by line: the extensions, the floor, what opens a comment
     * line, and whether only quoted strings count. A script's help block is prose for developers,
     * so in a script only the strings it prints or shows count.
     */
    private const array TEXT_FOLDERS = [
        'web/assets/js/app' => ['extensions' => ['js'], 'floor' => 200, 'comments' => ['//', '/*', '*'], 'quoted' => false],
        'web/assets/templates' => ['extensions' => ['json'], 'floor' => 50, 'comments' => [], 'quoted' => false],
        'deploy/windows' => ['extensions' => ['ps1', 'cs'], 'floor' => 35, 'comments' => ['#', '<#', '//', '/*', '*'], 'quoted' => true],
        'deploy/windows/installer' => ['extensions' => ['iss'], 'floor' => 7, 'comments' => [';', '//', '{', '(*'], 'quoted' => false],
        'desktop/src' => ['extensions' => ['rs', 'js'], 'floor' => 25, 'comments' => ['//', '/*', '*'], 'quoted' => true],
        'deploy/linux' => ['extensions' => ['desktop', 'policy'], 'floor' => 3, 'comments' => ['#', '<!--'], 'quoted' => false],
        'deploy/debian/control' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        'deploy/debian/copyright' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        'deploy/debian/postinst' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/debian/prerm' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/debian/postrm' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/arch/tabularr.install' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/rpm/tabularr.spec' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/linux/tabularr-claim.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/delete-data-root.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/linux/tabularr-service.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/linux/tabularr-ui.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/docker/entrypoint.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/macos/tabularr-agent.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/run-app.sh' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/run-app.ps1' => ['extensions' => [], 'floor' => 1, 'comments' => ['#', '<#'], 'quoted' => true],
        'deploy/render-php-ini.ps1' => ['extensions' => [], 'floor' => 1, 'comments' => ['#', '<#'], 'quoted' => true],
        'deploy/notices/components.json' => ['extensions' => [], 'floor' => 1, 'comments' => [], 'quoted' => false],
        'deploy/linux/com.tabularr.tabularr.metainfo.xml' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'deploy/linux/tabularr.service' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        'deploy/docker/tabularr-docker.service' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        'deploy/arch/PKGBUILD' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => true],
        'deploy/macos/launcher.c' => ['extensions' => [], 'floor' => 1, 'comments' => ['//', '/*', '*'], 'quoted' => true],
        'deploy/macos/server-bundle/Info.plist' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'desktop/tauri.conf.json' => ['extensions' => [], 'floor' => 1, 'comments' => [], 'quoted' => false],
        'site/content' => ['extensions' => ['md', 'json'], 'floor' => 250, 'comments' => ['<!--'], 'quoted' => false],
        'site/content/releases.yaml' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        'site/public/assets' => ['extensions' => ['js'], 'floor' => 2, 'comments' => ['//', '/*', '*'], 'quoted' => false],
        'presets/public/assets' => ['extensions' => ['js'], 'floor' => 1, 'comments' => ['//', '/*', '*'], 'quoted' => false],
        'feedback/public/assets' => ['extensions' => ['js'], 'floor' => 1, 'comments' => ['//', '/*', '*'], 'quoted' => false],
        '.github/ISSUE_TEMPLATE' => ['extensions' => ['yml'], 'floor' => 3, 'comments' => ['#'], 'quoted' => false],
        '.github/VULNERABILITY_REPORT.yml' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        '.github/PULL_REQUEST_TEMPLATE.md' => ['extensions' => [], 'floor' => 1, 'comments' => [], 'quoted' => false],
        'SECURITY.md' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'README.md' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'CONTRIBUTING.md' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'docs/API.md' => ['extensions' => [], 'floor' => 1, 'comments' => ['<!--'], 'quoted' => false],
        'api/openapi.yaml' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
        // The brand guide PDF, which the Brand page of tabularr.com offers, is written from this script's text.
        'brand/logo/guide.py' => ['extensions' => [], 'floor' => 1, 'comments' => ['#'], 'quoted' => false],
    ];

    /**
     * JSON documents whose every string value a person reads, as the API reference pages and a
     * script author show them. A value is read whole, so a phrase its line breaks split is found.
     */
    private const array STRING_DOCUMENTS = ['api/openapi.json'];

    /**
     * JSON lists whose entries describe a picture, with the fields a person reads. The rest of an
     * entry is left out with the reason beside it: a shot's `text` is what the capture read off the
     * screen of another program, which is retaken with the shot and not written by hand.
     */
    private const array DESCRIBED_FIELDS = [
        'site/shots/service-shots.json' => ['shows', 'service'],
    ];

    /** Scripts in those folders that build or check a package and never run for a user, with why. */
    private const array DEVELOPER_FILES = [
        'deploy/windows/installer/build-installer.ps1' => 'Builds setup.exe on a maintainer\'s machine.',
        'deploy/windows/installer/verify-install.ps1' => 'The maintainer\'s check of an installed copy on a lab machine.',
        'deploy/windows/shell/build-shell.ps1' => 'Builds the tray program on a maintainer\'s machine.',
    ];

    /** The line that closes each block comment a comment list may open. */
    private const array BLOCK_ENDS = ['/*' => '*/', '<#' => '#>', '<!--' => '-->'];

    /**
     * Phrases that stay, keyed by file and the phrase as written, with the reason each stays.
     */
    private const array ALLOWED = [
        'src/Connections/Bazarr/BazarrModule.php: Application' => 'Bazarr 1.6.1 names its own settings page Application.',
        'src/Web/Views/partials/settings/triggers/wizard-modal.php: Application' => "Bazarr names its own settings page Application.",
        'src/Web/Services/SubtitleManagerTriggerWebhook.php: Application' => 'Bazarr 1.6.1 names its own settings page Application, where its webhook is cleared.',
        'src/Web/Views/pages/settings/about.php: This application' => 'TMDB requires its attribution notice in its own words.',
        'src/Core/Utils/BitrateFormatter.php: the app' => 'A script task API mark, which docs/SCRIPT_TASKS.md lists for developers.',
        'src/Core/Utils/CountFormatter.php: the app' => 'A script task API mark, which docs/SCRIPT_TASKS.md lists for developers.',
        'src/Web/Config/SettingsSearchKeywords.php: app log' => 'A search keyword, so the words Support Logs used before still find it.',
        'src/Tasks/Batch/Results/BlockedReasons.php: The app' => 'The words an earlier release stored in a run, which old runs are still matched by.',
        'site/templates/about.php: This application' => 'TMDB requires its attribution notice in its own words.',
        'deploy/notices/components.json: This application' => 'TMDB requires its attribution notice in its own words.',
        'README.md: This application' => 'TMDB requires its attribution notice in its own words.',
    ];

    public function testNoTextAPersonReadsCallsTabularrTheApp(): void
    {
        $found = [];
        foreach (self::PHP_FOLDERS as $folder => $floor) {
            $files = $this->filesIn($folder, ['php']);
            self::assertGreaterThanOrEqual($floor, count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach ($files as $file) {
                foreach ($this->phrasesInPhp($this->read($file)) as [$line, $phrase]) {
                    $found[] = [$file, $line, $phrase];
                }
            }
        }
        foreach (self::TEXT_FOLDERS as $folder => $rule) {
            $files = $this->filesIn($folder, $rule['extensions']);
            self::assertGreaterThanOrEqual($rule['floor'], count($files), $folder . ' yields too few files, so this gate is checking nothing.');
            foreach (array_diff($files, array_keys(self::DEVELOPER_FILES)) as $file) {
                $backslashEscapes = $rule['quoted'] && (str_ends_with($file, '.rs') || str_ends_with($file, '.js'));
                foreach ($this->phrasesInText($this->read($file), $rule['comments'], $rule['quoted'], str_ends_with($file, '.md'), $backslashEscapes) as [$line, $phrase]) {
                    $found[] = [$file, $line, $phrase];
                }
            }
        }

        foreach (self::DESCRIBED_FIELDS as $file => $fields) {
            $entries = json_decode($this->read($file), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($entries);
            self::assertNotSame([], $entries, $file . ' holds no entries, so this gate is checking nothing.');
            foreach ($entries as $index => $entry) {
                self::assertIsArray($entry);
                foreach ($fields as $field) {
                    $text = $entry[$field] ?? '';
                    self::assertIsString($text, $file . ' entry ' . ($index + 1) . ' holds a ' . $field . ' that is not a text.');
                    foreach ($this->phrasesIn($text, 0) as [, $phrase]) {
                        $found[] = [$file, 'entry ' . ($index + 1) . ' ' . $field, $phrase];
                    }
                }
            }
        }

        foreach (self::STRING_DOCUMENTS as $file) {
            $strings = self::stringsOf(json_decode($this->read($file), true, flags: JSON_THROW_ON_ERROR), '');
            self::assertGreaterThan(100, count($strings), $file . ' holds too few strings, so this gate is checking nothing.');
            foreach ($strings as [$pointer, $text]) {
                foreach ($this->phrasesIn($text, 0) as [, $phrase]) {
                    $found[] = [$file, ' ' . $pointer, $phrase];
                }
            }
        }

        $offenders = [];
        $used = [];
        foreach ($found as [$file, $line, $phrase]) {
            $key = $file . ': ' . $phrase;
            if (array_key_exists($key, self::ALLOWED)) {
                $used[$key] = true;
                continue;
            }
            $offenders[] = $file . ':' . $line . ' writes ' . $phrase;
        }

        self::assertSame([], $offenders, "Name Tabularr, or the other program the text means:\n" . implode("\n", $offenders));
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), array_keys($used))), 'These allowed phrases are gone, so their entries go too.');
        self::assertSame([], array_values(array_filter(array_keys(self::DEVELOPER_FILES), static fn(string $file): bool => !is_file(self::ROOT . '/' . $file))), 'These developer files are gone, so their entries go too.');
    }

    public function testThePhpScanReadsEveryStringFormAndNoComment(): void
    {
        $source = <<<'PHP'
            <?php
            // The app in a comment.
            /** This app in a docblock. */
            $a = 'The app starts.';
            $b = "Restart this app's worker.";
            $c = 'Open the'
                . ' app again.';
            $d = <<<TEXT
            Your application waits.
            TEXT;
            $e = 'The apps you connect, and the app-wide list, and the application.';
            $f = 'Tabularr starts. This app tag is linked. App memory';
            ?>
            <span>The App stops. Start the
                app again.</span>
            <script>
                // The app in an inline script comment.
            </script>
            PHP;

        self::assertSame([
            [4, 'The app'],
            [5, "this app's"],
            [6, 'the app'],
            [9, 'Your application'],
            [11, 'the application'],
            [12, 'App memory'],
            [14, 'The App'],
            [14, 'the app'],
        ], $this->phrasesInPhp($source));
    }

    public function testTheTextScanSkipsACommentLineAndABlockComment(): void
    {
        $text = "// The app in a comment\n"
            . "/*\n"
            . " * this app in a block\n"
            . " */\n"
            . "toast(\"The app restarted.\");\n"
            . "const label = 'Tabularr';\n";

        self::assertSame([[5, 'The app']], $this->phrasesInText($text, ['//', '/*', '*']));
    }

    /**
     * Each phrase in a PHP string or in markup, with the line its string starts on.
     *
     * @return list<array{int, string}>
     */
    private function phrasesInPhp(string $source): array
    {
        $phrases = [];
        $run = '';
        $runLine = 0;
        foreach (token_get_all($source) as $token) {
            [$id, $text, $line] = is_array($token) ? $token : [0, $token, 0];
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $text = substr($text, 1, -1);
            }
            if ($id === T_INLINE_HTML) {
                $text = (string) preg_replace('~^[ \t]*//.*$~m', '', $text);
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE || $id === T_INLINE_HTML) {
                $runLine = $run === '' ? $line : $runLine;
                $run .= $text;
                continue;
            }
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT || $text === '.' || $text === '"') {
                continue;
            }
            array_push($phrases, ...$this->phrasesIn($run, $runLine));
            $run = '';
        }
        array_push($phrases, ...$this->phrasesIn($run, $runLine));

        return $phrases;
    }

    public function testTheQuotedScanReadsOnlyTheStringsOfALine(): void
    {
        $script = "<#\n"
            . "    The app data root, where config.json lives.\n"
            . "#>\n"
            . "# Write-Log 'the app in a comment'\n"
            . "Write-Log \"waiting for the app to answer on port \$Port\"\n"
            . "throw 'Tabularr''s port is held; the app cannot start'\n"
            . "say \"Tabularr's window opens\"\n";

        self::assertSame(
            [[5, 'the app'], [6, 'the app']],
            $this->phrasesInText($script, ['#', '<#'], true),
        );
    }

    /** A word between the article and "app" still names Tabularr, and the same app is another program's kind. */
    public function testAPhraseWithAWordBeforeAppIsRead(): void
    {
        self::assertSame(
            [[1, 'the whole app'], [1, "the installed app's"], [1, 'A running app'], [1, 'the web app']],
            $this->phrasesIn('Applies to the whole app, and the installed app\'s port. A running app reloads, and the web app too.', 1),
        );
        self::assertSame([], $this->phrasesIn('No connection here of the same app, and the linked app, and an app tag.', 1));
    }

    /** A string that runs on past its line, as Rust writes a long one, is read to its closing quote. */
    public function testTheQuotedScanFollowsAStringOntoItsNextLines(): void
    {
        $source = "pub const USAGE: &str = \"Tabularr's window accepts:\\n\\\n"
            . "     \\x20   instead of the installed app's port\\n\\\n"
            . "    Launch it to open the app.\";\n"
            . "// the app in a comment after it\n"
            . "let lifetime: &'static str = \"Tabularr\";\n"
            . "// the app in a comment after a lifetime\n";

        self::assertSame(
            [[2, "the installed app's"], [3, 'the app']],
            $this->phrasesInText($source, ['//', '/*', '*'], true, multiline: true),
        );
    }

    public function testTheMarkdownScanSkipsCodeSpansAndFences(): void
    {
        $page = "The app restarts.\n"
            . "Run `the app` in a span.\n"
            . "```\n"
            . "the app in a fence\n"
            . "```\n"
            . "Then this app answers.\n";

        self::assertSame([[1, 'The app'], [6, 'this app']], $this->phrasesInText($page, ['<!--'], false, true));
    }

    /** docs/API.md is read for every integrator, so a line in it that calls Tabularr "the app" fails. */
    public function testALineOfTheApiDocSayingTheAppFails(): void
    {
        self::assertArrayHasKey('docs/API.md', self::TEXT_FOLDERS, 'docs/API.md is not read, so a line in it saying "the app" passes.');
        $rule = self::TEXT_FOLDERS['docs/API.md'];
        $page = "External callers reach the app over HTTP.
"
            . "<!-- the app in a comment -->
"
            . "External callers reach Tabularr over HTTP, and the calling app retries.
";

        self::assertSame([[1, 'the app']], $this->phrasesInText($page, $rule['comments'], $rule['quoted'], true));
    }

    public function testTheMarkdownScanReadsTheLabelsOfFoldsAndTabs(): void
    {
        $page = "<!-- fold Why does the app check the name? -->\n"
            . "Body.\n"
            . "<!-- /fold -->\n"
            . "<!-- tabs -->\n"
            . "<!-- tab In this app -->\n"
            . "<!-- the app in a plain comment -->\n"
            . "<!-- repository -->\n";

        self::assertSame([[1, 'the app'], [5, 'this app']], $this->phrasesInText($page, ['<!--'], false, true));
    }

    /** "app" before a word that names Tabularr's own things is Tabularr, and a label of "Application" is too. */
    public function testAppAsAnAdjectiveIsRead(): void
    {
        self::assertSame(
            [[1, 'app preferences'], [1, 'App Setting'], [1, 'app log'], [1, "app's data root"], [1, "app's backup directory"], [1, 'restarted app'], [1, 'Application started'], [1, 'App settings'], [1, 'app window'], [1, 'app update']],
            $this->phrasesIn("Keeps app preferences. App Setting follows it. The aggregate app log, app's data root, app's backup directory. Once the restarted app writes. Application started. App settings moved. An open app window. An app update.", 1),
        );
        self::assertSame([[1, 'Application']], $this->phrasesIn("'Application'", 1));
        // The app icon is the icon a platform shows for a program, and the app's own typeface is Tabularr's.
        self::assertSame([[1, "the app's"]], $this->phrasesIn("The app icon and the app icons stay, but the app's own typeface is Tabularr's.", 1));
        self::assertSame([[1, '*Application*']], $this->phrasesIn('The area list: *Tasks*, *Application*, or *Health*.', 1));
        self::assertSame([], $this->phrasesIn(
            "Opens another desktop app window. The Mac app window. Each app's settings, that app's root folders, the calling app's path, the other app's own folders, the linked app's tag, "
            . "one app's side, its app's webhook, the Encoded Application field, Settings → Application → General, Library/Application Support, Type=Application, a new app tag, App Name, js/app/settings.js.",
            1,
        ));
    }

    /** A phrase that starts on one line and ends on the next is read, and a blank line between two lines parts them. */
    public function testAPhraseSplitOverTwoLinesIsRead(): void
    {
        $text = "description: >-
"
            . "  Settings → Status shows it. If the
"
            . "  app does not open, the file name holds it.
"
            . "
"
            . "The file keeps a few app
"
            . "preferences. Each linked
"
            . "app's settings stay. Ask the
"
            . "
"
            . "app again.
"
            . "# Start the
"
            . "app from a comment.
";

        self::assertSame([[2, 'the app'], [5, 'app preferences']], $this->phrasesInText($text, ['#']));
    }

    /** Every string value of a JSON document is read whole, with its JSON pointer, and no key is. */
    public function testTheJsonScanReadsEveryStringValueWhole(): void
    {
        $document = json_decode('{"info": {"description": "Relative to the\napp\'s own address."}, "app": {"name": "Tabularr"}, "tags": [{"description": "Sent when this app starts."}], "count": 3}', true, flags: JSON_THROW_ON_ERROR);
        $found = [];
        foreach (self::stringsOf($document, '') as [$pointer, $text]) {
            foreach ($this->phrasesIn($text, 0) as [, $phrase]) {
                $found[] = [$pointer, $phrase];
            }
        }

        self::assertSame([['/info/description', "the app's"], ['/tags/0/description', 'this app']], $found);
    }

    public function testTheRunningAppAndTheWholeAppAreTabularrToo(): void
    {
        $page = "The running app moves onto the new version.\n"
            . "Make it once and the whole app uses it.\n";

        self::assertSame([[1, 'The running app'], [2, 'the whole app']], $this->phrasesInText($page, ['<!--'], false, true));
    }

    /**
     * Each phrase on a line outside a comment, or only in its quoted strings. In Markdown a fenced
     * block and a code span are code, not prose, and the label of a fold or a tab is shown text.
     *
     * @param list<string> $comments What opens a comment line.
     * @param bool $multiline Whether a double-quoted string left open at the end of a line runs on
     *     to its closing quote, which holds where a backslash escapes a quote, as in Rust and JS.
     * @return list<array{int, string}>
     */
    private function phrasesInText(string $text, array $comments, bool $quoted = false, bool $markdown = false, bool $multiline = false): array
    {
        $phrases = [];
        $blockEnd = null;
        $fence = null;
        $open = false;
        $previous = '';
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            $before = $previous;
            $previous = '';
            if ($open) {
                $close = self::closingQuote($line);
                array_push($phrases, ...$this->phrasesIn($close === null ? $line : substr($line, 0, $close), $index + 1));
                if ($close === null) {
                    continue;
                }
                $open = false;
                $line = substr($line, $close + 1);
            }
            $trimmed = ltrim($line);
            if ($markdown && preg_match('/^(`{3,}|~{3,})/', $trimmed, $opens) === 1) {
                $fence = $fence === null ? substr($opens[1], 0, 3) : (str_starts_with($trimmed, $fence) ? null : $fence);
                continue;
            }
            if ($fence !== null) {
                continue;
            }
            if ($markdown) {
                $line = (string) preg_replace('/(`+).+?\1/', '', $line);
                if (preg_match('/^<!--\s+(?:fold|tab)\s+(.+?)\s*-->/', $trimmed, $label) === 1) {
                    array_push($phrases, ...$this->phrasesIn($label[1], $index + 1));
                    continue;
                }
            }
            if ($blockEnd !== null) {
                $blockEnd = str_contains($line, $blockEnd) ? null : $blockEnd;
                continue;
            }
            foreach (self::BLOCK_ENDS as $opener => $end) {
                if (in_array($opener, $comments, true) && str_starts_with($trimmed, $opener)) {
                    $blockEnd = str_contains(substr($trimmed, strlen($opener)), $end) ? null : $end;
                    continue 2;
                }
            }
            foreach ($comments as $comment) {
                if (str_starts_with($trimmed, $comment)) {
                    continue 2;
                }
            }
            if (!$quoted) {
                array_push($phrases, ...$this->phrasesIn($line, $index + 1, $before));
                $previous = trim($line);
                continue;
            }
            preg_match_all(self::QUOTED, $line, $strings);
            foreach ($strings[0] as $string) {
                array_push($phrases, ...$this->phrasesIn($string, $index + 1));
            }
            $rest = (string) preg_replace(self::QUOTED, '', $line);
            $opens = $multiline ? strpos($rest, '"') : false;
            if ($opens !== false) {
                $open = true;
                array_push($phrases, ...$this->phrasesIn(substr($rest, $opens + 1), $index + 1));
            }
        }

        return $phrases;
    }

    /**
     * Each string value under the decoded JSON value, with its JSON pointer.
     *
     * @return list<array{string, string}>
     */
    private static function stringsOf(mixed $value, string $pointer): array
    {
        if (is_string($value)) {
            return [[$pointer, $value]];
        }
        if (!is_array($value)) {
            return [];
        }
        $strings = [];
        foreach ($value as $key => $item) {
            array_push($strings, ...self::stringsOf($item, $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key)));
        }

        return $strings;
    }

    /** Where the first double quote no backslash escapes stands in the line, or null. */
    private static function closingQuote(string $line): ?int
    {
        for ($at = 0, $length = strlen($line); $at < $length; $at++) {
            if ($line[$at] === '\\') {
                $at++;
            } elseif ($line[$at] === '"') {
                return $at;
            }
        }

        return null;
    }

    /**
     * Each phrase in the text, with white space folded.
     *
     * The line of prose before it, when given, is read with it, so a phrase that starts there and
     * ends here is found on the line it starts on, and a word there such as "linked" still tells
     * another program's app from Tabularr.
     *
     * @return list<array{int, string}>
     */
    private function phrasesIn(string $text, int $line, string $before = ''): array
    {
        $lead = $before === '' ? 0 : strlen($before) + 1;
        $matches = [];
        $lines = [];
        foreach ([self::APP_PHRASE, self::APP_WORD] as $pattern) {
            preg_match_all($pattern, $lead === 0 ? $text : $before . ' ' . ltrim($text), $found, PREG_OFFSET_CAPTURE);
            foreach ($found[0] as [$match, $offset]) {
                if ($offset + strlen($match) <= $lead) {
                    continue;
                }
                $matches[$offset] = $match;
                $lines[$offset] = $offset < $lead ? $line - 1 : $line;
            }
        }
        if (trim($text, " 	
\"'") === 'Application') {
            $matches[$lead] = 'Application';
            $lines[$lead] = $line;
        }
        ksort($matches);

        return array_values(array_map(
            static fn(string $match, int $offset): array => [$lines[$offset], (string) preg_replace('/\s+/', ' ', $match)],
            $matches,
            array_keys($matches),
        ));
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
        if (is_file($root)) {
            return [$folder];
        }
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
