<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Config;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagRepository;
use App\Web\Config\Icon;
use App\Web\Http\Response;
use App\Web\Query\TitleTagHistoryQuery;
use App\Web\Security\CsrfService;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * A title's tags as `partials/tags/title-strip.php` renders them: the detail panel's lane, or
 * the editor behind the panel's 3-dot menu.
 *
 * The detail panel renders the lane inline, so its chips arrive with the header. The tags
 * endpoint answers the editor, a live update's refresh and a save with the same partial. The
 * sheet's Tags pane reads the same tags grouped by where they come from, through
 * {@see self::groupsResponse()}.
 */
final readonly class TitleTagStrip
{
    public function __construct(
        private TitleTagAssignmentRepository $assignmentRepository,
        private TitleTagRepository $titleTagRepository,
        private CsrfService $csrfService,
        private Config $config,
        private ViewRenderer $viewRenderer,
        private ResultHandler $resultHandler,
        private TitleAppTagEditor $appEditor,
        private TitleModalArt $titleArt,
        private TitleTagChangeText $changeText,
        private TitleTagHistoryQuery $history,
    ) {}

    /**
     * The lane as HTML for the detail panel. A failed read renders the lane's root holding an
     * error line, so a live update still finds the lane and replaces it.
     */
    public function laneHtml(int $mediaTitleId, bool $fileView): string
    {
        $effective = $this->assignmentRepository->listEffectiveForTitle($mediaTitleId)
            ->log($this->resultHandler, __METHOD__);

        return $this->render($mediaTitleId, $fileView, [
            'effectiveTags' => $effective->isSuccess() ? $effective->getValue() : [],
            'laneError' => $effective->isSuccess() ? '' : 'Title tags could not be loaded.',
        ]);
    }

    /** The lane, or the editor for `$editing`, as the tags endpoint answers. A failed read is a 500. */
    public function response(int $mediaTitleId, bool $fileView, bool $editing, ?TitleAppTagEditOutcome $outcome = null): Response
    {
        $effective = $this->assignmentRepository->listEffectiveForTitle($mediaTitleId)
            ->log($this->resultHandler, __METHOD__);
        if ($effective->isFailure()) {
            return self::failure(ReaderMessage::of($effective));
        }
        $data = ['effectiveTags' => $effective->getValue(), 'editing' => $editing];
        if ($editing) {
            // Only the editor offers the catalog, so the lane never reads it.
            $assignable = $this->titleTagRepository->listAssignable()->log($this->resultHandler, __METHOD__);
            if ($assignable->isFailure()) {
                return self::failure(ReaderMessage::of($assignable));
            }
            $data['assignableTags'] = $assignable->getValue();
            $apps = $this->appEditor->config($mediaTitleId, $effective->getValue(), $outcome)
                ->log($this->resultHandler, __METHOD__);
            if ($apps->isFailure()) {
                return self::failure(ReaderMessage::of($apps));
            }
            $data['appEditor'] = $apps->getValue();
            $history = $this->history->forTitle($mediaTitleId)->log($this->resultHandler, __METHOD__);
            if ($history->isFailure()) {
                return self::failure(ReaderMessage::of($history));
            }
            $lines = [];
            foreach (array_slice($history->getValue(), 0, TitleTagHistoryQuery::SHOWN) as $entry) {
                $lines[] = ['day' => $this->changeText->day($entry->at), 'text' => $this->changeText->historyLine($entry)];
            }
            $data['tagHistory'] = $lines;
            $data['tagHistoryMore'] = count($history->getValue()) > TitleTagHistoryQuery::SHOWN;
        }

        return Response::html($this->render($mediaTitleId, $fileView, $data));
    }

    /**
     * The sheet's Tags pane: the title's tags grouped by where they come from, beside each
     * connection's own tags as the editor reads them. A failed read is a 500.
     */
    public function groupsResponse(int $mediaTitleId): Response
    {
        $effective = $this->assignmentRepository->listEffectiveForTitle($mediaTitleId)
            ->log($this->resultHandler, __METHOD__);
        if ($effective->isFailure()) {
            return self::failure('Title tags could not be loaded.');
        }
        $apps = $this->appEditor->config($mediaTitleId, $effective->getValue())->log($this->resultHandler, __METHOD__);
        if ($apps->isFailure()) {
            return self::failure('Title tags could not be loaded.');
        }

        return Response::html($this->viewRenderer->render('partials/media-detail/tags.php', [
            'groups' => TitleTagGroups::build($effective->getValue(), $apps->getValue()['connections']),
            'mediaTitleId' => $mediaTitleId,
            'tagTooltips' => $this->tooltips($effective->getValue()),
        ]));
    }

    /**
     * Each tag's tooltip, its last change, by tag id.
     *
     * @param list<\App\Library\TitleTags\Models\EffectiveTitleTag> $effective
     * @return array<int, string>
     */
    private function tooltips(array $effective): array
    {
        $out = [];
        foreach ($effective as $tag) {
            $out[$tag->tag->id] = $this->changeText->lastChange($tag);
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    private function render(int $mediaTitleId, bool $fileView, array $data): string
    {
        $editing = ($data['editing'] ?? false) === true;
        /** @var list<\App\Library\TitleTags\Models\EffectiveTitleTag> $effective */
        $effective = $data['effectiveTags'] ?? [];

        return $this->viewRenderer->render('partials/tags/title-strip.php', $data + [
            'mediaTitleId' => $mediaTitleId,
            'assignableTags' => [],
            // Only the editor posts, so the lane never mints a session token.
            'csrfToken' => $editing ? $this->csrfService->ensureSessionToken() : '',
            'editing' => $editing,
            'fileView' => $fileView,
            'art' => $editing ? $this->titleArt->forTitle($mediaTitleId) : null,
            'laneError' => '',
            'appEditor' => ['connections' => [], 'results' => [], 'mapping_ids' => []],
            'tagTooltips' => $this->tooltips($effective),
            'tagHistory' => [],
            'tagHistoryMore' => false,
            'displayMode' => $this->config->settingString('ui.title_tags_in_detail'),
            'tagOrder' => $this->config->settingString('ui.title_tags_order_in_detail'),
            'compactChips' => $this->config->settingBool('ui.title_tags_compact_in_detail'),
        ]);
    }

    private static function failure(string $message): Response
    {
        return Response::html(EmptyState::line($message, Icon::ErrorAlert, error: true), 500);
    }
}
