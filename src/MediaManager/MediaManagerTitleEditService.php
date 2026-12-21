<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\TitleTagSatelliteMirror;
use App\Library\TitleTags\TitleTagInboundSync;
use App\MediaManager\Models\MediaManagerTitleEditConnection;
use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleEditTarget;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleSaveResult;
use App\MediaManager\Models\MediaManagerTitleState;
use App\MediaManager\Models\MediaManagerTitleTagChange;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * Opens and saves Edit Title for one title on one connection, and makes the rows here agree
 * with what the media manager answered.
 *
 * After a Save the media manager accepted, the order is the satellite columns, the tag
 * mirror, then the inbound pull scoped to the title and the connection, as
 * docs/MEDIA_MANAGER_TITLE_EDIT.md "Save" says. A refused or failed Save changes nothing here.
 */
final readonly class MediaManagerTitleEditService
{
    public function __construct(
        private MediaManagerTitleRepository     $titles,
        private MediaManagerSatelliteRepository $satellites,
        private MediaManagerTitleEditors        $editors,
        private TitleTagSatelliteMirror         $mirror,
        private TitleTagInboundSync             $inboundSync,
        private MediaWriteTransaction           $mediaWriteTransaction,
        private ResultHandler                   $resultHandler,
    ) {}

    /**
     * The connections that hold the title and whose type has an Edit Title, by name.
     *
     * @return Result<list<MediaManagerTitleEditConnection>>
     */
    public function connections(int $mediaTitleId): Result
    {
        if ($mediaTitleId < 1) {
            return Result::successWithArray([], NameMark::fromStars('No title, so no *Edit Title* connections.'), LogLevel::Debug);
        }
        $found = $this->titles->findEditConnections($mediaTitleId);
        if ($found->isFailure()) {
            return $found;
        }

        return Result::successWithArray(
            array_values(array_filter(
                $found->getValue(),
                fn(MediaManagerTitleEditConnection $connection): bool => $this->editors->forType($connection->type) !== null,
            )),
            sprintf(NameMark::fromStars('Listed the *Edit Title* connections of title %d.'), $mediaTitleId),
            LogLevel::Debug,
        );
    }

    /**
     * Whether the connection has stored auto tagging rules, so a Save can change the title's tags.
     *
     * @return Result<bool>
     */
    public function hasAutoTagRules(int $connectionId): Result
    {
        return $this->satellites->hasAutoTagRules($connectionId);
    }

    /**
     * The title's fields as the connection holds them now.
     *
     * @return Result<MediaManagerTitleForm>
     */
    public function form(int $mediaTitleId, int $connectionId): Result
    {
        $resolved = $this->resolve($mediaTitleId, $connectionId);
        if ($resolved->isFailure()) {
            return $resolved;
        }
        ['target' => $target, 'editor' => $editor] = $resolved->getValue();

        return $editor->form($target->ref());
    }

    /**
     * Writes the changed fields to the connection, then updates the rows here from its answer.
     *
     * A refusal of the values is a success whose result carries the field errors. A failure
     * means the title or connection does not qualify, or the media manager could not be reached.
     *
     * @return Result<MediaManagerTitleSaveResult>
     */
    public function save(int $mediaTitleId, int $connectionId, MediaManagerTitlePatch $patch): Result
    {
        $resolved = $this->resolve($mediaTitleId, $connectionId);
        if ($resolved->isFailure()) {
            return $resolved;
        }
        ['target' => $target, 'editor' => $editor] = $resolved->getValue();

        $saved = $editor->save($target->ref(), $patch);
        if ($saved->isFailure()) {
            return $saved;
        }
        $saved->log($this->resultHandler, __METHOD__);
        /** @var MediaManagerTitleEditOutcome $outcome */
        $outcome = $saved->getValue();
        $state = $outcome->state;
        if ($state === null) {
            return Result::successWithObject(
                new MediaManagerTitleSaveResult($mediaTitleId, $connectionId, $outcome, []),
                sprintf('%s did not store the Edit Title Save of title %d, and nothing here changed.', LogText::name($target->connectionName), $mediaTitleId),
                LogLevel::Debug,
            );
        }

        $this->updateLocal($target, $state);
        $changes = [
            ...$this->tagChanges($connectionId, $outcome->addedTags, true),
            ...$this->tagChanges($connectionId, $outcome->removedTags, false),
        ];

        return Result::successWithObject(
            new MediaManagerTitleSaveResult($mediaTitleId, $connectionId, $outcome, $changes),
            sprintf(
                'Updated title %d here after its Edit Title Save to %s, with %s.',
                $mediaTitleId,
                LogText::name($target->connectionName),
                CountFormatter::withNoun(count($changes), 'tag change', 'tag changes'),
            ),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The title's row on the connection and the connection type's editor.
     *
     * @return Result<array{target: MediaManagerTitleEditTarget, editor: MediaManagerTitleEditor}>
     */
    private function resolve(int $mediaTitleId, int $connectionId): Result
    {
        if ($mediaTitleId < 1 || $connectionId < 1) {
            return Result::invalidArgumentFailure('Choose a title and a connection.');
        }
        $found = $this->titles->findEditTarget($mediaTitleId, $connectionId);
        if ($found->isFailure()) {
            return $found;
        }
        $target = $found->getValue();
        if ($target === null) {
            return Result::invalidArgumentFailure('The connection is off or does not hold this title.');
        }
        $editor = $this->editors->forType($target->type);
        if ($editor === null) {
            return Result::invalidArgumentFailure(sprintf(NameMark::fromStars('%s has no *Edit Title*.'), LogText::name($target->connectionName)));
        }

        return Result::successWithArray(['target' => $target, 'editor' => $editor], NameMark::fromStars('Resolved the *Edit Title* target.'), LogLevel::Debug);
    }

    /**
     * Writes the answered state onto the satellite rows, then writes the tags the app answered and
     * records them as a read of the title there when they differ from the stored ones. Each step logs
     * its own failure and never fails the Save, because the media manager already stored it and the
     * next sync repairs the rows.
     */
    private function updateLocal(MediaManagerTitleEditTarget $target, MediaManagerTitleState $state): void
    {
        $now = DbClock::now();
        $updated = $this->mediaWriteTransaction->run(
            fn(): Result => $this->titles->updateEditedFields($target->connectionId, $target->remoteId, $state, $now),
        ) ?? Result::databaseFailure(NameMark::fromStars('The *Edit Title* satellite update transaction failed.'));
        $updated->log($this->resultHandler, __METHOD__);

        if ($state->tagIds === $target->tagIds) {
            return;
        }
        $tags = array_map(intval(...), $state->tagIds);
        $mirrored = $this->mediaWriteTransaction->run(
            fn(): Result => $this->mirror->writeMediaManagerTags($target->connectionId, [$target->remoteId => $tags]),
        ) ?? Result::databaseFailure(NameMark::fromStars('The *Edit Title* tag mirror transaction failed.'));
        $mirrored->log($this->resultHandler, __METHOD__);
        if ($mirrored->isFailure()) {
            return;
        }

        // Edit Title shows the tags and does not change them, so a tag the answer added or took
        // off is the app's own Auto Tagging rule at work: the answer is a read of the title there.
        $this->inboundSync->readTags([$target->mediaTitleId], null, [$target->connectionId], true)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Each changed tag with the stored rules that explain it. Any rule holding the tag adds
     * it, and only a rule that removes tags automatically takes it off.
     *
     * @param list<MediaManagerTitleFieldOption> $tags
     * @return list<MediaManagerTitleTagChange>
     */
    private function tagChanges(int $connectionId, array $tags, bool $added): array
    {
        $changes = [];
        foreach ($tags as $tag) {
            $rules = $this->satellites->autoTagRuleNames($connectionId, $tag->value, !$added)
                ->log($this->resultHandler, __METHOD__);
            $changes[] = new MediaManagerTitleTagChange($tag, $added, $rules->isSuccess() ? $rules->getValue() : []);
        }

        return $changes;
    }
}
