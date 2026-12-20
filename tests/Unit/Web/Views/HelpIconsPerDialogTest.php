<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\Rename\BulkRenameMode;
use App\Web\Presenters\HelpIcon;
use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A dialog shows at most two help icons at once, because a hover on the control carries the rest.
 *
 * Each dialog that can draw an icon is rendered in its most crowded states, and the icons in
 * view are counted. An icon in a hidden mode or tab is not in view. The after options are,
 * because their popover opens over the dialog. A view that starts drawing icons fails until it
 * has a state here, and no icon is drawn outside the presenter, so the count sees them all.
 */
final class HelpIconsPerDialogTest extends TestCase
{
    private const int MAX_IN_VIEW = 2;
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/';
    private const string JS_DIR = __DIR__ . '/../../../../web/assets/js/app';

    /** A list of connection names too long for a hover, so each help text that can be an icon is one. */
    private const string LONG = 'a connection with a name that is long enough to push the help of its option past the length of a hover';

    /** The views that draw a help icon, each with the states below or why it needs none. */
    private const array DRAWING = [
        'partials/backup-list-table.php' => 'A table, with one icon beside the Kept badge of the one backup an update keeps.',
        'partials/ctx-dialog-after-options.php' => 'Every footer state below.',
        'partials/ctx-dialog-ask-connections-toggle.php' => 'Every footer state below.',
        'partials/ctx-dialog-release-info.php' => 'The release states below.',
        'partials/ctx-dialog-trash.php' => 'The Delete states below.',
        'partials/media-table/column-builder-modal.php' => 'One icon in the head of the column of sort buttons.',
        'partials/settings/status/health.php' => 'A list, with one icon after the message of an issue that carries help.',
        'partials/trash-table.php' => 'A table, with one icon on a row whose copy is missing.',
    ];

