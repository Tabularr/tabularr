<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Core\Utils\NameMark;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\TitleRemovalPlan;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\AppVersion;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerTitleRemover;
use App\MediaManager\Models\MediaManagerTitleRemoval;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/**
 * Removes one title from the Sonarr/Radarr/Lidarr instance that owns it, so the *arr stops
 * treating it as something it should be holding. With the import-list exclusion, it also
 * stops re-adding it.
 *
 * Used by {@see \App\Tasks\User\Manage\DeleteTitle} in two steps. {@see plan()} resolves the
 * title before any file moves, so a title that cannot be resolved stops the delete with every
 * file in place. {@see remove()} sends the removal once every file of the title is in the
 * trash, so a file that cannot leave never leaves its title removed with that file on disk.
 *
 * Lidarr is album-scoped here, never artist-scoped. Its artist endpoint owns the path,
 * but DELETE /artist/{id} would remove every album by that artist. The verified album
 * endpoint is the only deletion this class permits for music.
 *
 * A plan is one of three things, and the caller must tell them apart. Success carries the
 * removal to send. A no-op means there is nothing to remove, because the title was never
 * synced or the path or entity is unsupported, and the file work still proceeds. A failure
 * means the title cannot be resolved, so nothing may move.
 */
class ServarrTitleRemovalProcessor implements MediaManagerTitleRemover
{
    public function __construct(
        private readonly LoggerInterface         $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrContextProcessor $servarrContextProcessor,
        private readonly ServarrItemClient       $servarrItemClient,
        private readonly LidarrAlbumClient       $lidarrAlbumClient,
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly ServarrTitleHolder      $servarrTitleHolder,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr', 'lidarr'];
    }

