<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\ConnectionFailure;
use App\Core\Models\Result;
use App\Library\TitleTags\Remote\RemoteTagApplyOutcome;
use App\Library\TitleTags\Remote\RemoteTagConnection;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagIdentity;
use App\Library\TitleTags\Remote\RemoteTagItemState;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\Remote\RemoteTagSnapshot;
use Override;

/**
 * A {@see RemoteTagGateway} that records what it was asked to do and answers as
 * instructed.
 *
 * `refuseTitleIds` names the titles the remote rejects, and `refuseOnConnectionIds`
 * the connections it rejects everything on. The gateway then answers the way a real one
 * does when part of a chunk lands: a successful `Result` carrying the accepted titles
 * alongside the refusal. `reportTagsByTitle` names the titles whose post-write tags it answers,
 * and a title whose answered tags contradict the operation is reported as reverted.
 */
final class RecordingRemoteTagGateway implements RemoteTagGateway
{
    /** @var list<array{operation: string, tag: string, title_ids: list<int>, connection_id: int}> */
    public array $applied = [];

    /** @var list<int> */
    public array $refuseTitleIds = [];

    /**
     * Connections the remote refuses every item on, for a two-instance mapping.
     *
     * @var list<int>
     */
    public array $refuseOnConnectionIds = [];

    /**
     * The tag keys the remote answers for a title after a write, the way a Servarr editor does.
     *
     * @var array<int, list<string>>
     */
    public array $reportTagsByTitle = [];

    /**
     * The copies the remote holds at another folder, with the reason, the way the Servarr
     * gateway leaves them out of a request.
     *
     * @var array<int, string>
     */
    public array $heldElsewhere = [];

    public bool $failEnsure = false;

    /**
     * The tags each item holds, by remote item id, for a double that answers every write with
     * the item's tags after it, as a Servarr editor does. Null answers only what
     * {@see $reportTagsByTitle} names.
     *
     * @var array<array-key, list<string>>|null
     */
    public ?array $holdsByItem = null;

    /**
     * Whether the answer to a write tells what each item holds. A gateway that answers no state,
     * as Plex's does, is read back from {@see $readBackHolds}.
     */
    public bool $confirms = true;

    /**
     * What a read-back answers, by remote item id, and null for a read-back that fails.
     *
     * @var array<array-key, bool>|null
     */
    public ?array $readBackHolds = [];

    /**
     * The tags a read-back of several gets no answer for, as when Plex fails one label query.
     *
     * @var list<string>
     */
    public array $unansweredTags = [];

    /**
     * Runs after a tag of {@see readBackTags()} was read and before its answer is handed on, for a
     * change a person makes at that moment.
     *
     * @var (\Closure(string): void)|null
     */
    public ?\Closure $whileReading = null;

    /** @var list<list<string>> the item ids of every read-back */
    public array $readBacks = [];

    /**
     * The key each label resolves to when a caller names a tag by label alone, the way a
     * Servarr app finds or creates it. A label with no entry resolves to itself. A label of
     * digits alone becomes an integer key, as PHP makes every such array key.
     *
     * @var array<int|string, string>
     */
    public array $keysByLabel = [];

    /**
     * The name the app answers for a tag id, the way a Servarr app answers after another
     * instance took its address. An id with no entry answers the label it was asked for.
     *
     * @var array<int|string, string>
     */
    public array $labelsByKey = [];

    /**
     * Every `ensureRemoteTag` call as `[key, label]`.
     *
     * @var list<array{0: string, 1: string}>
     */
    public array $ensured = [];

    /**
     * Connections whose writes fail outright, the way an unreachable app answers.
     *
     * @var list<int>
     */
    public array $failApplyOnConnectionIds = [];

    /** Whether a send that fails met no answer, rather than an error the connection answered with. */
    public bool $applyMeetsNoAnswer = false;

    /** Answers a failed snapshot, the way an unreachable connection does. */
    public bool $failSnapshot = false;

    /**
     * Connections whose snapshot fails, for one unreachable instance beside a working one.
     *
     * @var list<int>
     */
    public array $failSnapshotOnConnectionIds = [];

    /** The kind a failed snapshot carries, as a client's failed request does, or null for none. */
    public ?ConnectionFailure $snapshotFailure = null;

    /**
     * A snapshot per connection id, for two instances whose tag ids collide. A connection
     * with no entry reads the constructor's snapshot.
     *
     * @var array<int, RemoteTagSnapshot>
     */
    public array $snapshotsByConnection = [];

    /**
     * The connection id of each snapshot read.
     *
     * @var list<int>
     */
    public array $reads = [];

    /**
     * Every `apply` and `readSnapshot` in call order, for a caller asserting the order
     * its steps run in.
     *
     * @var list<string>
     */
    public array $calls = [];

    private RemoteTagSnapshot $snapshot;

    /** @param list<string> $servedTypes */
    public function __construct(?RemoteTagSnapshot $snapshot = null, private readonly array $servedTypes = ['radarr', 'sonarr', 'lidarr', 'plex'])
    {
        $this->snapshot = $snapshot ?? new RemoteTagSnapshot([], [], false);
    }

    #[Override]
    public function types(): array
    {
        return $this->servedTypes;
    }

    #[Override]
    public function membershipComesFromLibrarySync(): bool
    {
        return false;
    }

    /** @return Result<RemoteTagIdentity> */
    #[Override]
    public function ensureRemoteTag(RemoteTagConnection $target, string $remoteKey, string $remoteLabel): Result
    {
        $this->ensured[] = [$remoteKey, $remoteLabel];
        if ($this->failEnsure) {
            return Result::commandFailure('The remote refused to resolve the tag.');
        }
        if ($remoteKey === '') {
            return Result::successWithObject(new RemoteTagIdentity($this->keysByLabel[$remoteLabel] ?? $remoteLabel, $remoteLabel));
        }

        return Result::successWithObject(new RemoteTagIdentity($remoteKey, $this->labelsByKey[$remoteKey] ?? ($remoteLabel !== '' ? $remoteLabel : $remoteKey)));
    }