    /** @param array<string, mixed> $data */
    #[DataProvider('dialogStates')]
    public function testADialogShowsAtMostTwoIcons(string $view, array $data): void
    {
        $html = (new CheckedViewRenderer(self::VIEWS))->render($view, $data + ['csrfToken' => 'token', 'errorMessage' => '']);
        $icons = self::iconsInView($html);

        self::assertLessThanOrEqual(
            self::MAX_IN_VIEW,
            count($icons),
            $view . ' shows the help icons: ' . implode(', ', $icons) . '. Put the help of a control in its hover.',
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function dialogStates(): iterable
    {
        $footer = [
            'askConnectionsData' => ['enabled' => true, 'names' => [self::LONG]],
            'askConnectionsDefaultChecked' => true,
            'mediaManagerRenameData' => ['enabled' => true, 'label' => 'Rename in ' . self::LONG],
            'fileUseDefaultChecked' => true,
        ];
        $files = [['id' => 1, 'filename' => 'a.mkv', 'dir' => '/media', 'modified' => 1]];
        foreach (BulkRenameMode::cases() as $mode) {
            foreach (['literal', 'wildcard'] as $match) {
                yield "Bulk Rename, {$mode->value}, $match" => ['partials/ctx-dialog-bulk-rename.php', $footer + [
                    'files' => $files, 'rules' => ['match_mode' => $match], 'lastMode' => $mode->value,
                ]];
            }
        }

        $option = static fn(string $value): array => ['value' => $value, 'label' => ucfirst($value), 'enabled' => true, 'reason' => '', 'help' => 'Help.', 'sourceLabel' => $value];
        $modes = ['mode' => 'files', 'options' => [$option('files'), $option('folders'), $option('titles')]];
        foreach (['move', 'copy'] as $action) {
            yield ucfirst($action) => ["partials/ctx-dialog-path-$action.php", $footer + [
                'fileIds' => [1], 'folderPaths' => [], 'prefillPath' => '/media', 'noteText' => '', 'operationModeData' => $modes, 'favoritePaths' => [],
            ]];
        }
        foreach (['file', 'folder'] as $kind) {
            yield "Rename a $kind" => ['partials/ctx-dialog-path-rename.php', $footer + ['kind' => $kind, 'fileId' => 1, 'folderPath' => '/media/Show', 'currentName' => 'a.mkv']];
        }
        yield 'Upload' => ['partials/ctx-dialog-upload.php', $footer + ['folderPath' => '/media', 'maxFiles' => 10]];
        yield 'Release Info' => ['partials/ctx-dialog-release-info.php', [
            'fileIds' => [1], 'heading' => 'a.mkv', 'fields' => [], 'connectionNames' => [self::LONG],
            'unavailable' => ['One has no match.', 'One is read only.'], 'connectedCount' => 1, 'remoteCount' => 1,
        ]];

        $answer = ['enabled' => true, 'label' => 'Unmonitor in Sonarr', 'reason' => ''];
        $resolution = [
            'all' => ['count' => 2, 'hash' => 'a'], 'shown' => ['count' => 1, 'hash' => 'b'], 'hidden' => ['count' => 1, 'sample' => ['/media/b.mkv']],
            'untracked' => ['checked' => true, 'count' => 0, 'complete' => true],
        ];
        foreach (['files', 'folders', 'titles'] as $mode) {
            foreach ([true, false] as $removing) {
                yield "Delete, $mode" . ($removing ? ', removing' : '') => ['partials/ctx-dialog-trash.php', [
                    'selection' => ['files' => [1], 'folders' => [], 'titles' => [7]],
                    'operationModeData' => ['mode' => $mode] + $modes,
                    'choices' => ['remove_from_media_manager' => $removing],
                    'description' => [
                        'mode' => $mode,
                        'files' => ['resolution' => $resolution, 'reason' => '', 'ask' => $footer['askConnectionsData'], 'unmonitor' => $answer],
                        'folders' => ['folders' => ['/media/Show'], 'resolution' => $resolution, 'reason' => '', 'ask' => $footer['askConnectionsData'], 'unmonitor' => $answer],
                        'titles' => [
                            'titles' => [['id' => 7, 'name' => 'Show', 'path' => '/media/Show', 'fileCount' => 3, 'selectedCount' => 1, 'groups' => [['folder' => '/media/Show', 'files' => [['name' => 'E1.mkv', 'hidden' => false]]]]]],
                            'fileIds' => [1, 2, 3], 'hash' => 'c', 'outside' => 0, 'reason' => '',
                            'removal' => ['enabled' => true, 'label' => 'Remove from Sonarr', 'reason' => ''],
                            'ask' => $footer['askConnectionsData'],
                        ],
                    ],
                ]];
            }
        }
    }

    /** The states reach the limit, so a counter that lost the icons fails here. */
    public function testTheMoveDialogReachesTheLimit(): void
    {
        $states = iterator_to_array(self::dialogStates());
        [$view, $data] = $states['Move'];
        $html = (new CheckedViewRenderer(self::VIEWS))->render($view, $data + ['csrfToken' => 'token', 'errorMessage' => '']);

        self::assertSame(['Ask Connections to Rescan', 'Rename in ' . self::LONG], self::iconsInView($html));
    }

    /** A view that draws an icon has a state above, and a listed view still draws one. */
    public function testEveryViewThatDrawsAnIconIsListed(): void
    {
        $drawing = [];
        foreach (self::files(self::VIEWS, 'php') as $path) {
            $source = (string) file_get_contents($path);
            self::assertDoesNotMatchRegularExpression('/class="help-icon|fa-circle-info|[\s"]data-help[\s>]/', $source, $path . ' draws a help icon by hand.');
            if (preg_match('/HelpIcon::popover\(|->helpIconHtml\(\)/', $source) === 1) {
                $drawing[] = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', (string) realpath(self::VIEWS))) + 1);
            }
        }
        sort($drawing);

        self::assertSame(array_keys(self::DRAWING), $drawing);
    }

    public function testNoScriptBuildsAnIcon(): void
    {
        $files = self::files(self::JS_DIR, 'js');
        self::assertGreaterThan(250, count($files));
        foreach ($files as $path) {
            if (basename($path) === 'icons.js') {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/class=\\\\?["\'][^"\']*help-icon|className = "[^"]*help-icon|control-help"\)/', (string) file_get_contents($path), $path);
        }
    }

    /** The counter sees an icon in view, one behind a closed mode and one in the after options. */
    public function testTheCounterSeesWhatTheReaderSees(): void
    {
        $icon = HelpIcon::popover('Shown', 'Help.');
        $html = '<div>' . $icon . '</div><fieldset hidden>' . $icon . '</fieldset>'
            . '<div data-after-options-popover hidden>' . HelpIcon::popover('Options', 'Help.') . '</div>';

        self::assertSame(['Shown', 'Options'], self::iconsInView($html));
    }

    /** @return list<string> the names of the help icons in view */
    private static function iconsInView(string $html): array
    {
        $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);
        $names = [];
        foreach ($document->querySelectorAll('.help-icon') as $icon) {
            for ($node = $icon; $node instanceof Element; $node = $node->parentElement) {
                if ($node->hasAttribute('hidden') && !$node->hasAttribute('data-after-options-popover')) {
                    continue 2;
                }
            }
            $names[] = (string) $icon->getAttribute('aria-label');
        }

        return $names;
    }

    /** @return list<string> */
    private static function files(string $root, string $extension): array
    {
        $files = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator((string) realpath($root), \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === $extension) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
