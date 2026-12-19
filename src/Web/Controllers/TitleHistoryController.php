<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\TitleMerge;
use App\Library\Identity\TitleMergeRepository;
use App\Library\TitleHistory\TitleChangeCause;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TitleHistoryPresenter;
use App\Web\Templating\ViewRenderer;

/**
 * The Title History dialog of one title, and its two actions: Split Apart, which gives a merged
 * title back as it was, and Merge Again, which undoes a split a person made. Each action answers
 * with the dialog drawn again in place, and queues a Scan & Update of the folder that holds the
 * files, so its sources are read again with the choices it holds now. See docs/MEDIA_IDENTITY.md
 * "Title History".
 */
final class TitleHistoryController
{
    public function __construct(
        private readonly TitleHistoryPresenter $presenter,
        private readonly TitleMerge            $merge,
        private readonly TitleMergeRepository  $merges,
        private readonly TaskHandler           $taskHandler,
        private readonly TaskRegistry          $taskRegistry,
        private readonly ViewRenderer          $viewRenderer,
        private readonly ResultHandler         $resultHandler,
        private readonly LoggerInterface       $logger,
        private readonly MediaIdentityRepository $identity,
    ) {}

    /** GET /partials/history/title/{id}, the dialog's body. */
    public function title(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html($this->error('A title is required.'), 400);
        }

        return $this->body($titleId, '', StatusTone::Success);
    }

    /** GET /partials/history/title?path=, the dialog's body for the title at a title folder. */
    public function titleAt(Request $request): Response
    {
        // A season folder's menu asks with the season's folder, so the folder and the two above
        // it are asked, and the nearest title folder answers.
        $paths = [];
        for ($folder = PathNormalizer::normalize($request->getDecodedStringQuery('path')); $folder !== '' && $folder !== '/' && $folder !== '.' && count($paths) < 3; $folder = PathNormalizer::normalize(dirname($folder))) {
            $paths[] = $folder;
        }
        $found = $paths === [] ? null : $this->identity->findTitleIdentitiesByPaths($paths)->log($this->resultHandler, __METHOD__);
        $titles = $found !== null && $found->isSuccess() ? $found->getValue() : [];
        $titleId = null;
        foreach ($paths as $folder) {
            $titleId ??= isset($titles[$folder]['id']) ? (int) $titles[$folder]['id'] : null;
        }
        if ($titleId === null) {
            return Response::html($this->error('No title holds this folder.'), 404);
        }

        return $this->body($titleId, '', StatusTone::Success);
    }

    /** POST /ui/title/{id}/split-apart, splitting `merged_title_id` apart from title `{id}`. */
    public function splitApart(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $mergedId = $request->getIntInput('merged_title_id');
        if ($titleId === null || $mergedId < 1) {
            return Response::html($this->error('A title and the title merged into it are required.'), 400);
        }
        $facts = $this->merges->findFacts([$mergedId])->log($this->resultHandler, __METHOD__);
        if (!$facts->isSuccess() || ($facts->getValue()[$mergedId]['merged_into'] ?? null) !== $titleId) {
            return $this->body($titleId, 'This merge was split apart already.', StatusTone::Error);
        }
        $split = $this->merge->split($mergedId, TitleChangeCause::person(), true, DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($split->isFailure()) {
            return $this->body($titleId, ReaderMessage::of($split), StatusTone::Error);
        }
        [$readAgain, $tone] = $this->readAgain($titleId);

        return $this->body($titleId, 'Split apart. ' . $readAgain, $tone);
    }

    /** POST /ui/title/{id}/merge-again, merging `other_title_id` into title `{id}` again after a person split them. */
    public function mergeAgain(Request $request): Response
    {
        $titleId = $request->getRouteId();
        $otherId = $request->getIntInput('other_title_id');
        if ($titleId === null || $otherId < 1) {
            return Response::html($this->error('A title and the title split from it are required.'), 400);
        }
        $merged = $this->merge->mergeAgain($otherId, $titleId, DbClock::now())->log($this->resultHandler, __METHOD__);
        if ($merged->isFailure()) {
            return $this->body($titleId, ReaderMessage::of($merged), StatusTone::Error);
        }
        [$readAgain, $tone] = $this->readAgain($titleId);

        return $this->body($titleId, 'Merged again. ' . $readAgain, $tone);
    }

    /**
     * Queues a Scan & Update of the title's folder, and says so in the tone of the notice: a
     * success, or a warning when the scan could not be queued, though the change itself was made.
     *
     * @return array{string, StatusTone}
     */
    private function readAgain(int $titleId): array
    {
        $facts = $this->merges->findFacts([$titleId])->log($this->resultHandler, __METHOD__);
        $path = $facts->isSuccess() ? ($facts->getValue()[$titleId]['path'] ?? '') : '';
        if ($path === '') {
            return ['', StatusTone::Success];
        }
        $scan = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan-and-update'),
            'target_paths'   => [$path],
            'trigger_source' => 'manual',
            'scan_gates'     => 'scan-and-update',
        ])->log($this->resultHandler, __METHOD__);
        if ($scan->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Scan & Update* was not queued after a title change: ') . $scan->getMessage(), LogCategory::forClass(self::class));

            return [NameMark::fromStars('*Scan & Update* could not be queued: ') . rtrim(ReaderMessage::of($scan), '.') . '.', StatusTone::Warning];
        }

        return [NameMark::fromStars('*Scan & Update* reads the title again next.'), StatusTone::Success];
    }

    private function body(int $titleId, string $notice, StatusTone $tone): Response
    {
        $model = $this->presenter->model($titleId)->log($this->resultHandler, __METHOD__);
        if ($model->isFailure()) {
            return Response::html($this->error(ReaderMessage::of($model)), 404);
        }

        return Response::html($this->viewRenderer->render('partials/history-title.php', [
            'model'  => $model->getValue(),
            'notice' => $notice,
            'tone'   => $tone,
        ]));
    }

    private function error(string $message): string
    {
        return $this->viewRenderer->render('partials/history-title.php', ['model' => null, 'notice' => $message, 'tone' => StatusTone::Error]);
    }
}
