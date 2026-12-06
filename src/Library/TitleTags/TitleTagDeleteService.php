<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Models\TitleTagDeleteImpact;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\Remote\TitleTagPushDrainer;
use App\Library\TitleTags\Sync\TagSkipRepository;

/**
 * Deletes a title tag together with everything that only exists for it.
 *
 * The tag leaves every title, its app links are unlinked and remembered as unlinked so the
 * next sync leaves the app tags out, a rule stops adding it, and its workspace goes. A saved
 * filter, style, rule condition or safety policy that matches on the tag refuses the delete,
 * because removing the tag would widen or switch it off. The app tags themselves stay.
 */
final class TitleTagDeleteService
{
    public function __construct(
        private readonly TitleTagRepository $tags,
        private readonly TitleTagRuleRepository $rules,
        private readonly TitleTagReferenceStore $references,
        private readonly TitleTagIntegrationService $integration,
        private readonly TagSkipRepository $skips,
        private readonly TitleTagOwedPushRepository $owedPushes,
        private readonly TitleTagPushDrainer $drainer,
        private readonly MediaWriteTransaction $transaction,
    ) {}

    /** @return Result<TitleTagDeleteImpact> */
    public function impact(TitleTag $tag): Result
    {
        $titles = $this->tags->countTitles($tag->id);
        if ($titles->isFailure()) {
            return $titles;
        }
        $presets = $this->references->presetsMatchingTitleTag($tag->tagKey);
        if ($presets->isFailure()) {
            return $presets;
        }
        $ruleConditions = $this->tags->ruleNamesMatchingTagKey($tag->tagKey);
        if ($ruleConditions->isFailure()) {
            return $ruleConditions;
        }
        $policies = $this->tags->policyNamesForTag($tag->id);
        if ($policies->isFailure()) {
            return $policies;
        }
        $rulesAdding = $this->tags->rulesAddingTag($tag->id);
        if ($rulesAdding->isFailure()) {
            return $rulesAdding;
        }
        $referenceCount = $this->references->countTitleTagReferences($tag->tagKey);
        if ($referenceCount->isFailure()) {
            return $referenceCount;
        }

        $blockers = $presets->getValue();
        foreach ($ruleConditions->getValue() as $name) {
            $blockers[] = ['kind' => 'rule', 'name' => $name];
        }
        foreach ($policies->getValue() as $name) {
            $blockers[] = ['kind' => 'policy', 'name' => $name];
        }
        $rulesDeleted = [];
        $rulesKept = [];
        foreach ($rulesAdding->getValue() as $rule) {
            if ($rule['tag_count'] <= 1) {
                $rulesDeleted[] = $rule['name'];
            } else {
                $rulesKept[] = $rule['name'];
            }
        }

        return Result::successWithObject(
            new TitleTagDeleteImpact(
                $titles->getValue(),
                $blockers,
                $rulesDeleted,
                $rulesKept,
                // The reference count covers the matching presets and the tag's workspace.
                max(0, $referenceCount->getValue() - count($presets->getValue())),
            ),
            'Tag delete impact measured.',
            LogLevel::Debug,
        );
    }

    /**
     * Deletes the tag. `$clearRemoteLinkIds` names the links whose app titles lose the tag
     * first, which only a link that pushes may do. A removal that does not reach the app keeps
     * the tag, so the delete can be repeated once the app answers.
     *
     * @param list<int> $clearRemoteLinkIds
     * @return Result<int> Titles the tag was removed from.
     */
    public function delete(int $tagId, array $clearRemoteLinkIds = []): Result
    {
        if ($tagId <= 0) {
            return Result::invalidArgumentFailure('Choose a title tag.');
        }
        $tag = $this->tags->findById($tagId);
        if ($tag->isFailure()) {
            return $tag;
        }
        if ($tag->getValue() === null) {
            return Result::invalidArgumentFailure('The title tag no longer exists.');
        }
        $label = $tag->getValue()->label;
        $impact = $this->impact($tag->getValue());
        if ($impact->isFailure()) {
            return $impact;
        }
        if ($impact->getValue()->isBlocked()) {
            return Result::invalidArgumentFailure($impact->getValue()->refusal($label));
        }

        $cleared = $this->clearRemote($tagId, $clearRemoteLinkIds);
        if ($cleared->isFailure()) {
            return $cleared;
        }

        $outcome = $this->transaction->run(fn(): Result => $this->deleteRows($tag->getValue()));
        if (!$outcome instanceof Result) {
            return Result::databaseFailure('The title tag delete transaction could not be completed.');
        }
        if ($outcome->isFailure()) {
            return $outcome;
        }

        return Result::successWithInt($outcome->getValue(), LogText::name($label) . ' deleted.');
    }

