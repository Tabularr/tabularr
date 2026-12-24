<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Web\Http\Response;
use App\Web\Presenters\EpisodeOrderPanelAction;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Templating\ViewRenderer;

/**
 * Draws one card of Metadata Matches' Episode Matching area in its own place, for every route that
 * answers a press on it.
 *
 * A card can stay open in a tab while its series' order is changed in another one, so a button that
 * acts for the order in use sends the order its card shows. {@see answerOutdated()} answers such a press
 * with the card drawn again and nothing started, where that order is no longer the one in use.
 */
final readonly class EpisodeOrderCards
{
    /** What the toast of {@see answerOutdated()} says where another order is in use in Tabularr. */
    public const string CHANGED_IN_TABULARR = 'The order was changed in Tabularr after this card was drawn, so nothing was started.';

    /** What it says where Plex shows the series in another order. */
    public const string CHANGED_IN_PLEX = 'The order was changed in Plex after this card was drawn, so nothing was started.';

    /** What it says of an Undo of Set in Tabularr that another choice followed. */
    public const string CHANGED_SINCE_SET = 'The order was changed in Tabularr after this card was drawn, so nothing was undone.';

    /** What it says of that Undo where the order in use now could not be read, so nothing says that it is still the one to undo. */
    public const string CHOICE_NOT_READ = 'The order of this series could not be read, so nothing was undone.';

    /** What it says of any press on the card of a series without a file, such as one that was merged into another title. */
    private const string NO_FILES = 'This series holds no files any more, so nothing was ';

    public function __construct(
        private EpisodeOrderReview $orders,
        private SetEpisodeOrderPreview $keptReads,
        private EpisodeRenameOnCard $renameOnCard,
        private WrongEpisodeReview $wrong,
        private ViewRenderer $viewRenderer,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The card open on the order `$cardOrder` names, as `service|value`, or closed for ''.
     *
     * @param string $viewGroup The group of the view the card stands in, which a card in another group says it moved from.
     * @param array{notice: string, failed: bool, undo: array<string, string>|null, at?: string, usedService?: string, used?: string}|null $done What an action did, which the card says in a toast.
     */
    public function html(EpisodeOrderReviewRow $row, string $cardOrder, string $viewGroup = '', ?array $done = null): string
    {
        return $this->viewRenderer->render('partials/review-matches-order-card.php', [
            'row' => $this->renameOnCard->forCard($this->keptReads->withKeptReads($row), $cardOrder),
            'cardOrder' => $cardOrder,
            'viewGroup' => $viewGroup,
            // The half of the page that lists the series now, for a card drawn for a half of Media Server: No Match.
            'serverNow' => str_starts_with($viewGroup, 'server-') ? $this->serverHalfOf($row->titleId) : null,
            'done' => $done,
        ]);
    }

    /** What an action on a series did, as a line in the place of its card, where the series has no card any more. */
    public function line(int $titleId, string $notice, bool $failed): string
    {
        return $this->viewRenderer->render('partials/review-matches-done.php', ['notice' => $notice, 'failed' => $failed, 'titleId' => $titleId, 'undo' => null, 'cardId' => 'episode-card-' . $titleId]);
    }

    /**
     * The half of Media Server: No Match that lists the series, `switch` or `needs`, or '' when
     * neither half lists it, or null when the halves cannot be read, and then the card says nothing of
     * a move. The halves are the ones the page lists from, which
     * {@see EpisodeOrderReview::serverGroups()} keeps until a table they are read from changes.
     */
    public function serverHalfOf(int $titleId): ?string
    {
        $halves = $this->orders->serverGroups($this->wrong->kinds())->log($this->resultHandler, __METHOD__);

        return $halves->isSuccess() ? $halves->getValue()[$titleId] ?? '' : null;
    }

    /**
     * The answer to a press on a panel's button that starts a task for the order in use, where
     * `$cardOrder`, the order the card shows, is no longer that order, or null where it still is and
     * the task starts. A series whose orders cannot be read now, or that holds no files any more, starts nothing
     * either, because nothing says which order the task would act for.
     */
    public function outdated(int $titleId, EpisodeOrderPanelAction $action, string $cardOrder, string $viewGroup): ?Response
    {
        $read = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);
        $row = $read->isSuccess() ? $read->getValue() : null;

        return $row?->isInUseFor($action, $cardOrder) === true ? null : $this->answerOutdated(
            $titleId,
            $row,
            $cardOrder,
            $viewGroup,
            match (true) {
                $read->isFailure() => 'The episode orders of this series could not be read, so nothing was started.',
                $row === null => self::NO_FILES . 'started.',
                $action === EpisodeOrderPanelAction::WritePlexmatch => self::CHANGED_IN_PLEX,
                default => self::CHANGED_IN_TABULARR,
            },
        );
    }

    /**
     * The answer to a press that would change the order of a series that holds no files any more, or null
     * where it holds some. A merge or a removal takes the files of a series after its card was drawn, and a choice
     * kept on the title it left would change nothing a person sees.
     *
     * @param string $change What the press would have done, as `changed` or `undone`.
     */
    public function withoutFiles(int $titleId, string $change): ?Response
    {
        $read = $this->orders->rowFor($titleId)->log($this->resultHandler, __METHOD__);

        return $read->isSuccess() && $read->getValue() === null ? $this->answerOutdated($titleId, null, '', '', self::NO_FILES . $change . '.') : null;
    }

    /**
     * The card drawn again in its own place, whatever the pressed button would have drawn, with
     * `$notice` in a toast, or the line alone where the series no longer has a card.
     */
    public function answerOutdated(int $titleId, ?EpisodeOrderReviewRow $row, string $cardOrder, string $viewGroup, string $notice): Response
    {
        $body = $row === null
            ? $this->line($titleId, $notice, true)
            : $this->html($row, $cardOrder, $viewGroup, ['notice' => $notice, 'failed' => true, 'undo' => null]);

        return Response::html($body)->withHeader('HX-Retarget', '#episode-card-' . $titleId)->withHeader('HX-Reswap', 'outerHTML');
    }
}
