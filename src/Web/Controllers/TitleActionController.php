<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Core\Files\WritePolicy;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\MediaManagerTitleEditService;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\Icon;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Security\CsrfService;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;

/**
 * Title-scoped actions from the media detail panel's kebab menu.
 *
 * Edit Title reads and writes the title's own settings in one Sonarr or Radarr connection
 * through {@see MediaManagerTitleEditService}, as docs/MEDIA_MANAGER_TITLE_EDIT.md describes.
 * Move Title, Delete Title and Run Task on Title reuse the selection dialogs against the
 * title, so they need nothing here.
 */
final class TitleActionController
{
    /** What the Edit Title dialog says when the database did not answer for the title. */
    public const string TITLE_UNREAD = 'The database did not answer, so the title could not be read. Nothing was changed.';

    public function __construct(
        private readonly MediaIdentityRepository      $mediaIdentityRepository,
        private readonly CsrfService                  $csrfService,
        private readonly ViewRenderer                 $viewRenderer,
        private readonly ResultHandler                $resultHandler,
        private readonly LoggerInterface              $logger,
        private readonly MediaManagerTitleEditService $titleEdits,
        private readonly WritePolicy                  $writePolicy,
        private readonly MercurePublisher             $mercurePublisher,
        private readonly TitleModalArt                $titleArt,
    ) {}

    /**
     * GET /partials/title/{id}/edit?connection_id=N, the Edit Title dialog of one title in one
     * connection.
     *
     * A form the connection cannot answer renders the dialog with its error line and no fields,
     * so the reader learns which app failed.
     */
    public function editDialogPartial(Request $request): Response
    {
        $titleId = $request->getIntRoute('id');
        $connectionId = $request->getIntQuery('connection_id');
        if ($titleId < 1 || $connectionId < 1) {
            $this->logger->notice(sprintf(NameMark::fromStars('*Edit Title* dialog refused title=%d connection=%d.'), $titleId, $connectionId), LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('Choose a title and a connection.'), 400);
        }
        $read = $this->mediaIdentityRepository->findTitleById($titleId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Response::html(InlineStatus::error(self::TITLE_UNREAD), 503);
        }
        $title = $read->getValue();
        if ($title === null) {
            $this->logger->notice(sprintf(NameMark::fromStars('*Edit Title* dialog found no title %d.'), $titleId), LogCategory::forClass(self::class));
            return Response::html(InlineStatus::error('Title not found.'), 404);
        }

        $form = $this->titleEdits->form($titleId, $connectionId)->log($this->resultHandler, __METHOD__);
        $rules = $form->isSuccess()
            ? $this->titleEdits->hasAutoTagRules($connectionId)->log($this->resultHandler, __METHOD__)
            : null;
        $connectionName = $form->isSuccess() ? $form->getValue()->connectionName : $this->connectionName($titleId, $connectionId);

        return Response::html($this->viewRenderer->render('partials/title-edit-dialog.php', [
            'mediaTitleId'    => $titleId,
            'connectionId'    => $connectionId,
            'titleName'       => self::titleName($title),
            'titlePath'       => Cast::toString($title['title_path'] ?? ''),
            'connectionName'  => $connectionName,
            'art'             => $this->titleArt->forTitle($titleId, self::titleName($title), [$connectionName]),
            'form'            => $form->isSuccess() ? $form->getValue() : null,
            'loadError'       => $form->isSuccess() ? '' : ReaderMessage::of($form),
            'hasAutoTagRules' => $rules !== null && $rules->isSuccess() && $rules->getValue(),
            'readOnlyReason'  => $this->writePolicy->isReadOnly() ? WritePolicy::GLOBAL_READ_ONLY_MESSAGE : '',
            'csrfToken'       => $this->csrfService->ensureSessionToken(),
        ]));
    }

    /**
     * POST /ui/title/{id}/edit?connection_id=N
     *
     * `changes` is a JSON object of the changed fields, a bool for a toggle and an option value
     * for a choice. The `titleEditSaved` trigger carries what the app kept, and an accepted Save
     * also refreshes the title's tags and table rows through `titleTagsChanged`.
     */
    public function editDialogPost(Request $request): Response
    {
        // A Save that changes the series type, language or episode order waits for Sonarr's own
        // refresh, so the lock goes first.
        self::releaseSessionLock();
        $titleId = $request->getIntRoute('id');
        $connectionId = $request->getIntInput('connection_id');
        $patch = self::titleEditPatch($request);
        if ($patch->isFailure()) {
            return $this->editError(ReaderMessage::of($patch));
        }
        $saved = $this->titleEdits->save($titleId, $connectionId, $patch->getValue())->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->editError(ReaderMessage::of($saved));
        }

        $result = $saved->getValue();
        $trigger = ['titleEditSaved' => $result->toArray()];
        if ($result->outcome->isAccepted()) {
            $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles([$titleId]))
                ->log($this->resultHandler, __METHOD__);
            $trigger['titleTagsChanged'] = ['media_title_ids' => [$titleId], 'catalog_changed' => false];
        }

        return JsonResponseHeader::apply(Response::html(''), $trigger, $this->logger);
    }

    // Private

    /**
     * The posted `changes` as a patch. A blank field is no change, which the editor refuses.
     *
     * @return Result<MediaManagerTitlePatch>
     */
    private static function titleEditPatch(Request $request): Result
    {
        $raw = trim($request->getStringInput('changes'));
        $jsonError = null;
        $decoded = $raw === '' ? [] : RequestJson::decodeValue($raw, $jsonError);
        if ($jsonError !== null || !is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return Result::invalidArgumentFailure('Changes must be a JSON object of field keys and values.');
        }
        $values = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key) || (!is_bool($value) && !is_string($value))) {
                return Result::invalidArgumentFailure(sprintf('Field %s takes a checkbox value or an option value.', $key));
            }
            $values[$key] = $value;
        }

        return Result::successWithObject(new MediaManagerTitlePatch($values), NameMark::fromStars('Read the *Edit Title* changes.'));
    }

    /** An Edit Title Save that failed. htmx swaps no 4xx, so the dialog shows the reason in its footer. */
    private function editError(string $message): Response
    {
        $this->logger->notice(sprintf(NameMark::fromStars('*Edit Title* save failed error="%s"'), $message), LogCategory::forClass(self::class));

        return Response::html(EmptyState::line($message, Icon::ErrorAlert, error: true), 422);
    }

    /** The connection's name among the title's Edit Title connections, or empty when none holds it. */
    private function connectionName(int $titleId, int $connectionId): string
    {
        $connections = $this->titleEdits->connections($titleId)->log($this->resultHandler, __METHOD__);
        foreach ($connections->isSuccess() ? $connections->getValue() : [] as $connection) {
            if ($connection->connectionId === $connectionId) {
                return $connection->name;
            }
        }

        return '';
    }

    /**
     * The title's display name, or its folder's name when the row has none.
     *
     * @param array<string, mixed> $title
     */
    private static function titleName(array $title): string
    {
        $name = Cast::toString($title['title'] ?? '');
        $path = Cast::toString($title['title_path'] ?? '');

        return $name !== '' ? $name : PathNormalizer::baseName(rtrim($path, '/\\'));
    }

    /** Releases PHP's session lock, so the browser's other tabs keep working while a Save waits on the app. */
    private static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