    /**
     * Resolves which item of which connection removing this title deletes, and sends nothing.
     *
     * @param string $titlePath The title's folder path, the natural key `media_titles` is
     *                          keyed by and what the connection is resolved from.
     * @param bool $addExclusion Forwarded to the *arr DELETE as its list-exclusion flag.
     * @return Result<TitleRemovalPlan>
     */
    public function plan(string $titlePath, bool $addExclusion): Result
    {
        $context = $this->servarrContextProcessor->create($titlePath);
        if ($context === null) {
            return Result::noOp(
                'No Sonarr/Radarr/Lidarr connection covers "' . LogText::path($titlePath) . '". Nothing to remove.',
            );
        }

        // Scoped to this connection. Servarr ids are per-instance, and the context was
        // resolved from the path. An id synced under a different connection would be a
        // valid id here pointing at somebody else's title, and the removal deletes. A
        // config-only context has no safe satellite row to select, so it is a no-op rather
        // than an unscoped guess.
        $connectionId = $context->getDbId();
        if ($connectionId === null || $connectionId < 1) {
            return Result::noOp(
                ConnectionTypeCatalog::label($context->getType())
                . ' has no synchronized connection identity for "' . LogText::path($titlePath)
                . '". Unscoped title removal is refused.',
            );
        }

        $titleResult = $this->mediaManagerSatelliteRepository->findTitleByPath($titlePath, $connectionId);
        $this->resultHandler->log($titleResult, __METHOD__);
        if ($titleResult->isFailure()) {
            return $titleResult;
        }

        $title = $titleResult->getValue();
        if ($context->isLidarr() && $title === null) {
            return Result::noOp(sprintf(
                'Lidarr is artist-level at "%s", not album-level. Artist removal is refused because it would remove and exclude every album by that artist.',
                LogText::path($titlePath),
            ));
        }

        if ($title === null || $title['servarr_title_id'] < 1) {
            return Result::noOp(
                '"' . LogText::path($titlePath) . '" was never synced to ' . ConnectionTypeCatalog::label($context->getType()) . '. Nothing to remove.',
            );
        }

        if ($title['connection_id'] !== $connectionId) {
            return Result::runtimeFailure('Title removal was refused because its remote ID belongs to a different connection.', LogLevel::Warning);
        }

        $refusal = $context->isLidarr() ? null : $this->refusalUnlessHeldHere($context, $title['servarr_title_id'], $titlePath);
        if ($refusal !== null) {
            return $refusal;
        }

        // Lidarr proves an exclusion by the album's foreign id, so an album without one is
        // refused here, while every file is still in place.
        $foreignAlbumId = trim((string) ($title['foreign_album_id'] ?? ''));
        if ($context->isLidarr() && $addExclusion && $foreignAlbumId === '') {
            return Result::runtimeFailure(
                'Lidarr album ID ' . $title['servarr_title_id']
                . ' has no foreignAlbumId, so an album-level list exclusion cannot be verified.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $refusal = $context->isLidarr() ? $this->refusalUnlessSameAlbum($context, $title['servarr_title_id'], $foreignAlbumId) : null;
        if ($refusal !== null) {
            return $refusal;
        }

        return Result::successWithObject(
            new TitleRemovalPlan(
                $titlePath,
                $context,
                $title['servarr_title_id'],
                $foreignAlbumId === '' ? null : $foreignAlbumId,
                $addExclusion,
            ),
            'Resolved ' . ConnectionTypeCatalog::label($context->getType()) . ' ID ' . $title['servarr_title_id'] . ' for "' . LogText::path($titlePath) . '".',
            LogLevel::Debug,
        );
    }

    /**
     * Null when the service holds the item at this title's folder, once any folder the title
     * owes it is sent, or else the plan's answer.
     *
     * A no-op keeps the item in the service, because it holds the item at another folder or
     * no longer holds it. A read that goes unanswered is a failure, so no file moves.
     *
     * @return Result<never>|null
     */
    private function refusalUnlessHeldHere(ServarrContext $context, int $itemId, string $titlePath): ?Result
    {
        // The plan's caller logs the answer, so the read is not logged here as well.
        $read = $this->servarrItemClient->findItem($context, $itemId);
        if ($read->isFailureOrNoOp()) {
            return $read->getStatus() === ResultStatus::NoOp
                ? Result::noOp($read->getMessage() . ' Nothing to remove.')->withCategory(LogCategory::forClass(self::class))
                : Result::dependencyFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $settled = $this->servarrTitleHolder->settle($context, $read->getValue(), $titlePath);
        if ($settled->isFailure()) {
            return $settled;
        }
        $held = $this->servarrTitleHolder->holdsAt($context, $settled->getValue(), $titlePath)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return $held;
        }
        if ($held->getValue()) {
            return null;
        }
        $name = ConnectionTypeCatalog::label($context->getType());

        return Result::noOp(
            ServarrTitleHolder::elsewhere($context, $settled->getValue(), $titlePath) . ' It stays in ' . LogText::name($name) . '.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Null when Lidarr answers the album id with the MusicBrainz id the row was read with, or
     * else the plan's answer.
     *
     * An album has no folder of its own to be told by, and a Lidarr whose database was restored
     * or rebuilt gives its ids to other albums, so the id alone says nothing. A no-op means
     * Lidarr no longer holds the album. Another album under the id, a row with no MusicBrainz
     * id, and a read that goes unanswered are failures, so no file moves.
     *
     * @return Result<never>|null
     */
    private function refusalUnlessSameAlbum(ServarrContext $context, int $albumId, string $foreignAlbumId): ?Result
    {
        if ($foreignAlbumId === '') {
            return Result::runtimeFailure(sprintf(
                NameMark::fromStars('%s holds no MusicBrainz ID for Lidarr album %d, so it cannot tell which album Lidarr means by that ID, and nothing was removed. Run *Scan & Update* to read Lidarr again.'),
                AppVersion::NAME,
                $albumId,
            ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        // The plan's caller logs the answer, so the read is not logged here as well.
        $read = $this->lidarrAlbumClient->findAlbum($context, $albumId);
        if ($read->isFailureOrNoOp()) {
            return $read->getStatus() === ResultStatus::NoOp
                ? Result::noOp($read->getMessage() . ' Nothing to remove.')->withCategory(LogCategory::forClass(self::class))
                : Result::dependencyFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if (strtolower(trim(Cast::toString($read->getValue()['foreignAlbumId'] ?? ''))) === strtolower($foreignAlbumId)) {
            return null;
        }

        return Result::runtimeFailure(sprintf(
            NameMark::fromStars('Lidarr holds another album under ID %d than the one %s read there, so nothing was removed and the files stay in place. Run *Scan & Update* to read Lidarr again.'),
            $albumId,
            AppVersion::NAME,
        ), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sends one planned removal.
     *
     * A failure means the media manager still holds the title. A success carries true when
     * every part the plan asked for holds, and false when the title is gone but the
     * exclusion it asked for could not be verified.
     *
     * @return Result<bool>
     */
    public function remove(MediaManagerTitleRemoval $plan): Result
    {
        if (!$plan instanceof TitleRemovalPlan) {
            return Result::invalidArgumentFailure(LogText::name($plan->serviceName()) . ' planned the removal of "' . LogText::path($plan->titlePath()) . '", not Sonarr, Radarr, or Lidarr.', LogLevel::Error);
        }
        $context = $plan->context;
        if ($context->isLidarr()) {
            $removed = $this->lidarrAlbumClient->deleteAlbum(
                $context,
                $plan->itemId,
                $plan->foreignAlbumId,
                $plan->addExclusion,
            );
            $this->resultHandler->log($removed, __METHOD__);
            if ($removed->isFailure()) {
                return Result::runtimeFailure($removed->getMessage());
            }
            if (!$removed->getValue()) {
                // Logged at error just above, so the caller's copy stays out of the Events page.
                return Result::successWithBool(false, $removed->getMessage(), LogLevel::Verbose);
            }

            $note = 'Removed the album from Lidarr'
                . ($plan->addExclusion ? ' and verified its album-level import-list exclusion' : '')
                . '.';
            $this->logger->info($note . ' (' . LogText::path($plan->titlePath) . ')', LogCategory::forClass(self::class));

            return Result::successWithBool(true, $note, LogLevel::Verbose);
        }

        $deleted = $this->servarrItemClient->deleteItem(
            $context,
            $plan->itemId,
            addExclusion: $plan->addExclusion,
            deleteFiles: false,
        );

        if (!$deleted) {
            return Result::runtimeFailure(sprintf(
                'Could not remove %s ID %d from %s.',
                LogText::name($context->getMeta()->entityLabel),
                $plan->itemId,
                LogText::name($plan->serviceName()),
            ));
        }

        $note = sprintf(
            'Removed the %s from %s%s.',
            $context->getMeta()->entityLabel,
            $plan->serviceName(),
            $plan->addExclusion ? ' and excluded it from import lists' : '',
        );
        $this->logger->info($note . ' (' . LogText::path($plan->titlePath) . ')', LogCategory::forClass(self::class));

        return Result::successWithBool(true, $note, LogLevel::Verbose);
    }
}
