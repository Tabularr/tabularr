<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Utils\Cast;

/**
 * Which titles a provider lane's next round works. See {@see MetadataProviderLaneRunner}.
 *
 * A title is due until a round works it, again while the rounds leave it, and again when the
 * digest of what its anchor resolves from differs from the one it had when a round worked it.
 */
final class MetadataProviderLaneRounds
{
    /** @var array<int, true> */
    private array $scope = [];

    /** @var array<int, true> The titles no round has worked yet. */
    private array $fresh = [];

    /** @var array<int, true> The titles the last round that worked them left. */
    private array $left = [];

    /** @var array<int, string> Each worked title's digest when a round worked it, '' when it could not be read. */
    private array $digests = [];

    /** @param list<int> $titleIds */
    public function __construct(array $titleIds)
    {
        $this->add($titleIds);
    }

    /**
     * Adds titles to the lane's scope, and returns those it did not hold.
     *
     * @param list<int> $titleIds
     * @return list<int>
     */
    public function add(array $titleIds): array
    {
        $added = [];
        foreach ($titleIds as $titleId) {
            if (!isset($this->scope[$titleId])) {
                $this->scope[$titleId] = true;
                $this->fresh[$titleId] = true;
                $added[] = $titleId;
            }
        }

        return $added;
    }

    /** @return list<int> Every title no round has worked yet. */
    public function takeAll(): array
    {
        return array_keys($this->fresh);
    }

    /** @return list<int> Every title in the lane's scope. */
    public function titleIds(): array
    {
        return array_keys($this->scope);
    }

    /** Whether no round has worked the title, or the last round that worked it left it. */
    public function isOpen(int $titleId): bool
    {
        return !isset($this->digests[$titleId]) || isset($this->left[$titleId]);
    }

    /**
     * Notes a round's work.
     *
     * @param list<int> $titleIds The titles the round worked.
     * @param array<int, string> $digests Their digests as the round began.
     * @param list<int> $left The titles the round left for a later one.
     */
    public function worked(array $titleIds, array $digests, array $left): void
    {
        foreach ($titleIds as $titleId) {
            unset($this->fresh[$titleId], $this->left[$titleId]);
            $this->digests[$titleId] = $digests[$titleId] ?? '';
        }
        foreach ($left as $titleId) {
            $this->left[$titleId] = true;
        }
    }

    /**
     * The rounds' bookkeeping, which the lane saves when it ends its process to wait.
     *
     * @return array{scope: list<int>, fresh: list<int>, left: list<int>, digests: array<int, string>}
     */
    public function toSaved(): array
    {
        return [
            'scope' => array_keys($this->scope),
            'fresh' => array_keys($this->fresh),
            'left' => array_keys($this->left),
            'digests' => $this->digests,
        ];
    }

    /**
     * The rounds {@see toSaved()} saved. A title the saved scope does not hold is dropped from
     * every other part, so a damaged save can only make a title due again.
     *
     * @param array<array-key, mixed> $saved
     */
    public static function fromSaved(array $saved): self
    {
        $rounds = new self(Cast::toPositiveIntList($saved['scope'] ?? []));
        $rounds->fresh = [];
        foreach (Cast::toPositiveIntList($saved['fresh'] ?? []) as $titleId) {
            if (isset($rounds->scope[$titleId])) {
                $rounds->fresh[$titleId] = true;
            }
        }
        foreach (Cast::toPositiveIntList($saved['left'] ?? []) as $titleId) {
            if (isset($rounds->scope[$titleId])) {
                $rounds->left[$titleId] = true;
            }
        }
        foreach (is_array($saved['digests'] ?? null) ? $saved['digests'] : [] as $titleId => $digest) {
            $titleId = Cast::toInt($titleId);
            if (isset($rounds->scope[$titleId])) {
                $rounds->digests[$titleId] = Cast::toString($digest);
            }
        }
        // A title of the scope that no round worked and that is not fresh would never be due.
        foreach (array_keys($rounds->scope) as $titleId) {
            if (!isset($rounds->digests[$titleId])) {
                $rounds->fresh[$titleId] = true;
            }
        }

        return $rounds;
    }

    /**
     * The titles the next round works: those not worked yet, those left, and those whose
     * digest changed since a round worked them.
     *
     * @param array<int, string> $digests Each title's digest now. A title missing here keeps its standing.
     * @return list<int>
     */
    public function due(array $digests): array
    {
        $due = $this->fresh + $this->left;
        foreach ($digests as $titleId => $digest) {
            if (isset($this->digests[$titleId]) && $this->digests[$titleId] !== $digest) {
                $due[$titleId] = true;
            }
        }
        ksort($due);

        return array_keys($due);
    }
}
