<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ReachabilityVerdict;
use App\Web\Config\Icon;

/**
 * The inline status line under the library-path field, for a path this machine cannot
 * open.
 *
 * It lives here rather than in {@see \App\Web\Controllers\LibraryController}, because
 * its markup is a contract with the browser rather than an implementation detail. The
 * `data-path-suggestion` attribute below is what `settings-libraries.js` reads to fill the
 * field in, and a contract with another language should be pinned by a test that can be
 * changed under it, which a private method inside a controller cannot.
 *
 * Everything is server-rendered and inert, using `type="button"` and no `hx-*` attributes.
 * This fragment is swapped into `#path-input-status` on every keystroke, and an element
 * issuing its own request from in there would inherit `hx-target` from the field above it,
 * because htmx resolves that from ancestors, and swap its response into the wrong place.
 * Nothing here requests anything. The JS writes the input's value and dispatches `input`,
 * which the field's own `hx-trigger` answers.
 *
 * A UNC path is full of backslashes and a share name may legally contain `&` or a
 * quote, so every interpolation here is escaped, including the one that goes into an
 * attribute, which `ENT_QUOTES` makes safe.
 */
final class PathStatusPresenter
{
    /**
     * Said when nothing could be worked out, which is rare and worth keeping for that
     * reason.
     *
     * {@see \App\Core\Utils\PathReachability} asks the filesystem, so a missing folder
     * says whether its parent exists, a file says it is a file, and an unreadable folder
     * says so. This is left for the case where the path opened between the two probes,
     * meaning a mount that came back mid-keystroke.
     *
     * It agrees with what the save does, which is refuse, because `upsertPath()` calls
     * `saveLibraries(requirePathsExist: true)`. A line inviting the user to save anyway is
     * then rejected with a raw `[ConfigNormalizer]` message, which is the sequence a
     * mapped network drive walks a Windows user through. The specific reasons keep the
     * same promise by describing the path rather than inviting a save.
     */
    private const string NOT_FOUND = 'Not found on this machine, so it cannot be saved yet.';

    private function __construct() {}

    /**
     * The warning line for an unopenable path, the one-click fix when the machine knows
     * of a path that would work, and the escape hatch when it does not.
     *
     * The suggestion is offered only for a drive letter that is a real network mapping
     * whose share is already openable from here. A virtual drive, such as RaiDrive, rclone
     * or the Google Drive client, resolves to nothing and gets the sentence alone, because
     * its own UNC name is as session-bound as the letter was and offering it would be a
     * second dead end dressed as a fix. See {@see \App\Core\Utils\PathReachability}.
     *
     * "Add Anyway" always appears, because a path this machine cannot open is not the same
     * claim as a path that is wrong. A NAS asleep right now, or a drive only the user's own
     * login session can see, is a real library. It is offered second and styled to recede,
     * so the fix, where there is one, reads first.
     */
    public static function unreachable(ReachabilityVerdict $verdict, string $path): string
    {
        $message = $verdict->message === '' ? self::NOT_FOUND : $verdict->message;

        $html = '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> '
            . ViewEscape::escape($message) . '</span>';

        if ($verdict->hasSuggestion()) {
            $suggestion = ViewEscape::escape($verdict->suggestion);
            $html .= '<button type="button" class="btn btn--sm" data-path-suggestion="' . $suggestion . '">'
                . '<i class="' . Icon::ActionApply->classes() . '"></i> Use <code>' . $suggestion . '</code>'
                . '</button>';
        }

        // It carries the path rather than a flag, because the server honors the
        // acknowledgment only while it still matches the field, so editing the path after
        // clicking this withdraws it. See LibraryController::acknowledgedPaths().
        return $html
            . '<button type="button" class="btn btn--sm btn--ghost" data-path-allow-unreachable="'
            . ViewEscape::escape($path) . '">Add Anyway</button>';
    }

    /**
     * The line for a path that gave no answer within the patience, with Check Again, which
     * asks once more about the path in the field.
     *
     * It offers no Add Anyway, because saving opens the folder in the request and would wait
     * on the same silence the line reports.
     */
    public static function silent(string $message): string
    {
        return '<span class="dir-status--warn"><i class="' . Icon::StatusWarning->classes() . '"></i> '
            . ViewEscape::escape($message) . '</span>'
            . '<button type="button" class="btn btn--sm" data-recheck="path-status" data-path-recheck>'
            . '<i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>';
    }

    /**
     * The line for a path nobody asked, because the process that asks did not start within the
     * patience, with Check Again. A busy computer starts it late, which says nothing about the
     * folder, so the line blames no folder and offers no Add Anyway.
     */
    public static function notChecked(): string
    {
        return '<span class="dir-status--muted">' . Icon::StatusInfo->html()
            . ' Not checked yet, because this computer was too busy to start the check. ' . OptionName::html('Check Again') . ' in a moment.</span>'
            . '<button type="button" class="btn btn--sm" data-recheck="path-status" data-path-recheck>'
            . '<i class="fa-solid fa-rotate" aria-hidden="true"></i> Check Again</button>';
    }