    /**
     * @param list<\App\Library\TitleTags\Remote\RemoteTagItem> $items
     * @return Result<RemoteTagApplyOutcome>
     */
    #[Override]
    public function apply(
        RemoteTagConnection $target,
        RemoteTagIdentity $tag,
        array $items,
        RemoteTagOperation $operation,
    ): Result {
        if (in_array($target->connectionId, $this->failApplyOnConnectionIds, true)) {
            $this->calls[] = 'apply';

            return $this->applyMeetsNoAnswer
                ? Result::commandFailure($target->name . ' could not be reached.')->withFailureReason(\App\Connections\Registry\ConnectionFailure::NoAnswer)
                : Result::commandFailure($target->name . ' could not be reached.');
        }
        $accepted = [];
        $reported = [];
        $reverted = [];
        $refused = 0;
        $refuseAll = in_array($target->connectionId, $this->refuseOnConnectionIds, true);
        $copies = [];
        foreach ($items as $item) {
            if (isset($this->heldElsewhere[$item->mediaTitleId])) {
                $copies[$item->mediaTitleId] = $this->heldElsewhere[$item->mediaTitleId];
                continue;
            }
            if ($refuseAll || in_array($item->mediaTitleId, $this->refuseTitleIds, true)) {
                $refused++;
                continue;
            }
            $accepted[] = $item->mediaTitleId;
            if ($this->holdsByItem !== null && !isset($this->reportTagsByTitle[$item->mediaTitleId])) {
                $held = array_values(array_diff($this->holdsByItem[$item->remoteId] ?? [], [$tag->key]));
                $this->holdsByItem[$item->remoteId] = $operation === RemoteTagOperation::Add ? [...$held, $tag->key] : $held;
                $reported[] = new RemoteTagItemState($item->mediaTitleId, $item->remoteId, $this->holdsByItem[$item->remoteId]);
                continue;
            }
            if (isset($this->reportTagsByTitle[$item->mediaTitleId])) {
                $state = new RemoteTagItemState($item->mediaTitleId, $item->remoteId, $this->reportTagsByTitle[$item->mediaTitleId]);
                $reported[] = $state;
                if ($state->carries($tag->key) !== ($operation === RemoteTagOperation::Add)) {
                    $reverted[] = $item->mediaTitleId;
                }
            }
        }

        $this->calls[] = 'apply';
        $this->applied[] = [
            'operation' => $operation->value,
            'tag' => $tag->key,
            'title_ids' => $accepted,
            'connection_id' => $target->connectionId,
        ];

        return Result::successWithObject(new RemoteTagApplyOutcome(
            $accepted,
            $refused === 0 ? null : $refused . ' item(s) were refused.',
            $reported,
            $reverted,
            $copies,
        ));
    }

    /** @return Result<RemoteTagSnapshot> */
    #[Override]
    public function readSnapshot(RemoteTagConnection $target): Result
    {
        $this->calls[] = 'readSnapshot';
        $this->reads[] = $target->connectionId;
        if ($this->failSnapshot || in_array($target->connectionId, $this->failSnapshotOnConnectionIds, true)) {
            $failed = Result::commandFailure('The remote could not be read.');

            if ($this->snapshotFailure !== null) {
                $failed = $failed->withFailureReason($this->snapshotFailure);
            }

            return $failed;
        }

        return Result::successWithObject($this->snapshotsByConnection[$target->connectionId] ?? $this->snapshot);
    }

    #[Override]
    public function confirmsWrites(): bool
    {
        return $this->confirms;
    }

    /**
     * @param list<\App\Library\TitleTags\Remote\RemoteTagItem> $items
     * @return Result<array<array-key, bool>>
     */
    #[Override]
    public function readBack(RemoteTagConnection $target, RemoteTagIdentity $tag, array $items): Result
    {
        $this->readBacks[] = array_map(static fn(\App\Library\TitleTags\Remote\RemoteTagItem $item): string => $item->remoteId, $items);
        if ($this->readBackHolds === null) {
            return Result::runtimeFailure('The read-back did not answer.');
        }
        $out = [];
        foreach ($items as $item) {
            if (array_key_exists($item->remoteId, $this->readBackHolds)) {
                $out[$item->remoteId] = $this->readBackHolds[$item->remoteId];
            }
        }

        return Result::successWithArray($out);
    }

    /**
     * Each tag read back by {@see readBack()} and handed on as one answer, as Plex's gateway does,
     * so every tag's read is recorded and a read-back that fails fails them all.
     *
     * @param list<RemoteTagIdentity> $tags
     * @param list<\App\Library\TitleTags\Remote\RemoteTagItem> $items
     * @param callable(array<array-key, array<array-key, bool>>): Result<mixed> $onAnswer
     * @return Result<null>
     */
    #[Override]
    public function readBackTags(RemoteTagConnection $target, array $tags, array $items, callable $onAnswer): Result
    {
        foreach ($tags as $tag) {
            $read = $this->readBack($target, $tag, $items);
            if ($read->isFailure()) {
                return $read;
            }
            if ($this->whileReading !== null) {
                ($this->whileReading)($tag->key);
            }
            $taken = $onAnswer(in_array($tag->key, $this->unansweredTags, true) ? [] : [$tag->key => $read->getValue()]);
            if ($taken->isFailure()) {
                return $taken;
            }
        }

        return Result::success();
    }
}
