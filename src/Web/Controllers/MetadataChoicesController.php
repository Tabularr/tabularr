<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Model\MetadataSource;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\MetadataChoicesDialog;
use App\Web\Security\CsrfService;
use App\Web\Services\MetadataChoiceEditor;
use App\Web\Services\MetadataChoiceFields;
use App\Web\Services\TitleModalArt;
use App\Web\Templating\ViewRenderer;
use App\Web\ValueCatalogs\ProviderLocaleCatalog;

/** The Metadata Choices dialog of one title or of a selection. None of its routes is public. */
final class MetadataChoicesController
{
    /** What the dialog answers an episode order posted for one title. */
    public const string ONE_ORDER_REFUSED = 'The episode order of one series is changed on its card under Episode Matching on the ' . NameMark::OPEN . 'Metadata Matches' . NameMark::CLOSE . ' page.';

    public function __construct(
        private readonly MetadataChoiceEditor $editor,
        private readonly ProviderLocaleCatalog $locales,
        private readonly CsrfService $csrf,
        private readonly ViewRenderer $viewRenderer,
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler $resultHandler,
        private readonly TitleModalArt $titleArt,
        private readonly LoggerInterface $logger,
    ) {}

    /** GET /partials/ctx-dialog/metadata-choices?title_ids=1,2 */
    public function dialog(Request $request): Response
    {
        $dialog = $this->editor->dialog(self::titleIds($request->getStringQuery('title_ids')))->log($this->resultHandler, __METHOD__);
        if ($dialog->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Metadata Choices* was not opened: ') . $dialog->getMessage(), LogCategory::forClass(self::class));
        }

        return $dialog->isFailure() ? $this->error($dialog) : Response::html($this->viewRenderer->render('partials/ctx-dialog-metadata-choices.php', [
            'dialog'    => $dialog->getValue(),
            'art'       => $dialog->getValue()->isSelection() ? null : $this->titleArt->forTitle($dialog->getValue()->titleIds[0] ?? 0),
            'csrfToken' => $this->csrf->ensureSessionToken(),
        ]));
    }

    /** POST /partials/ctx-dialog/metadata-choices/changes, what saving the fields as they stand would change. */
    public function changes(Request $request): Response
    {
        // A language asks a provider for one title, so the browser's other tabs keep working meanwhile.
        self::releaseSessionLock();
        $patch = $this->patch($request);
        if ($patch->isFailure()) {
            return $this->error($patch);
        }
        $changes = $this->editor->changes(self::titleIds($request->getStringInput('title_ids')), $patch->getValue())->log($this->resultHandler, __METHOD__);

        return $changes->isFailure() ? $this->error($changes) : Response::html($this->viewRenderer->render('partials/metadata-choices-changes.php', [
            'changes'    => $changes->getValue(),
            'outOfBand'  => true,
        ]));
    }

    /**
     * POST /partials/ctx-dialog/metadata-choices. The `metadataChoicesSaved` trigger carries what the save
     * did, and every open page reads the titles' rows again.
     */
    public function save(Request $request): Response
    {
        self::releaseSessionLock();
        $patch = $this->patch($request);
        if ($patch->isFailure()) {
            return $this->error($patch);
        }
        $saved = $this->editor->save(self::titleIds($request->getStringInput('title_ids')), $patch->getValue())->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            $this->logger->notice('Metadata choices were not saved: ' . $saved->getMessage(), LogCategory::forClass(self::class));

            return $this->error($saved);
        }
        $result = $saved->getValue();
        if ($result->titleIds !== []) {
            $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles($result->titleIds))->log($this->resultHandler, __METHOD__);
        }

        // The titles go in the body, because a selection of a few thousand titles would pass the
        // header buffer of a proxy in front of Tabularr.
        return JsonResponseHeader::eventsWithRowsInBody([
            'metadataChoicesSaved' => [
                'artwork'  => $result->artwork,
                'message'  => $result->message,
                'warns'    => $result->warns,
            ],
            'titleTagsChanged' => ['catalog_changed' => false],
        ], [
            'metadataChoicesSaved' => ['titleIds' => $result->titleIds],
            'titleTagsChanged' => ['media_title_ids' => $result->titleIds],
        ], $this->logger);
    }

    /**
     * Tells the page that an episode order moved a title's first source. Its rows and images follow, and
     * the panel that says so stays as it is.
     */
    public static function announceOrder(Response $response, int $titleId, LoggerInterface $logger): Response
    {
        return JsonResponseHeader::apply($response, [
            'metadataChoicesSaved' => ['titleIds' => [$titleId], 'artwork' => true, 'quiet' => true],
            'titleTagsChanged'     => ['media_title_ids' => [$titleId], 'catalog_changed' => false],
        ], $logger, 'HX-Trigger-After-Settle');
    }

    /**
     * The posted fields that are set. In a selection a field at No Change is not. An episode order
     * for one title is refused, because the dialog shows one series' order and opens its card on
     * Episode Matching, where the order is changed, while a selection may set one order for all.
     *
     * @return Result<MetadataChoicePatch>
     */
    private function patch(Request $request): Result
    {
        $posted = $request->getBodyParam(MetadataChoicePart::EpisodeOrder->value, MetadataChoicesDialog::NO_CHANGE);
        if (count(self::titleIds($request->getStringInput('title_ids'))) === 1 && trim(Cast::toString($posted)) !== MetadataChoicesDialog::NO_CHANGE) {
            return Result::invalidArgumentFailure(self::ONE_ORDER_REFUSED, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $parts = [];
        $values = [];
        foreach ([MetadataChoicePart::FirstSource, MetadataChoicePart::EpisodeOrder, MetadataChoicePart::Language, MetadataChoicePart::CertificationCountry, MetadataChoicePart::OriginalTitle] as $part) {
            $posted = $request->getBodyParam($part->value, MetadataChoicesDialog::NO_CHANGE);
            $value = trim(Cast::toString($posted));
            if ($value === MetadataChoicesDialog::NO_CHANGE) {
                continue;
            }
            $parts[] = $part;
            $values[$part->value] = $value === MetadataChoicesDialog::NO_CHOICE ? null : $value;
        }
        $first = $values[MetadataChoicePart::FirstSource->value] ?? null;
        $language = $values[MetadataChoicePart::Language->value] ?? null;
        $country = $values[MetadataChoicePart::CertificationCountry->value] ?? null;
        $original = $values[MetadataChoicePart::OriginalTitle->value] ?? null;
        $source = $first === null ? null : MetadataSource::tryFrom($first);
        if (($first !== null && $source === null)
            || ($language !== null && !$this->locales->isLanguage($language))
            || ($country !== null && !$this->locales->isCountry($country))
            || !in_array($original, [null, MetadataChoiceFields::YES, MetadataChoiceFields::NO], true)) {
            return Result::invalidArgumentFailure('Choose a value from the list.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new MetadataChoicePatch(
            $parts,
            $source,
            $language,
            $country,
            $values[MetadataChoicePart::EpisodeOrder->value] ?? null,
            $original === null ? null : $original === MetadataChoiceFields::YES,
        ), 'Choices read.', LogLevel::Debug);
    }

    /** @return list<int> */
    private static function titleIds(string $joined): array
    {
        return array_values(array_unique(Cast::toPositiveIntList(explode(',', $joined))));
    }

    /** @param Result<mixed> $result */
    private function error(Result $result): Response
    {
        return Response::html(InlineStatus::error(ReaderMessage::of($result)), $result->isInvalidArgumentFailure() ? 400 : 500);
    }

    private static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