    /**
     * The standing state of the configured library paths: which of them this machine
     * cannot open right now, which of them were not checked, and why. `''` when they are
     * all fine and all checked.
     *
     * A path can be saved while unopenable, through "Add Anyway", and a library in that
     * state is indistinguishable from an empty one everywhere else in the UI. The list
     * shows the path, scans succeed, and the media table is empty. This is the one surface
     * that says the difference out loud.
     *
     * It is one panel rather than a badge per row. Every probe of an unreachable share pays
     * a network timeout, measured at about 30 s for a UNC whose host is not answering, and
     * a badge per row means one request per path, each able to occupy a worker for that
     * long. Under the two-worker production config a couple of sleeping mounts is the whole
     * server. One request answers for every path at once and names each one.
     *
     * It is never rendered synchronously. The caller loads it after the list has painted.
     * See `settings-libraries-list.php`. A settings page that takes half a minute to appear
     * because a NAS is asleep would be a worse bug than the one this fixes.
     *
     * The unchecked paths are a block of their own. A skipped probe observed nothing, so
     * listing those paths as unopenable claims a fault that was never measured, and leaving
     * them out claims they are fine.
     *
     * @param array<string, string> $unreachable One reason per path saying why it cannot be
     *        opened, which may be `''` when nothing more specific than absence is known.
     * @param array<string, string> $deferred One reason per path saying why this pass did
     *        not check it, which may be `''`.
     */
    public static function libraryReachability(array $unreachable, array $deferred): string
    {
        if ($unreachable === [] && $deferred === []) {
            return '';
        }

        $blocks = '';

        if ($unreachable !== []) {
            $heading = CountFormatter::withNoun(count($unreachable), 'library path', 'library paths') . ' cannot be opened right now.';

            // The reassurance belongs next to the alarm, for the same reason it does in the
            // scan's closing sentence. The safe behavior, leaving the indexed rows alone, is
            // invisible, so a user told only "cannot be opened" assumes the worst.
            $blocks .= '<p><strong>' . $heading . '</strong> '
                . 'Scans skip them and leave whatever is already indexed untouched.</p>'
                . self::pathDisclosure('Show the Paths', '', $unreachable);
        }

        if ($deferred !== []) {
            $several = count($deferred) !== 1;
            $heading = $several
                ? count($deferred) . ' library paths were not checked.'
                : '1 library path was not checked.';

            $blocks .= '<p><strong>' . $heading . '</strong> '
                . ($several ? 'Whether they open' : 'Whether it opens')
                . ' is unknown until the next check, and whatever is already indexed is '
                . 'untouched.</p>'
                . self::pathDisclosure(
                    'Show the Unchecked Paths',
                    ' library-reachability-list--unchecked',
                    $deferred,
                );
        }

        return Callout::html(
            $blocks
            . '<button type="button" class="btn btn--sm library-reachability-retry" data-recheck="library-reachability"'
            . ' hx-post="/settings/libraries/reachability" hx-vals=\'{"retry":"1"}\''
            . ' hx-target="closest .library-reachability" hx-swap="innerHTML"'
            . ' hx-disabled-elt="this"><i class="fa-solid fa-rotate" aria-hidden="true"></i>'
            . ' Check Again</button>',
            CalloutTone::Warning,
            Icon::StatusWarning,
            extra: 'library-reachability-warning',
            bodyTag: 'div',
        );
    }

    /**
     * One disclosure naming each path and the reason beside it.
     *
     * The paths sit behind it because every path of a sleeping NAS lands here at once and an
     * open list pushes the libraries off the screen. Each path is shown as Settings shows a
     * library path, a Windows path with backslashes, and keeps its stored form in
     * `data-stored-path`, which `settings-libraries.js` reads from the unmodified list to mark
     * each affected library with a dot, so the modifier on the unchecked list is what keeps an
     * unchecked path out of that mark.
     *
     * @param array<string, string> $paths One reason per path, which may be `''`.
     */
    private static function pathDisclosure(string $summary, string $listModifier, array $paths): string
    {
        $items = '';
        foreach ($paths as $path => $reason) {
            $items .= '<li><code data-stored-path="' . ViewEscape::escape($path) . '">' . ViewEscape::shownPath(PathNormalizer::forDisplay($path)) . '</code>'
                . ($reason === '' ? '' : ' <span class="library-reachability-reason">' . ViewEscape::escape($reason) . '</span>')
                . '</li>';
        }

        return '<details class="library-reachability-detail"><summary>' . $summary . '</summary>'
            . '<ul class="library-reachability-list' . $listModifier . '">' . $items . '</ul></details>';
    }
}
