<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Help;

use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangeMediaLocationSystemTask;
use App\Tasks\System\LibraryListExportSystemTask;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\MoveToTrash;
use App\Tasks\User\Manage\RenameFiles;
use App\Tasks\User\Manage\UploadFiles;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpTopic;
use PHPUnit\Framework\TestCase;
use Site\Content\ContentScanner;
use Tests\Support\Site\WritesSiteContent;

require_once __DIR__ . '/../../../../tools/help-coverage.php';

/**
 * Every dialog draws its help button, and every page header that can show one does.
 *
 * A help page claims a dialog or a page in its own header, so the button has to be in place
 * before any page claims it. A dialog with no `HelpDialog` case, or a case two dialogs share,
 * would open no help or the wrong page. A dialog with options has a page that explains it.
 */
final class HelpDialogCoverageTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../../site';

    /**
     * The places that build a dialog shell with no help button, each with why it has none.
     */
    private const array SHELLS_WITH_NO_BUTTON = [
        'web/assets/js/app/help-body.js'                 => 'The viewer of one picture of a help page.',
        'web/assets/js/app/ctx-busy.js'                  => 'The loading shell of a slow dialog, which holds a spinner.',
        'src/Web/Controllers/TaskPartialsController.php' => 'The monitor\'s invalid task id, which holds one line of text.',
        'src/Web/Controllers/TrackPresetController.php'  => 'The frame around the builder, whose own view draws the button.',
        'src/Web/Views/partials/settings/backups/watch-history-modals.php' => 'The frames of two dialogs, whose own views draw the button.',
        'src/Web/Views/partials/settings/metadata/plex-provider-modal.php' => 'The frame of a dialog, whose own view draws the button.',
    ];

    /** Each dialog that starts one task, and the task whose manual page explains it. */
    private const array TASK_DIALOGS = [
        'BulkRename'    => RenameFiles::class,
        'CopyToFolder'  => CopyFiles::class,
        'Delete'        => MoveToTrash::class,
        'EditTracks'    => EditTracks::class,
        'ExportLibraryList' => LibraryListExportSystemTask::class,
        'MediaLocation' => ChangeMediaLocationSystemTask::class,
        'MoveToFolder'  => MoveFiles::class,
        'Rename'        => RenameFiles::class,
        'UploadFiles'   => UploadFiles::class,
    ];

    /** Markup that opens a dialog shell, which a selector naming `.modal-content` is not. */
    private const string DIALOG_SHELL = '/class(?:Name)?\s*=\s*\\\\?"modal-content[ "]/';

    /** A control a person chooses with, in the source of a view. */
    private const string VIEW_CONTROL = '/<(?:input|select|textarea)\b(?![^>]*type="hidden")|data-combo=|ToggleSwitch::html\(/';

    public function testEveryDialogWithOptionsOpensAPageThatExplainsIt(): void
    {
        self::assertSame(
            [],
            array_keys(help_coverage_missing(self::SITE . '/content')['dialogs']),
            'These dialogs have no page. Claim the topic in the page that explains the dialog, give the dialog its task in HelpDialog::taskKey(), or say why it has nothing to explain in HelpDialog::noPageReason().',
        );
    }

    public function testTheCheckFindsADialogThatLosesItsPage(): void
    {
        $root = $this->writeSite([
            'guides/g/_group.md' => self::group('G', 1),
            'guides/g/a.md'      => self::page('A', 1, "## Folders\n", "help:\n  - dialog:library-path#folders\n"),
        ]);

        $missing = help_coverage_missing($root . '/content')['dialogs'];

        self::assertArrayNotHasKey(HelpDialog::LibraryPath->topic(), $missing);
        self::assertArrayHasKey(HelpDialog::Library->topic(), $missing);
    }

    public function testADialogWithNoPageHoldsNothingToChooseAndNoPageClaimsIt(): void
    {
        $sources = [];
        foreach ($this->views() as $relative => $source) {
            preg_match_all(self::VIEW_HELP, $source, $matches);
            foreach ($matches[1] as $case) {
                $sources[$case] = $source;
            }
        }

        $wrong   = [];
        $claimed = $this->claimedTopics();
        foreach (HelpDialog::cases() as $dialog) {
            if ($dialog->noPageReason() === null) {
                continue;
            }
            if (isset($claimed[$dialog->topic()])) {
                $wrong[] = $dialog->name . ' has a page, so it needs no reason.';
            }
            if (preg_match(self::VIEW_CONTROL, $sources[$dialog->name] ?? '') === 1) {
                $wrong[] = $dialog->name . ' holds a control, so it needs a page.';
            }
        }

        self::assertSame([], $wrong);
        self::assertSame(1, preg_match(self::VIEW_CONTROL, '<input type="text" name="a">'), 'The pattern finds a control.');
        self::assertSame(0, preg_match(self::VIEW_CONTROL, '<input type="hidden" name="a">'), 'A hidden field is no choice.');
    }

    public function testADialogThatStartsOneTaskOpensThatTasksPage(): void
    {
        $pages = (new ContentScanner(self::SITE . '/content'))->scan()['help'];
        foreach (self::TASK_DIALOGS as $case => $task) {
            $dialog = constant(HelpDialog::class . '::' . $case);
            self::assertInstanceOf(HelpDialog::class, $dialog);
            $claimers = array_keys(array_filter($pages, static fn(array $claims): bool => in_array($dialog->topic(), $claims, true)));
            self::assertCount(1, $claimers, $case . ' has one page.');
            self::assertContains('task:' . (new TaskRegistry())->keyFor($task), $pages[$claimers[0]], $case . ' opens the page of the task it starts.');
        }
    }

    public function testEveryPlaceThatBuildsADialogDrawsAHelpButtonOrSaysWhyNot(): void
    {
        $repository = dirname(self::SITE);
        $files      = [];
        foreach ([$repository . '/src/Web', $repository . '/web/assets/js/app'] as $folder) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['php', 'js'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }

        $found = [];
        foreach ($files as $path) {
            $source = (string) file_get_contents($path);
            if (preg_match(self::DIALOG_SHELL, $source) !== 1) {
                continue;
            }
            $relative         = str_replace('\\', '/', substr($path, strlen($repository) + 1));
            $found[$relative] = str_contains($source, 'ModalChrome::help(') || str_contains($source, 'modalHelpHtml(');
        }

        $unexplained = array_keys(array_filter($found, static fn(bool $draws): bool => !$draws));
        sort($unexplained);
        $listed = array_keys(self::SHELLS_WITH_NO_BUTTON);
        sort($listed);

        self::assertGreaterThan(40, count($found), 'The scan found too few dialogs to have read the code.');
        self::assertSame($listed, $unexplained, 'A dialog shell draws a help button, or SHELLS_WITH_NO_BUTTON says why not.');
    }

    /**
     * @return array<string, true> Every topic the shipped pages claim.
     */
    private function claimedTopics(): array
    {
        $claimed = [];
        foreach ((new ContentScanner(self::SITE . '/content'))->scan()['help'] as $entries) {
            foreach ($entries as $entry) {
                $parsed = HelpTopic::parse($entry);
                if ($parsed !== null) {
                    $claimed[$parsed['topic']] = true;
                }
            }
        }

        return $claimed;
    }

    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    private const string SCRIPTS = __DIR__ . '/../../../../web/assets/js/app';

    /** The help panel is help itself, so its close button stands alone. */
    private const array HELP_ITSELF = ['partials/help/panel.php', 'help-body.js', 'help-panel.js', 'modal-chrome.js'];

    /** A view's help button, which stands right before its close button. */
    private const string VIEW_HELP = '/<\?= ModalChrome::help\(HelpDialog::(\w+), \$helpTopics \?\? null\) \?>\s*<\?= ModalChrome::close\(/';

    /** A script's help button, which stands right before its close button. */
    private const string SCRIPT_HELP = '/\$\{modalHelpHtml\("([a-z0-9-]+)"\)\}\s*\$\{modalCloseHtml\(/';

    /** A confirm a script asks, whose help button `app/confirm` draws from this option. */
    private const string SCRIPT_CONFIRM_HELP = '/\bhelpDialog:\s*"([a-z0-9-]+)"/';

    /** A confirm the server writes as `app/confirm` options, in a presenter. */
    private const string PRESENTER_CONFIRM_HELP = "/'helpDialog'\s*=>\s*HelpDialog::(\w+)->value/";

    /** The presenters that write confirm options. */
    private const string PRESENTERS = __DIR__ . '/../../../../src/Web/Presenters';

    public function testEveryViewDialogDrawsItsHelpButtonBeforeItsCloseButton(): void
    {
        $missing = [];
        foreach ($this->views() as $relative => $source) {
            if (in_array($relative, self::HELP_ITSELF, true)) {
                continue;
            }
            $closes = substr_count($source, '<?= ModalChrome::close(');
            $helps  = preg_match_all(self::VIEW_HELP, $source);
            if ($closes !== $helps) {
                $missing[] = sprintf('%s has %d close buttons and %d help buttons before them', $relative, $closes, $helps);
            }
        }

        self::assertSame([], $missing);
    }

    public function testEveryDialogAScriptBuildsWithAHeaderDrawsItsHelpButton(): void
    {
        $missing = [];
        foreach ($this->scripts() as $name => $source) {
            if (in_array($name, self::HELP_ITSELF, true)) {
                continue;
            }
            $closes = preg_match_all('/\$\{modalCloseHtml\(/', $source);
            $helps  = preg_match_all(self::SCRIPT_HELP, $source);
            if ($closes !== $helps) {
                $missing[] = sprintf('%s has %d close buttons and %d help buttons before them', $name, $closes, $helps);
            }
        }

        self::assertSame([], $missing);
    }

    public function testEveryCaseNamesOneDialogAndEveryDialogHasACase(): void
    {
        $byName = [];
        foreach (HelpDialog::cases() as $dialog) {
            $byName[$dialog->name] = $dialog->value;
        }
        $used = [];
        foreach ($this->views() as $source) {
            preg_match_all(self::VIEW_HELP, $source, $matches);
            foreach ($matches[1] as $case) {
                $used[] = $byName[$case] ?? 'no case ' . $case;
            }
        }
        foreach ($this->scripts() as $source) {
            preg_match_all(self::SCRIPT_HELP, $source, $matches);
            array_push($used, ...$matches[1]);
            // One confirm may be asked from two branches of the same script.
            preg_match_all(self::SCRIPT_CONFIRM_HELP, $source, $matches);
            array_push($used, ...array_values(array_unique($matches[1])));
        }
        foreach (glob(self::PRESENTERS . '/*.php') ?: [] as $file) {
            // A blocked and an open Delete Tag are one confirm in two states.
            preg_match_all(self::PRESENTER_CONFIRM_HELP, (string) file_get_contents($file), $matches);
            foreach (array_unique($matches[1]) as $case) {
                $used[] = $byName[$case] ?? 'no case ' . $case;
            }
        }

        $counts = array_count_values($used);
        $cases  = array_map(static fn(HelpDialog $dialog): string => $dialog->value, HelpDialog::cases());
        self::assertSame([], array_keys(array_filter($counts, static fn(int $count): bool => $count > 1)), 'These ids name two dialogs.');
        self::assertSame([], array_values(array_diff($cases, $used)), 'These cases name no dialog.');
        self::assertSame([], array_values(array_diff($used, $cases)), 'These ids are no case.');
    }

    /** The top bar draws the page's button, so no page draws one of its own. */
    public function testTheTopBarOpensTheHelpOfEveryPageAHelpHeaderMayClaim(): void
    {
        $own = [];
        foreach ($this->views() as $relative => $source) {
            if (str_contains($source, 'HelpButton::') && $relative !== 'layout.php') {
                $own[] = $relative;
            }
        }
        self::assertSame([], $own, 'The top bar holds the one help button of a page.');
        self::assertStringContainsString('HelpButton::topbar($__settingsActiveNav, $helpTopics ?? null)', (string) file_get_contents(self::VIEWS . '/layout.php'));

        $drawn = [];
        $app = array_map(static fn(AppDestination $destination): string => $destination->pageId(), AppDestination::cases());
        foreach (['media-table', ...$app, ...SettingsDestination::pageIds()] as $activeNav) {
            $drawn[] = substr(HelpTopic::ofPage($activeNav), strlen('page:'));
        }
        sort($drawn);
        $listed = array_keys(HelpTopic::buttonPages());
        sort($listed);

        self::assertSame($listed, $drawn, 'HelpTopic::buttonPages() names the pages a help header may claim, so it lists exactly the pages whose button opens their own help.');
    }

    /**
     * @return array<string, string> Each view's source by its path under the views folder.
     */
    private function views(): array
    {
        $views    = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $relative         = str_replace('\\', '/', substr($file->getPathname(), strlen(self::VIEWS) + 1));
                $views[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($views);
        self::assertGreaterThan(50, count(array_filter($views, static fn(string $s): bool => str_contains($s, 'ModalChrome::close('))), 'The scan found too few dialogs to have read the views.');

        return $views;
    }

    /**
     * @return array<string, string> Each script's source by its file name.
     */
    private function scripts(): array
    {
        $scripts = [];
        foreach (glob(self::SCRIPTS . '/*.js') ?: [] as $file) {
            $scripts[basename($file)] = (string) file_get_contents($file);
        }

        return $scripts;
    }
}
