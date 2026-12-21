<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\UnicodeLower;
use App\Library\Extensions\ExtensionGroups;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\Models\TitleTagRulePreview;
use App\Library\TitleTags\State\TitleTagChange;
use App\Library\TitleTags\State\TitleTagChangeOutcome;
use App\Library\TitleTags\State\TitleTagChanges;
use App\Library\TitleTags\State\TitleTagSource;
use App\MediaTable\Fields\TrackPosition;
use App\MediaTable\Presets\FilterValueCheck;

/** Validates, previews, queues, and reconciles Auto Tagging rules. */
final class TitleTagRuleService implements ChangedTitleTagQueue
{
    /** @var list<string> */
    public const array ASSIGNMENT_MODES = ['add_only', 'maintain'];

    /** @var list<string> */
    public const array FILE_MATCH_MODES = ['any_file', 'every_file', 'no_file'];

    public function __construct(
        private readonly TitleTagRuleRepository $ruleRepository,
        private readonly TitleTagRepository $tagRepository,
        private readonly TitleTagRuleMatcher $matcher,
        private readonly MediaWriteTransaction $mediaWriteTransaction,
        private readonly TitleTagChanges $changes,
        private readonly ExtensionGroups $extensionGroups,
    ) {}

    /**
     * The checks of a save that need no tag, so a caller can make a tag only for a rule that
     * will save.
     *
     * @param array<int|string, mixed> $conditions
     * @return Result<bool>
     */
    public static function checkFields(string $name, string $assignmentMode, string $fileMatchMode, array $conditions): Result
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            return Result::invalidArgumentFailure('Rule name is required and must be 120 characters or fewer.');
        }
        if (!in_array($assignmentMode, self::ASSIGNMENT_MODES, true)) {
            return Result::invalidArgumentFailure('Choose add-only or maintain assignment behavior.');
        }
        if (!in_array($fileMatchMode, self::FILE_MATCH_MODES, true)) {
            return Result::invalidArgumentFailure('Choose any-file, every-file, or no-file matching.');
        }
        if (self::normalizeConditions($conditions) === []) {
            return Result::invalidArgumentFailure('Add at least one valid rule condition.');
        }

        return Result::successWithBool(true, 'The rule fields are usable.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @param list<int> $tagIds
     * @return Result<bool>
     */
    private function checkNameAndCycle(?int $id, string $name, array $conditions, array $tagIds): Result
    {
        $holder = $this->ruleRepository->nameHolder(self::normalizedName($name), $id);
        if ($holder->isFailure()) {
            return $holder;
        }
        if ($holder->getValue() !== '') {
            return Result::invalidArgumentFailure(sprintf('A rule named %s is here already. Choose another name.', $holder->getValue()));
        }
        $cycle = $this->validateNoTagDependencyCycle($id, $conditions, $tagIds);
        if ($cycle->isFailure()) {
            return $cycle;
        }

        return Result::successWithBool(true, 'The rule can save.', LogLevel::Debug);
    }

    /** The form of a rule name that two rules may not share: its case and runs of space folded. */
    public static function normalizedName(string $name): string
    {
        return UnicodeLower::lower(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    /**
     * Saving is bounded. It writes the definition and queues a reconcile marker, and never
     * walks the title catalog in the web request.
     *
     * `$addTag` makes or brings back one more output tag, such as a starter's, inside the same
     * transaction as the rule, so a save that is refused or fails changes no tag. A new rule
     * starts with `$description`, such as a starter's, and an edit keeps the rule's own.
     * `$fileExtensions` names the files the rule looks at, as {@see TitleTagFileScope} reads it,
     * and a group the install does not have or a word that is no extension refuses the save.
     *
     * @param array<int|string, mixed> $conditions
     * @param list<int> $tagIds
     * @param (\Closure(): Result<TitleTag>)|null $addTag
     * @return Result<TitleTagRule>
     */
    public function save(
        ?int $id,
        string $name,
        bool $enabled,
        string $assignmentMode,
        string $fileMatchMode,
        string $fileExtensions,
        array $conditions,
        array $tagIds,
        ?\Closure $addTag = null,
        string $description = '',
    ): Result {
        $name = trim($name);
        $checked = self::checkFields($name, $assignmentMode, $fileMatchMode, $conditions);
        if ($checked->isFailure()) {
            return $checked;
        }
        $scopeProblem = TitleTagFileScope::problem($fileExtensions, $this->extensionGroups->getMergedGroups());
        if ($scopeProblem !== null) {
            return Result::invalidArgumentFailure($scopeProblem);
        }
        $fileExtensions = TitleTagFileScope::normalize($fileExtensions);
        $normalizedConditions = self::normalizeConditions($conditions);
        $outputTagIds = self::positiveIds($tagIds);
        if ($outputTagIds === [] && $addTag === null) {
            return Result::invalidArgumentFailure('Choose at least one output tag.');
        }
        $free = $this->checkNameAndCycle($id, $name, $normalizedConditions, $outputTagIds);
        if ($free->isFailure()) {
            return $free;
        }
        $existingRule = null;
        if ($id !== null) {
            $existing = $this->ruleRepository->findById($id);
            if ($existing->isFailure()) {
                return $existing;
            }
            $existingRule = $existing->getValue();
        }

        $outcome = $this->mediaWriteTransaction->run(function () use (
            $id,
            $name,
            $enabled,
            $assignmentMode,
            $fileMatchMode,
            $fileExtensions,
            $normalizedConditions,
            $outputTagIds,
            $existingRule,
            $addTag,
            $description,
        ): Result {
            if ($addTag !== null) {
                $added = $addTag();
                if ($added->isFailure()) {
                    return $added;
                }
                $outputTagIds = array_values(array_unique([...$outputTagIds, $added->getValue()->id]));
            }
            $saved = $this->ruleRepository->saveRow(
                $id,
                $name,
                self::normalizedName($name),
                $enabled,
                $assignmentMode,
                $fileMatchMode,
                $fileExtensions,
                $normalizedConditions,
                $existingRule->description ?? $description,
            );
            if ($saved->isFailure()) {
                return $saved;
            }

            // A tag the rule no longer gives stays on the titles it gave it to, as it does when the
            // rule is deleted, and keeps the rule as its last change.
            $outputs = $this->ruleRepository->replaceOutputTags($saved->getValue(), $outputTagIds);
            if ($outputs->isFailure()) {
                return $outputs;
            }
            if ($enabled) {
                $queued = $this->ruleRepository->queueFullReconcile($saved->getValue());
                if ($queued->isFailure()) {
                    return $queued;
                }
            }

            return $this->ruleRepository->findById($saved->getValue());
        });
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The title tag rule transaction could not be completed.');
        }
        if ($outcome->isFailure()) {
            return $outcome;
        }
        if (!$outcome->getValue() instanceof TitleTagRule) {
            return Result::databaseFailure('The saved title tag rule could not be reloaded.')->withFailureReason(MessageAudience::Reader);
        }

        return Result::successWithObject(
            $outcome->getValue(),
            $enabled ? 'Title tag rule saved and reconciliation queued.' : 'Title tag rule saved.',
        );
    }

    /**
     * The rule with this id, or null when it is gone, which the rule's preview dialog is named after.
     *
     * @return Result<TitleTagRule|null>
     */
    public function find(int $ruleId): Result
    {
        return $this->ruleRepository->findById($ruleId);
    }

    /**
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRulePreview>
     */
    public function preview(int $ruleId, array $scopeTitleIds = []): Result
    {
        $rule = $this->ruleRepository->findById($ruleId);
        if ($rule->isFailure()) {
            return $rule;
        }
        if ($rule->getValue() === null) {
            return Result::invalidArgumentFailure('The title tag rule no longer exists.');
        }

        return $this->previewRule($rule->getValue(), $scopeTitleIds);
    }

    /**
     * Previews an unsaved rule through the matcher and result assembly a persisted rule uses,
     * without writing a definition or a queue item. A condition with no value yet is left out,
     * because somebody is still building it. File extensions that cannot be saved refuse the
     * preview with the reason the save would give.
     *
     * @param array<int|string, mixed> $conditions
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRulePreview>
     */
    public function previewConditions(
        array $conditions,
        string $fileMatchMode,
        array $scopeTitleIds = [],
        string $fileExtensions = TitleTagFileScope::EVERY_FILE,
    ): Result {
        if (!in_array($fileMatchMode, self::FILE_MATCH_MODES, true)) {
            return Result::invalidArgumentFailure('Choose any-file, every-file, or no-file matching.');
        }
        $scopeProblem = TitleTagFileScope::problem($fileExtensions, $this->extensionGroups->getMergedGroups());
        if ($scopeProblem !== null) {
            return Result::invalidArgumentFailure($scopeProblem);
        }

        $normalizedConditions = self::normalizeConditions(array_map(
            static fn(mixed $condition): mixed => is_array($condition) && FilterValueCheck::isUnfinished($condition) ? ['connector' => $condition['connector'] ?? 'and'] : $condition,
            $conditions,
        ));
        if ($normalizedConditions === []) {
            return Result::invalidArgumentFailure('Add at least one valid rule condition.');
        }

        return $this->previewRule(new TitleTagRule(
            id: 0,
            name: 'Unsaved rule',
            enabled: true,
            assignmentMode: 'add_only',
            fileMatchMode: $fileMatchMode,
            conditions: $normalizedConditions,
            tagIds: [],
            lastRunStatus: null,
            lastRunMessage: null,
            lastMatchCount: 0,
            lastUnknownCount: 0,
            lastAddedCount: 0,
            lastRemovedCount: 0,
            lastReconciledAt: null,
            createdAt: '',
            updatedAt: '',
            fileExtensions: TitleTagFileScope::normalize($fileExtensions),
        ), $scopeTitleIds);
    }

    /**
     * `$recordStats` false leaves the rule's last run as it was, for a run over a scan's few
     * titles, whose counts would read as the whole library's.
     *
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRulePreview>
     */
    public function run(int $ruleId, array $scopeTitleIds = [], bool $recordStats = true): Result
    {
        $ruleResult = $this->ruleRepository->findById($ruleId);
        if ($ruleResult->isFailure()) {
            return $ruleResult;
        }
        $rule = $ruleResult->getValue();
        if ($rule === null) {
            return Result::invalidArgumentFailure('The title tag rule no longer exists.');
        }
        if (!$rule->enabled) {
            return Result::invalidArgumentFailure('Enable the title tag rule before running it.');
        }

        $preview = $this->previewRule($rule, $scopeTitleIds);
        if ($preview->isFailure() && !$recordStats) {
            return $preview;
        }
        if ($preview->isFailure()) {
            $stats = $this->ruleRepository->updateRunStats(
                $ruleId,
                'failed',
                ReaderMessage::of($preview),
                0,
                0,
                0,
                0,
            );
            if ($stats->isFailure()) {
                return Result::databaseFailure('Rule evaluation and status recording failed.')
                    ->withCause($preview)
                    ->withCause($stats);
            }
            return $preview;
        }

        $outcome = $this->mediaWriteTransaction->run(function () use ($rule, $preview, $recordStats): Result {
            $delta = $this->reconcile(
                $rule,
                $preview->getValue()->matchingTitleIds,
                $preview->getValue()->assignmentTitleIdsToRemove,
            );
            if ($delta->isFailure()) {
                return $delta;
            }

            $stats = !$recordStats ? $delta : $this->ruleRepository->updateRunStats(
                $rule->id,
                'completed',
                ReaderMessage::of($delta),
                count($preview->getValue()->matchingTitleIds),
                count($preview->getValue()->unknownTitleIds),
                $delta->getValue()['added'],
                $delta->getValue()['removed'],
            );
            if ($stats->isFailure()) {
                return $stats;
            }

            return Result::successWithObject(
                $preview->getValue(),
                ReaderMessage::of($delta),
                $delta->getValue()['added'] === 0 && $delta->getValue()['removed'] === 0 ? LogLevel::Debug : LogLevel::Info,
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title tag rule reconcile transaction could not be completed.');
    }

    /**
     * @param list<int> $mediaTitleIds
     * @return Result<array{rules: int, titles: int, title_ids: list<int>}>
     */
    public function queueChangedTitles(array $mediaTitleIds): Result
    {
        $titleIds = self::positiveIds($mediaTitleIds);
        if ($titleIds === []) {
            return Result::successWithArray(
                ['rules' => 0, 'titles' => 0, 'title_ids' => []],
                'No changed titles.',
                LogLevel::Debug,
            );
        }
        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }

        $queuedRules = 0;
        foreach ($rules->getValue() as $rule) {
            if (!$rule->enabled) {
                continue;
            }
            $queued = $this->ruleRepository->queueTitles($rule->id, $titleIds);
            if ($queued->isFailure()) {
                return $queued;
            }
            $queuedRules++;
        }

        return Result::successWithArray(
            ['rules' => $queuedRules, 'titles' => count($titleIds), 'title_ids' => $titleIds],
            sprintf('Queued %s for %s.', CountFormatter::withNoun(count($titleIds), 'changed title', 'changed titles'), CountFormatter::withNoun($queuedRules, 'rule', 'rules')),
            $queuedRules === 0 ? LogLevel::Debug : LogLevel::Verbose,
        );
    }

    /**
     * Runs every enabled rule over the titles a scan changed and clears their queued rows, so a
     * title a scan finds carries its rule tags when the scan ends.
     *
     * A rule whose conditions cannot be read keeps its queued rows for Sync Title Tags, which
     * names it. The tags reach the apps at the next Sync Title Tags, because a scan sends nothing.
     *
     * @param list<int> $mediaTitleIds
     * @return Result<array{rules: int, assignments: int, failures: list<string>}>
     */
    public function applyToChangedTitles(array $mediaTitleIds): Result
    {
        $titleIds = self::positiveIds($mediaTitleIds);
        if ($titleIds === []) {
            return Result::successWithArray(['rules' => 0, 'assignments' => 0, 'failures' => []], 'No changed titles to tag.', LogLevel::Debug);
        }
        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }

        $ruleCount = 0;
        $assignments = 0;
        $failures = [];
        foreach ($rules->getValue() as $rule) {
            if (!$rule->enabled) {
                continue;
            }
            foreach (array_chunk($titleIds, SettingsRegistry::TITLE_TAG_RULE_RECONCILE_BATCH_SIZE) as $chunk) {
                $run = $this->run($rule->id, $chunk, recordStats: false);
                if ($run->isInvalidArgumentFailure()) {
                    $failures[] = sprintf(NameMark::fromStars('The rule "%s" waits for *Sync Title Tags*. %s'), $rule->name, ReaderMessage::of($run));
                    continue 2;
                }
                if ($run->isFailure()) {
                    return $run;
                }
                $cleared = $this->ruleRepository->deleteQueuedTitles($rule->id, $chunk);
                if ($cleared->isFailure()) {
                    return $cleared;
                }
                $assignments += count($run->getValue()->assignmentTitleIdsToAdd) + count($run->getValue()->assignmentTitleIdsToRemove);
            }
            $ruleCount++;
        }

        $sentence = sprintf(
            'Applied %s to %s a scan changed, with %s.',
            CountFormatter::withNoun($ruleCount, NameMark::fromStars('*Auto Tagging* rule'), NameMark::fromStars('*Auto Tagging* rules')),
            CountFormatter::withNoun(count($titleIds), 'title', 'titles'),
            CountFormatter::withNoun($assignments, 'tag change', 'tag changes'),
        );

        return Result::successWithArray(
            ['rules' => $ruleCount, 'assignments' => $assignments, 'failures' => $failures],
            implode(' ', [$sentence, ...$failures]),
            $failures !== [] ? LogLevel::Warning : ($assignments === 0 ? LogLevel::Debug : LogLevel::Info),
        );
    }

    /**
     * @param list<string> $titlePaths
     * @return Result<array{rules: int, titles: int, title_ids: list<int>}>
     */
    public function queueChangedTitlePaths(array $titlePaths): Result
    {
        $titleIds = $this->ruleRepository->titleIdsForPaths($titlePaths);
        if ($titleIds->isFailure()) {
            return $titleIds;
        }

        return $this->queueChangedTitles($titleIds->getValue());
    }

    /**
     * Drains every enabled rule's queue. `titles` counts the title outcomes evaluated, and
     * `assignments` counts the assignments added or removed.
     *
     * A rule whose conditions cannot be read fails alone and is named in `failures`. Its queue
     * stays, so the first run after it is fixed covers the titles that waited.
     *
     * @return Result<array{rules: int, titles: int, assignments: int, failures: list<string>}>
     */
    public function reconcileQueued(): Result
    {
        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }

        $ruleCount = 0;
        $titleCount = 0;
        $assignmentCount = 0;
        $failures = [];
        $lastFailure = null;
        foreach ($rules->getValue() as $rule) {
            if (!$rule->enabled) {
                continue;
            }
            $scope = $this->ruleRepository->queuedScope(
                $rule->id,
                SettingsRegistry::TITLE_TAG_RULE_RECONCILE_BATCH_SIZE,
            );
            if ($scope->isFailure()) {
                return $scope;
            }
            if ($scope->getValue()['queue_ids'] === []) {
                continue;
            }

            $titleIds = $scope->getValue()['full'] ? [] : $scope->getValue()['title_ids'];
            $run = $this->run($rule->id, $titleIds);
            if ($run->isInvalidArgumentFailure()) {
                $failures[] = sprintf('The rule "%s" was not applied. %s', $rule->name, ReaderMessage::of($run));
                $lastFailure = $run;
                continue;
            }
            if ($run->isFailure()) {
                return $run;
            }
            $deleted = $this->ruleRepository->deleteQueueItems($scope->getValue()['queue_ids']);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            $ruleCount++;
            $assignmentCount += count($run->getValue()->assignmentTitleIdsToAdd) + count($run->getValue()->assignmentTitleIdsToRemove);
            $titleCount += $scope->getValue()['full']
                ? count($run->getValue()->matchingTitleIds)
                    + count($run->getValue()->nonMatchingTitleIds)
                    + count($run->getValue()->unknownTitleIds)
                : count($titleIds);
        }

        $counts = ['rules' => $ruleCount, 'titles' => $titleCount, 'assignments' => $assignmentCount, 'failures' => $failures];
        $sentence = sprintf('Reconciled %s across %s.', CountFormatter::withNoun($ruleCount, 'rule', 'rules'), CountFormatter::withNoun($titleCount, 'title outcome', 'title outcomes'));
        if ($lastFailure !== null) {
            return Result::successWithArray($counts, implode(' ', [$sentence, ...$failures]), LogLevel::Warning)->withCause($lastFailure);
        }

        return Result::successWithArray($counts, $sentence, $ruleCount === 0 ? LogLevel::Debug : LogLevel::Verbose);
    }

    /** @return Result<int> */
    public function setExclusion(int $ruleId, int $mediaTitleId, bool $excluded, string $reason = ''): Result
    {
        if ($ruleId <= 0 || $mediaTitleId <= 0) {
            return Result::invalidArgumentFailure(NameMark::fromStars('Choose a title and an *Auto Tagging* rule.'));
        }

        $outcome = $this->mediaWriteTransaction->run(function () use (
            $ruleId,
            $mediaTitleId,
            $excluded,
            $reason,
        ): Result {
            $saved = $this->ruleRepository->setExclusion(
                $ruleId,
                $mediaTitleId,
                $excluded,
                $reason,
            );
            if ($saved->isFailure() || !$excluded) {
                return $saved;
            }
            $rule = $this->ruleRepository->findById($ruleId);
            if ($rule->isFailure()) {
                return $rule;
            }
            if ($rule->getValue() === null) {
                return Result::invalidArgumentFailure(NameMark::fromStars('The *Auto Tagging* rule no longer exists.'));
            }
            // The rule's tags it turned on last come off the title, as a person's removal, which
            // also keeps every other rule that gives them off it.
            $changes = [];
            foreach ($rule->getValue()->tagIds as $tagId) {
                $held = $this->ruleRepository->titleIdsHoldingLiveTags($ruleId, [$tagId]);
                if ($held->isFailure()) {
                    return $held;
                }
                if (in_array($mediaTitleId, $held->getValue()['any'], true)) {
                    $changes[] = TitleTagChange::remove($mediaTitleId, $tagId, TitleTagSource::person());
                }
            }
            $removed = $this->changes->applyInTransaction($changes);
            if ($removed->isFailure()) {
                return $removed;
            }
            /** @var TitleTagChangeOutcome $outcome */
            $outcome = $removed->getValue();

            return Result::successWithInt($outcome->removed, 'The rule is kept off the title.');
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title tag rule exclusion could not be saved.');
    }

    /**
     * Turns a rule on through {@see save()}, so it queues the same full reconcile a save from
     * its dialog does. Turning a rule off writes the flag alone, so a rule that no longer saves,
     * such as one whose tag is gone, still stops.
     *
     * @return Result<TitleTagRule>
     */
    public function setEnabled(int $ruleId, bool $enabled): Result
    {
        $found = $this->ruleRepository->findById($ruleId);
        if ($found->isFailure()) {
            return $found;
        }
        $rule = $found->getValue();
        if ($rule === null) {
            return Result::invalidArgumentFailure('The rule no longer exists.');
        }
        if (!$enabled) {
            $off = $this->ruleRepository->switchOff($rule->id);
            if ($off->isFailure()) {
                return $off;
            }
            $read = $this->ruleRepository->findById($rule->id);
            if ($read->isFailure()) {
                return $read;
            }
            $stopped = $read->getValue();

            return $stopped === null
                ? Result::invalidArgumentFailure('The rule no longer exists.')
                : Result::successWithObject($stopped, sprintf('%s is off.', LogText::name($rule->name)));
        }
        $saved = $this->save(
            $rule->id,
            $rule->name,
            $enabled,
            $rule->assignmentMode,
            $rule->fileMatchMode,
            $rule->fileExtensions,
            $rule->conditions,
            $rule->tagIds,
        );
        if ($saved->isInvalidArgumentFailure()) {
            return Result::invalidArgumentFailure(sprintf('%s did not turn on. %s', LogText::name($rule->name), ReaderMessage::of($saved)))->withCause($saved);
        }
        if ($saved->isFailure()) {
            // A database or other failure keeps its kind, so its caller still tells it apart.
            return $saved;
        }

        return Result::successWithObject($saved->getValue(), sprintf(NameMark::fromStars('%s is on. The next *Sync Title Tags* run applies it.'), LogText::name($rule->name)));
    }

    /**
     * Deletes a rule with the tags it gave. The removal of those tags in the apps is queued with
     * the delete, because no later run names a rule that is gone, and a pull that found a tag
     * still in the app would take it for the app's own and keep it on the title.
     *
     * @return Result<int>
     */
    public function delete(int $ruleId): Result
    {
        if ($ruleId <= 0) {
            return Result::invalidArgumentFailure('Choose a title tag rule.');
        }
        $outcome = $this->mediaWriteTransaction->run(function () use ($ruleId): Result {
            $rule = $this->ruleRepository->findById($ruleId);
            if ($rule->isFailure()) {
                return $rule;
            }
            // The tags the rule turned on stay on, so deleting it changes no title.
            return $this->ruleRepository->deleteRule($ruleId);
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('The title tag rule could not be deleted.');
    }

    /**
     * The changes of one run: each tag of the rule that is not archived is turned on where the rule
     * matches and the rule is not kept off the title, and a `maintain` rule turns it off where the
     * rule does not match and its last change was this rule's, so a tag a person or a connection
     * gave stays. An archived tag is neither given nor taken.
     *
     * @param list<int> $matchingTitleIds
     * @param list<int> $removalTitleIds
     * @return Result<array{added: int, removed: int}>
     */
    private function reconcile(TitleTagRule $rule, array $matchingTitleIds, array $removalTitleIds): Result
    {
        $live = $this->ruleRepository->liveTagIds($rule->tagIds);
        if ($live->isFailure()) {
            return $live;
        }
        $excluded = $this->ruleRepository->exclusionTitleIds($rule->id);
        if ($excluded->isFailure()) {
            return $excluded;
        }
        $keptOff = array_flip($excluded->getValue());
        $source = TitleTagSource::rule($rule->id);
        $changes = [];
        foreach ($live->getValue() as $tagId) {
            foreach ($matchingTitleIds as $titleId) {
                if (!isset($keptOff[$titleId])) {
                    $changes[] = TitleTagChange::add($titleId, $tagId, $source);
                }
            }
            if ($rule->assignmentMode !== 'maintain' || $removalTitleIds === []) {
                continue;
            }
            $given = $this->ruleRepository->titleIdsHoldingLiveTags($rule->id, [$tagId]);
            if ($given->isFailure()) {
                return $given;
            }
            foreach (array_intersect($removalTitleIds, $given->getValue()['any']) as $titleId) {
                $changes[] = TitleTagChange::remove($titleId, $tagId, $source);
            }
        }
        $applied = $this->changes->applyInTransaction($changes);
        if ($applied->isFailure()) {
            return $applied;
        }
        /** @var TitleTagChangeOutcome $outcome */
        $outcome = $applied->getValue();
        $count = static fn(int $count): string => match ($count) {
            0 => 'no tags',
            1 => '1 tag',
            default => CountFormatter::format($count) . ' tags',
        };

        return Result::successWithArray(
            ['added' => $outcome->added, 'removed' => $outcome->removed],
            sprintf('The rule turned %s on and %s off.', $count($outcome->added), $count($outcome->removed)),
            LogLevel::Debug,
        );
    }

    /**
     * @param list<int> $scopeTitleIds
     * @return Result<TitleTagRulePreview>
     */
    private function previewRule(TitleTagRule $rule, array $scopeTitleIds): Result
    {
        $match = $this->matcher->match($rule, self::positiveIds($scopeTitleIds));
        if ($match->isFailure()) {
            return $match;
        }
        $exclusions = $this->ruleRepository->exclusionTitleIds($rule->id);
        if ($exclusions->isFailure()) {
            return $exclusions;
        }
        // A run gives and takes only the output tags that are not archived, so the preview
        // counts with the same tags. A title is complete when every one of them is on for it,
        // whoever turned it on, and it is let go of when the rule turned any of them on last,
        // because an edit can give the rule one more tag after the run that tagged the title.
        $held = $this->ruleRepository->titleIdsHoldingLiveTags($rule->id, $rule->tagIds);
        if ($held->isFailure()) {
            return $held;
        }

        $excludedTitleIds = array_values(array_intersect(
            $match->getValue()->matchingTitleIds,
            $exclusions->getValue(),
        ));
        $matchingTitleIds = array_values(array_diff(
            $match->getValue()->matchingTitleIds,
            $exclusions->getValue(),
        ));
        // A rule with no output tag yet is one the dialog is still building, and its preview
        // says what the rule would add once it has one.
        $toAdd = $rule->tagIds !== [] && !$held->getValue()['live']
            ? []
            : array_values(array_diff($matchingTitleIds, $held->getValue()['on']));
        $toRemove = $rule->assignmentMode === 'maintain'
            ? array_values(array_intersect(
                $held->getValue()['any'],
                $match->getValue()->nonMatchingTitleIds,
            ))
            : [];
        $matchSample = $this->ruleRepository->titleSamples(
            $matchingTitleIds,
            SettingsRegistry::TITLE_TAG_RULE_PREVIEW_SAMPLE_SIZE,
        );
        if ($matchSample->isFailure()) {
            return $matchSample;
        }
        $unknownSample = $this->ruleRepository->titleSamples(
            $match->getValue()->unknownTitleIds,
            SettingsRegistry::TITLE_TAG_RULE_PREVIEW_SAMPLE_SIZE,
        );
        if ($unknownSample->isFailure()) {
            return $unknownSample;
        }

        return Result::successWithObject(
            new TitleTagRulePreview(
                matchingTitleIds: $matchingTitleIds,
                nonMatchingTitleIds: $match->getValue()->nonMatchingTitleIds,
                unknownTitleIds: $match->getValue()->unknownTitleIds,
                excludedTitleIds: $excludedTitleIds,
                assignmentTitleIdsToAdd: $toAdd,
                assignmentTitleIdsToRemove: $toRemove,
                matchSample: $matchSample->getValue(),
                unknownSample: $unknownSample->getValue(),
                unknownReasons: $match->getValue()->unknownReasons,
                explanation: self::explain($rule, $match->getValue()->conditionsText),
                waitingTitleIds: $match->getValue()->waitingTitleIds,
            ),
            'Title tag rule preview ready.',
            LogLevel::Debug,
        );
    }

    /**
     * The conditions as they are stored, without the rows that name no source, field, or operator.
     * An OR after a row left out still ends the group before it.
     *
     * @param array<int|string, mixed> $conditions
     * @return list<array<string, mixed>>
     */
    public static function normalizeConditions(array $conditions): array
    {
        $normalized = [];
        foreach ($conditions as $condition) {
            if (!is_array($condition)) {
                continue;
            }
            $source = trim(Cast::toString($condition['source'] ?? ''));
            $field = trim(Cast::toString($condition['field'] ?? ''));
            $operator = trim(Cast::toString($condition['operator'] ?? ''));
            $connector = strtolower(Cast::toString($condition['connector'] ?? 'and')) === 'or' ? 'or' : 'and';
            if ($source === '' || $field === '' || $operator === '') {
                if ($connector === 'or' && $normalized !== []) {
                    $normalized[count($normalized) - 1]['connector'] = 'or';
                }
                continue;
            }
            $values = array_map(
                static fn(string $value): string => trim($value) === '' ? $value : trim($value),
                FilterValueCheck::entered(['source' => $source, 'field' => $field] + $condition),
            );
            $normalized[] = TrackPosition::carry([
                'id' => trim(Cast::toString($condition['id'] ?? '')),
                'source' => $source,
                'field' => $field,
                'operator' => $operator,
                'values' => array_values(array_unique($values)),
                'connector' => $connector,
                'enabled' => !isset($condition['enabled']) || (bool) $condition['enabled'],
            ], $condition[TrackPosition::KEY] ?? null);
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @param list<int> $tagIds
     * @return Result<null>
     */
    private function validateNoTagDependencyCycle(?int $candidateId, array $conditions, array $tagIds): Result
    {
        $keyToId = $this->tagRepository->loadKeyToIdMap();
        if ($keyToId->isFailure()) {
            return $keyToId;
        }
        $idToKey = array_flip($keyToId->getValue());
        $candidateDependencies = self::conditionTagKeys($conditions);
        $candidateOutputs = [];
        foreach ($tagIds as $tagId) {
            if (isset($idToKey[$tagId])) {
                $candidateOutputs[] = $idToKey[$tagId];
            }
        }
        if (array_intersect($candidateDependencies, $candidateOutputs) !== []) {
            return Result::invalidArgumentFailure('A rule cannot depend on a tag it outputs.');
        }

        $rules = $this->ruleRepository->listRules();
        if ($rules->isFailure()) {
            return $rules;
        }
        $definitions = [];
        foreach ($rules->getValue() as $rule) {
            if ($candidateId !== null && $rule->id === $candidateId) {
                continue;
            }
            $outputs = [];
            foreach ($rule->tagIds as $tagId) {
                if (isset($idToKey[$tagId])) {
                    $outputs[] = $idToKey[$tagId];
                }
            }
            $definitions[$rule->id] = [
                'outputs' => $outputs,
                'dependencies' => self::conditionTagKeys($rule->conditions),
            ];
        }
        $nodeId = $candidateId ?? -1;
        $definitions[$nodeId] = [
            'outputs' => $candidateOutputs,
            'dependencies' => $candidateDependencies,
        ];

        $producers = [];
        foreach ($definitions as $ruleId => $definition) {
            foreach ($definition['outputs'] as $tagKey) {
                $producers[$tagKey][] = $ruleId;
            }
        }
        $edges = [];
        foreach ($definitions as $ruleId => $definition) {
            foreach ($definition['dependencies'] as $tagKey) {
                foreach ($producers[$tagKey] ?? [] as $producerId) {
                    $edges[$ruleId][] = $producerId;
                }
            }
        }

        if (self::graphHasCycle($edges)) {
            return Result::invalidArgumentFailure('This rule would create a title-tag dependency cycle.');
        }

        return Result::success('Title tag rule dependency graph is acyclic.', LogLevel::Debug);
    }

    /**
     * @param list<array<string, mixed>> $conditions
     * @return list<string>
     */
    private static function conditionTagKeys(array $conditions): array
    {
        $keys = [];
        foreach ($conditions as $condition) {
            if (($condition['source'] ?? null) !== 'title' || ($condition['field'] ?? null) !== 'title_tags') {
                continue;
            }
            foreach ((array) ($condition['values'] ?? []) as $value) {
                if (is_string($value) && $value !== '') {
                    $keys[$value] = $value;
                }
            }
        }
        return array_values($keys);
    }

    /** @param array<int, list<int>> $edges */
    private static function graphHasCycle(array $edges): bool
    {
        $state = [];
        $visit = function (int $node) use (&$visit, &$state, $edges): bool {
            if (($state[$node] ?? 0) === 1) {
                return true;
            }
            if (($state[$node] ?? 0) === 2) {
                return false;
            }
            $state[$node] = 1;
            foreach ($edges[$node] ?? [] as $next) {
                if ($visit($next)) {
                    return true;
                }
            }
            $state[$node] = 2;
            return false;
        };

        foreach (array_keys($edges) as $node) {
            if ($visit($node)) {
                return true;
            }
        }
        return false;
    }

    /**
     * What the rule asks, as a person says it when the matcher gave the conditions' words, such as
     * "A title matches when any of its @video or @disc files matches: it has a video track whose
     * Width is 3840 or more.", with the files it looks at named when its File Extensions field
     * leaves some out.
     */
    private static function explain(TitleTagRule $rule, string $conditionsText): string
    {
        if ($conditionsText !== '') {
            $files = ($rule->fileExtensions === TitleTagFileScope::EVERY_FILE ? '' : TitleTagFileScope::listed($rule->fileExtensions) . ' ') . 'files';
            return 'A title matches when ' . match ($rule->fileMatchMode) {
                'every_file' => 'every one of its ' . $files . ' matches',
                'no_file' => 'none of its ' . $files . ' matches',
                default => 'any of its ' . $files . ' matches',
            } . ': ' . $conditionsText . '.';
        }
        $parts = [];
        foreach ($rule->conditions as $condition) {
            $values = is_array($condition['values'] ?? null)
                ? implode(', ', array_map(Cast::toString(...), $condition['values']))
                : '';
            $parts[] = trim(sprintf(
                '%s.%s %s %s',
                Cast::toString($condition['source'] ?? ''),
                Cast::toString($condition['field'] ?? ''),
                Cast::toString($condition['operator'] ?? ''),
                $values,
            ));
        }

        return ucfirst(str_replace('_', ' ', $rule->fileMatchMode))
            . ': ' . implode(' AND/OR ', $parts);
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }
}