    /**
     * The statements of one delete, inside the transaction. The impact is measured again
     * here, so a filter saved since the dialog opened still refuses it.
     *
     * @return Result<int>
     */
    private function deleteRows(TitleTag $tag): Result
    {
        $impact = $this->impact($tag);
        if ($impact->isFailure()) {
            return $impact;
        }
        if ($impact->getValue()->isBlocked()) {
            return Result::invalidArgumentFailure($impact->getValue()->refusal($tag->label));
        }

        $links = $this->tags->linksOfTag($tag->id);
        if ($links->isFailure()) {
            return $links;
        }
        foreach ($links->getValue() as $link) {
            $skipped = $this->skips->markUnlinked($link['connection_id'], $link['remote_key']);
            if ($skipped->isFailure()) {
                return $skipped;
            }
            $unlinked = $this->integration->deleteLinkRows($link['id']);
            if ($unlinked->isFailure()) {
                return $unlinked;
            }
        }

        $rulesAdding = $this->tags->rulesAddingTag($tag->id);
        if ($rulesAdding->isFailure()) {
            return $rulesAdding;
        }
        foreach ($rulesAdding->getValue() as $rule) {
            $removed = $rule['tag_count'] <= 1
                ? $this->rules->deleteRule($rule['id'])
                : $this->tags->removeRuleOutputTag($rule['id'], $tag->id);
            if ($removed->isFailure()) {
                return $removed;
            }
        }

        $assignments = $this->tags->deleteAssignments($tag->id);
        if ($assignments->isFailure()) {
            return $assignments;
        }
        $workspaces = $this->references->deleteTitleTagWorkspaces($tag->tagKey);
        if ($workspaces->isFailure()) {
            return $workspaces;
        }
        $deleted = $this->tags->delete($tag->id);
        if ($deleted->isFailure()) {
            return $deleted;
        }

        return Result::successWithInt($impact->getValue()->titleCount, 'Title tag rows deleted.', LogLevel::Debug);
    }

    /**
     * Takes the tag off the app titles of each chosen link that pushes, and waits for the
     * removals to be sent.
     *
     * @param list<int> $linkIds
     * @return Result<int> Links cleared.
     */
    private function clearRemote(int $tagId, array $linkIds): Result
    {
        if ($linkIds === []) {
            return Result::successWithInt(0, 'No connection tag to clear.', LogLevel::Debug);
        }
        $links = $this->tags->linksOfTag($tagId);
        if ($links->isFailure()) {
            return $links;
        }
        $chosen = [];
        foreach ($links->getValue() as $link) {
            if (in_array($link['id'], $linkIds, true)) {
                $chosen[] = $link['id'];
            }
        }
        foreach ($chosen as $linkId) {
            $pushes = $this->skips->linkCanClearRemote($linkId);
            if ($pushes->isFailure()) {
                return $pushes;
            }
            if (!$pushes->getValue()) {
                return Result::invalidArgumentFailure('Only a link that pushes to the linked connection can clear its titles there.');
            }
            $queued = $this->integration->queueRemoteClear($linkId);
            if ($queued->isFailure()) {
                return $queued;
            }
        }
        if ($chosen === []) {
            return Result::successWithInt(0, 'No connection tag to clear.', LogLevel::Debug);
        }

        $drained = $this->drainer->drainAll();
        if ($drained->isFailure()) {
            return $drained;
        }
        $pending = 0;
        foreach ($chosen as $linkId) {
            $left = $this->owedPushes->pendingForMapping($linkId);
            if ($left->isFailure()) {
                return $left;
            }
            $pending += $left->getValue();
        }
        if ($pending > 0) {
            return Result::invalidArgumentFailure(sprintf(
                '%s did not reach the linked connection, so the tag was kept. Try again once it answers.',
                CountFormatter::withNoun($pending, 'tag removal', 'tag removals'),
            ), LogLevel::Error);
        }

        return Result::successWithInt(count($chosen), 'Connection titles cleared.', LogLevel::Debug);
    }
}
