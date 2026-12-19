<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Connections\Registry\ConnectionRole;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ImportLimit;
use App\Core\Utils\Json;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Models\AppTagChange;
use App\Library\TitleTags\Models\RuleTagSend;
use App\Library\TitleTags\Models\TitleTag;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\Library\TitleTags\TitleAppTagEditService;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagDeleteService;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagImportSwitchedOff;
use App\Library\TitleTags\TitleTagMappingExclusionService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
use App\MediaTable\Presets\FilterValueChoicesReader;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Scheduling\TitleTagSyncSchedules;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\TagConfirm;
use App\Web\Presenters\TagPaneIsland;
use App\Web\Presenters\TitleTagStrip;
use App\Web\Query\TagEditorQuery;
use App\Web\Query\TagViewQuery;
use App\Web\Services\StarterRuleInstaller;
use App\Web\Templating\ViewRenderer;

/**
 * The Title Tags page's rules, policies, tag row menu, export and import, and the media
 * page's title tag editor.
 *
 * An action taken on the page answers with the pane it was taken on, the nav and the cards,
 * through {@see TagPaneIsland}. A dialog's save that fails answers 422 with the reason as
 * JSON, which the dialog shows in its footer, and a menu action that fails answers the pane
 * with the reason above its rows.
 */
final class TitleTagController
{
    /** The tag id the rule dialog posts for a starter's tag that Save makes. */
    public const string STARTER_TAG = '-1';

    public function __construct(
        private readonly TitleTagRepository $titleTagRepository,
        private readonly TitleTagService $titleTagService,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MercurePublisher $mercurePublisher,
        private readonly UiPresetRepository $uiPresetRepository,
        private readonly TitleTagRuleService $titleTagRuleService,
        private readonly TitleTagPolicyService $titleTagPolicyService,
        private readonly TitleTagConfigurationTransfer $titleTagConfigurationTransfer,
        private readonly TitleTagRuleConditionValidator $ruleConditionValidator,
        private readonly FilterValueChoicesReader $valueChoices,
        private readonly TagPaneIsland $pane,
        private readonly TagViewQuery $viewQuery,
        private readonly TitleTagDeleteService $deleteService,
        private readonly TagEditorQuery $editorQuery,
        private readonly TitleTagStrip $strip,
        private readonly TitleAppTagEditService $appTagEditService,
        private readonly TitleTagMappingExclusionService $mappingExclusions,
        private readonly RuleTagSendService $ruleTagSends,
        private readonly StarterRuleInstaller $starterInstaller,
    ) {}

    /**
     * GET /ui/tags/options
     *
     * The tags and the column and style presets the page's dialogs pick from, read when a
     * dialog opens so a tag made a moment ago is offered. Archived tags carry `archived`.
     */
    public function options(Request $request): Response
    {
        $tags = $this->viewQuery->pickerTags()->log($this->resultHandler, __METHOD__);
        if ($tags->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($tags)], 500);
        }
        $columns = $this->uiPresetRepository->getColumnPresets()->log($this->resultHandler, __METHOD__);
        $styles = $this->uiPresetRepository->getStylePresets()->log($this->resultHandler, __METHOD__);

        return Response::json([
            'tags' => array_map(static fn(TitleTag $tag): array => [
                'id' => $tag->id,
                'label' => $tag->label,
                'color' => $tag->color ?? '',
                'icon' => $tag->icon ?? '',
                'archived' => $tag->isArchived,
            ], $tags->getValue()),
            'columns' => self::presetOptions($columns),
            'styles' => self::presetOptions($styles),
        ]);
    }

    /** POST /ui/tags/rules/save */
    public function saveRule(Request $request): Response
    {
        $conditions = RequestJson::decodeValue($request->getStringInput('conditions_json', '[]'), $jsonError);
        if ($jsonError !== null || !is_array($conditions)) {
            $this->logger->notice('Title tag conditions are invalid JSON: ' . ($jsonError ?? 'Expected an array.'), LogCategory::forClass(self::class));
            return $this->dialogError('The conditions could not be read. Reload the page and try again.');
        }
        $validation = $this->ruleConditionValidator->validateForSave($conditions, $this->valueChoices->read());
        if ($validation->isFailure()) {
            return $this->dialogError(ReaderMessage::of($validation));
        }
        $tagIds = Cast::toUniquePositiveIntListFromScalarOrArray($request->getBodyParam('tag_ids', []));
        $postedTagIds = $request->getBodyParam('tag_ids', []);
        $postsNewTag = in_array(self::STARTER_TAG, array_map(Cast::toString(...), is_array($postedTagIds) ? $postedTagIds : [$postedTagIds]), true);
        $makesStarterTag = $postsNewTag;
        $ruleId = $request->getIntInputOrNull('id');
        // Start From belongs to a new rule, so an edit leaves alone the starter that its dialog
        // may still hold from an earlier New Rule.
        $starter = $ruleId === null ? $request->getStringInput('starter') : '';
        if (!$makesStarterTag && $starter !== '') {
            $restores = $this->starterInstaller->holdsArchivedTag($starter, $tagIds)->log($this->resultHandler, __METHOD__);
            if ($restores->isFailure()) {
                return $this->dialogError(ReaderMessage::of($restores));
            }
            $makesStarterTag = $restores->getValue();
        }
        // The sends are read only when the dialog listed them, so a list that failed to load
        // stops no send. The list names a starter's new tag in `new_tag` and keys its boxes -1,
        // and those boxes count only while the rule still posts that tag.
        $sendsShown = $request->getBoolInput('sends_shown');
        $newTag = $sendsShown && $postsNewTag ? trim($request->getStringInput('new_tag')) : '';
        $wanted = $sendsShown ? self::sendKeys($request->getBodyParam('sends', [])) : [];
        $sends = $sendsShown
            ? $this->ruleTagSends->check($newTag === '' ? $tagIds : [...$tagIds, RuleTagSend::NEW_TAG_ID], $wanted, $newTag)->log($this->resultHandler, __METHOD__)
            : null;
        if ($sends !== null && $sends->isFailure()) {
            return $this->dialogError(ReaderMessage::of($sends));
        }
        $description = $starter === '' ? null : $this->starterInstaller->description($starter)->log($this->resultHandler, __METHOD__);
        if ($description !== null && $description->isFailure()) {
            return $this->dialogError(ReaderMessage::of($description));
        }
        $madeTagId = null;
        // A starter's tag that the library lacks is posted as -1, and the rule's save makes it,
        // or brings back the starter's archived tag, in the same write as the rule, so Start From
        // alone, or a save that is refused or fails, changes no tag.
        $result = $this->titleTagRuleService->save(
            $ruleId,
            $request->getStringInput('name'),
            $request->getBoolInput('enabled', true),
            $request->getStringInput('assignment_mode', 'add_only'),
            $request->getStringInput('file_match_mode', 'any_file'),
            $request->getStringInput('file_extensions', TitleTagFileScope::EVERY_FILE),
            $validation->getValue(),
            $tagIds,
            $makesStarterTag ? function () use ($starter, &$madeTagId): Result {
                $made = $this->starterInstaller->tagForSave($starter)->log($this->resultHandler, __METHOD__);
                $madeTagId = $made->isSuccess() ? $made->getValue()->id : null;

                return $made;
            } : null,
            $description?->getValue() ?? '',
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->dialogError(ReaderMessage::of($result));
        }
        if ($starter !== '') {
            $this->starterInstaller->noteCopy($starter, $result->getValue()->id);
        }
        $sendNote = '';
        if ($sends !== null) {
            // Only the boxes the dialog showed change, so a tag whose list did not load keeps its links.
            $shown = self::sendKeys($request->getBodyParam('shown', []));
            $listed = array_values(array_filter($sends->getValue(), static fn(RuleTagSend $send): bool => $send->tagId > 0 && in_array($send->key(), $shown, true)));
            if ($newTag !== '' && is_int($madeTagId)) {
                // The new tag's boxes now stand for the tag the save made, read again by its id.
                $shown = self::madeTagKeys($shown, $madeTagId);
                $wanted = self::madeTagKeys($wanted, $madeTagId);
                $madeSends = $this->ruleTagSends->check([$madeTagId], $wanted)->log($this->resultHandler, __METHOD__);
                if ($madeSends->isFailure()) {
                    return $this->pane->answer($request, 'Rule saved, but its sends were not changed. ' . ReaderMessage::of($madeSends));
                }
                $listed = [...$listed, ...array_filter($madeSends->getValue(), static fn(RuleTagSend $send): bool => in_array($send->key(), $shown, true))];
            }
            $applied = $this->ruleTagSends->apply($listed, $wanted)->log($this->resultHandler, __METHOD__);
            if ($applied->isFailure()) {
                return $this->pane->answer($request, 'Rule saved, but its sends were not changed. ' . ReaderMessage::of($applied));
            }
            $sendNote = $applied->getValue()['started'] > 0 ? ' Its tags reach the connections you checked at the same run.' : '';
        }

        return $this->pane->answer($request, $request->getBoolInput('enabled', true)
            ? NameMark::fromStars('Rule saved. The next *Sync Title Tags* run applies it, and *Run Now* applies it at once.') . $sendNote
            : 'Rule saved. It is off, so nothing runs it.');
    }

    /**
     * GET /partials/tags/rules/sends
     *
     * The rule dialog's Send to Connections list for the output tags it holds, where the tag id -1
     * is the tag the rule's save makes, named by `new_tag`. A box the dialog already showed, named
     * in `shown[]`, is checked when `sends[]` names it, and any other box shows what its link does.
     */
    public function ruleSends(Request $request): Response
    {
        $posted = $request->getQueryParam('tag_ids', []);
        $tagIds = [];
        foreach (is_array($posted) ? $posted : [$posted] as $value) {
            $id = Cast::toInt($value);
            if ($id > 0 || $id === RuleTagSend::NEW_TAG_ID) {
                $tagIds[$id] = $id;
            }
        }
        $tagIds = array_values($tagIds);
        // A tag the save makes is listed by the name `new_tag` gives it, and with no name it has no box.
        $newTag = in_array(RuleTagSend::NEW_TAG_ID, $tagIds, true) ? trim($request->getStringQuery('new_tag')) : '';
        if ($newTag === '') {
            $tagIds = array_values(array_filter($tagIds, static fn(int $id): bool => $id > 0));
        }
        $sends = $this->ruleTagSends->sends($tagIds, $newTag)->log($this->resultHandler, __METHOD__);
        if ($sends->isFailure()) {
            return Response::html(StatusCallout::error('The connections could not be listed. ' . ReaderMessage::of($sends)));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/rule-sends.php', [
            'sends' => $sends->getValue(),
            'hasTags' => $tagIds !== [],
            'newTag' => $newTag,
            'chosen' => $request->getBoolQuery('keep') ? self::sendKeys($request->getQueryParam('sends', [])) : null,
            'shown' => $request->getBoolQuery('keep') ? self::sendKeys($request->getQueryParam('shown', [])) : [],
        ]));
    }

    /**
     * The `tagId:connectionId` keys a form posts for the sends it checks, where the tag id -1
     * stands for the tag the rule's save makes.
     *
     * @return list<string>
     */
    private static function sendKeys(mixed $posted): array
    {
        $keys = [];
        foreach (is_array($posted) ? $posted : [$posted] as $value) {
            $key = is_string($value) ? trim($value) : '';
            if (preg_match('/^(?:-1|[1-9][0-9]*):[1-9][0-9]*$/', $key) === 1) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * The keys of the tag the save made in place of the -1 keys of the tag it was to make, with
     * every other key as it was.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function madeTagKeys(array $keys, int $madeTagId): array
    {
        $prefix = RuleTagSend::NEW_TAG_ID . ':';

        return array_values(array_unique(array_map(
            static fn(string $key): string => str_starts_with($key, $prefix) ? $madeTagId . ':' . substr($key, strlen($prefix)) : $key,
            $keys,
        )));
    }

    /**
     * GET /partials/tags/rules/preview
     *
     * The dry run of a saved rule in a dialog titled with the rule's name, which Preview in the
     * rule's menu opens and a starter's Add opens for the rule it added. A rule that is gone or
     * cannot be previewed opens the page's error dialog with the reason.
     */
    public function previewRuleDialog(Request $request): Response
    {
        $ruleId = $request->getIntQuery('id');
        self::releaseSessionLock();
        $rule = $this->titleTagRuleService->find($ruleId)->log($this->resultHandler, __METHOD__);
        if ($rule->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/dialog-error.php', ['message' => ReaderMessage::of($rule)]));
        }
        if ($rule->getValue() === null) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/dialog-error.php', ['message' => 'This rule no longer exists.']));
        }
        $preview = $this->titleTagRuleService->preview($ruleId)->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            return Response::html($this->viewRenderer->render('partials/settings/tags/dialog-error.php', ['message' => ReaderMessage::of($preview)]));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/rule-preview-dialog.php', [
            'name' => $rule->getValue()->name,
            'preview' => $preview->getValue(),
        ]));
    }

    /**
     * POST /ui/tags/rules/preview
     *
     * The dry run of the conditions in the rule dialog, which Preview Matches shows under them.
     */
    public function previewRule(Request $request): Response
    {
        $conditions = RequestJson::decodeValue($request->getStringInput('conditions_json', '[]'), $jsonError);
        if ($jsonError !== null || !is_array($conditions)) {
            $this->logger->notice('Title tag preview conditions are invalid JSON: ' . ($jsonError ?? 'Expected an array.'), LogCategory::forClass(self::class));
            return Response::html(StatusCallout::error('The conditions could not be read. Reload the page and try again.'), 422);
        }
        $validation = $this->ruleConditionValidator->validate($conditions);
        if ($validation->isFailure()) {
            return Response::html(
                StatusCallout::error(ReaderMessage::of($validation)),
                422,
            );
        }

        self::releaseSessionLock();
        $result = $this->titleTagRuleService->previewConditions(
            $validation->getValue(),
            $request->getStringInput('file_match_mode', 'any_file'),
            fileExtensions: $request->getStringInput('file_extensions', TitleTagFileScope::EVERY_FILE),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::html(
                StatusCallout::error(ReaderMessage::of($result)),
                422,
            );
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/rule-preview.php', [
            'preview' => $result->getValue(),
        ]));
    }

    /**
     * POST /ui/tags/rules/run
     *
     * `enable=1` turns a rule that is off on first, which Run Now on such a rule asks for once
     * the person confirms it.
     */
    public function runRule(Request $request): Response
    {
        self::releaseSessionLock();
        if ($request->getBoolInput('enable')) {
            $on = $this->titleTagRuleService->setEnabled($request->getIntInput('id'), true)->log($this->resultHandler, __METHOD__);
            if ($on->isFailure()) {
                return $this->pane->response($request, ReaderMessage::of($on), true);
            }
        }
        $result = $this->titleTagRuleService->run($request->getIntInput('id'))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($result), true);
        }
        $this->publishChange(
            TitleTagsChangedEvent::forTitles(array_values(array_unique(array_merge(
                $result->getValue()->assignmentTitleIdsToAdd,
                $result->getValue()->assignmentTitleIdsToRemove,
            )))),
            __METHOD__,
        );

        return $this->pane->answer($request, ReaderMessage::of($result));
    }

    /** POST /ui/tags/rules/{id}/enabled, the On switch of a rule's row. */
    public function setRuleEnabled(Request $request): Response
    {
        $result = $this->titleTagRuleService->setEnabled($request->getIntRoute('id'), $request->getBoolInput('enabled'))
            ->log($this->resultHandler, __METHOD__);

        return $this->switchAnswer($request, 'rules', $request->getIntRoute('id'), $result);
    }

    /**
     * GET /ui/tags/rules/enable-summary, Enable All's question: the rules the search shows that
     * it turns on, and those whose tags go to Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby, by a
     * link that pushes and that no app rule stops. It counts what Enable All acts on, every page included.
     */
    public function enableAllSummary(Request $request): Response
    {
        $search = trim($request->getStringQuery('q'));
        $rules = $this->viewQuery->definitionStates('rules', $search)->log($this->resultHandler, __METHOD__);
        if ($rules->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($rules)], 500);
        }
        $off = array_values(array_filter($rules->getValue(), static fn(array $rule): bool => !$rule['enabled']));
        $sends = $this->ruleTagSends->sends(array_values(array_unique(array_merge([], ...array_column($off, 'tag_ids')))))->log($this->resultHandler, __METHOD__);
        if ($sends->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($sends)], 500);
        }
        /** @var array<int, array<string, true>> $reaches the connection types each tag is sent to */
        $reaches = [];
        foreach ($sends->getValue() as $send) {
            if ($send->sends() && !$send->blocked()) {
                $reaches[$send->tagId][$send->connectionType] = true;
            }
        }
        $sending = 0;
        $types = [];
        foreach ($off as $rule) {
            $reached = array_merge([], ...array_map(static fn(int $tagId): array => $reaches[$tagId] ?? [], $rule['tag_ids']));
            $sending += $reached === [] ? 0 : 1;
            $types += $reached;
        }
        $ordered = array_values(array_filter(
            [...ConnectionRole::MediaManager->types(), ...ConnectionRole::MediaServer->types()],
            static fn(string $type): bool => isset($types[$type]),
        ));

        return Response::json(['ok' => true, 'data' => [
            'rules' => count($off),
            'sending' => $sending,
            'message' => TagConfirm::enableAll(count($off), $sending, $ordered, $search),
        ]]);
    }

    /**
     * POST /ui/tags/rules/enabled, Enable All or Disable All: every rule the pane's search
     * matches, on every page. The rules a reason refuses share one sentence that names the first
     * few, so the notice stays a line however many rules there are.
     */
    public function setAllRulesEnabled(Request $request): Response
    {
        $enabled = $request->getBoolInput('enabled');
        $rules = $this->viewQuery->definitionStates('rules', $request->getStringInput('q'))->log($this->resultHandler, __METHOD__);
        if ($rules->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($rules), true);
        }
        $changed = 0;
        /** @var array<string, list<string>> $refused the names of the rules each reason refused */
        $refused = [];
        foreach ($rules->getValue() as $rule) {
            if ($rule['enabled'] === $enabled) {
                continue;
            }
            $result = $this->titleTagRuleService->setEnabled($rule['id'], $enabled)->log($this->resultHandler, __METHOD__);
            if ($result->isSuccess()) {
                $changed++;
            } else {
                // A rule that would not save names itself, and carries the save's reason as its cause.
                $reason = $result->isInvalidArgumentFailure() ? ($result->getCause() ?? $result) : $result;
                $refused[ReaderMessage::of($reason)][] = $rule['name'];
            }
        }
        $notice = match (true) {
            $changed === 0 && $refused === [] => $enabled ? 'Every rule here is on already.' : 'Every rule here is off already.',
            $changed === 1 => $enabled ? '1 rule is on.' : '1 rule is off.',
            default => CountFormatter::format($changed) . ($enabled ? ' rules are on.' : ' rules are off.'),
        };
        $refusals = [];
        foreach ($refused as $reason => $names) {
            $refusals[] = ListWords::firstAndMore($names) . ($enabled ? ' did not turn on. ' : ' did not turn off. ') . $reason;
        }
        $notice = trim(($changed === 0 && $refusals !== [] ? '' : $notice) . ' ' . implode(' ', $refusals));

        return $this->pane->answer($request, $notice, noticeIsError: $refusals !== []);
    }

    /**
     * The On switch's answer: the row alone, so nothing else in the table moves. A switch that
     * failed answers the pane with the reason instead.
     *
     * @param Result<mixed> $result
     */
    private function switchAnswer(Request $request, string $view, int $id, Result $result): Response
    {
        $row = $result->isSuccess()
            ? $this->viewQuery->definitions($view, id: $id)->log($this->resultHandler, __METHOD__)
            : null;
        $definition = $row !== null && $row->isSuccess() ? ($row->getValue()->rows[0] ?? null) : null;
        if ($definition === null) {
            $message = ReaderMessage::of($row ?? $result);

            return $this->pane->response($request, $message !== '' ? $message : 'The row could not be read.', true)
                ->withHeader('HX-Retarget', '#ttag-pane')
                ->withHeader('HX-Reswap', 'outerHTML');
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/definition-row.php', [
            'row' => $definition,
            'view' => $view,
        ]));
    }

    /** POST /ui/tags/rules/delete */
    public function deleteRule(Request $request): Response
    {
        $result = $this->titleTagRuleService->delete($request->getIntInput('id'))
            ->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? $this->pane->response($request, ReaderMessage::of($result), true)
            : $this->pane->answer($request, 'Rule deleted.');
    }

    /** POST /ui/tags/policies/save */
    public function savePolicy(Request $request): Response
    {
        $result = $this->titleTagPolicyService->save(
            $request->getIntInputOrNull('id'),
            $request->getStringInput('name'),
            $request->getStringInput('policy_type'),
            $request->getBoolInput('enabled', true),
            Cast::toUniquePositiveIntListFromScalarOrArray($request->getBodyParam('tag_ids', [])),
        )->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? $this->dialogError(ReaderMessage::of($result))
            : $this->pane->answer($request, 'Safety policy saved.');
    }

    /** POST /ui/tags/policies/{id}/enabled, the On switch of a policy's row. */
    public function setPolicyEnabled(Request $request): Response
    {
        $result = $this->titleTagPolicyService->setEnabled($request->getIntRoute('id'), $request->getBoolInput('enabled'))
            ->log($this->resultHandler, __METHOD__);

        return $this->switchAnswer($request, 'policies', $request->getIntRoute('id'), $result);
    }

    /** POST /ui/tags/policies/delete */
    public function deletePolicy(Request $request): Response
    {
        $result = $this->titleTagPolicyService->delete($request->getIntInput('id'))
            ->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? $this->pane->response($request, ReaderMessage::of($result), true)
            : $this->pane->answer($request, 'Safety policy deleted.');
    }

    /**
     * GET /ui/tags/export
     *
     * `tag_ids` narrows the file to those tags and what points at them; omit it for
     * the whole configuration. `download=1` asks for a save-as attachment, and without it
     * the body is the same JSON served inline so the Export dialog can show it.
     */
    public function export(Request $request): Response
    {
        $tagIds = Cast::toUniquePositiveIntListFromScalarOrArray($request->getQueryParam('tag_ids', []));
        if ($tagIds === []) {
            // A comma-joined list is friendlier in a URL than tag_ids[]=1&tag_ids[]=2.
            $tagIds = Cast::toUniquePositiveIntListFromScalarOrArray(explode(',', $request->getStringQuery('tag_ids', '')));
        }
        $result = $this->titleTagConfigurationTransfer->export($tagIds)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }
        // The body is the import payload, with no API envelope, so the file round-trips
        // back through /ui/tags/import.
        $response = Response::json($result->getValue());

        return $request->getBoolQuery('download')
            ? $response->withHeader('Content-Disposition', 'attachment; filename="' . self::exportFilename($tagIds) . '"')
            : $response;
    }

    /** @param list<int> $tagIds */
    private static function exportFilename(array $tagIds): string
    {
        return $tagIds === [] ? 'title-tags.json' : 'title-tags-selection.json';
    }

    /**
     * POST /ui/tags/import
     *
     * An import can add tags, groups, rules, policies and app links, so it answers with the
     * open pane, the nav and the cards. A file past {@see ImportLimit::MOST_BYTES} is refused
     * by its size before it is read, as every Import from File is.
     */
    public function import(Request $request): Response
    {
        $json = $request->getStringInput('config_json', '');
        $tooLarge = ImportLimit::refusal(ImportLimit::bytesOf($json), 'tag configuration');
        if ($tooLarge !== null) {
            return $this->dialogError($tooLarge);
        }
        $payload = Cast::toStringKeyedArray(RequestJson::decodeArrayOrEmpty($json));
        $switchedOff = new TitleTagImportSwitchedOff();
        $result = $this->titleTagConfigurationTransfer->import($payload, switchedOff: $switchedOff)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->dialogError(ReaderMessage::of($result));
        }
        $this->publishChange(TitleTagsChangedEvent::forCatalog(), __METHOD__);

        return $this->pane->answer($request, rtrim(ReaderMessage::of($result) . ' ' . self::switchedOffNotice($switchedOff)));
    }

    /** What an import left off and where to turn it on, or an empty string. */
    private static function switchedOffNotice(TitleTagImportSwitchedOff $switchedOff): string
    {
        $quoted = static fn(string $name): string => '"' . $name . '"';
        $rules = array_map($quoted, array_values($switchedOff->rules()));
        $schedules = array_map(
            static fn(string $name): string => $quoted(TitleTagSyncSchedules::nameFor($name)),
            array_values($switchedOff->ownSchedules()),
        );
        $sentences = [];
        if ($rules !== []) {
            $sentences[] = sprintf(
                count($rules) === 1
                    ? NameMark::fromStars('The rule %s arrived turned off, because a file starts no work by itself. Check it on the *Auto Tagging* page of %s, and turn it on there.')
                    : NameMark::fromStars('The rules %s arrived turned off, because a file starts no work by itself. Check each one on the *Auto Tagging* page of %s, and turn it on there.'),
                ListWords::joined($rules),
                AppLink::text(SettingsDestination::Tags),
            );
        }
        if ($schedules !== []) {
            $sentences[] = sprintf(
                count($schedules) === 1
                    ? 'The schedule %s arrived turned off%s. Turn it on in %s.'
                    : 'The schedules %s arrived turned off%s. Turn each one on in %s.',
                ListWords::joined($schedules),
                $rules === [] ? ', because a file starts no work by itself' : ' too',
                AppLink::text(SettingsDestination::SystemSchedules),
            );
        }

        return implode(' ', $sentences);
    }

    /**
     * POST /ui/tags/save
     *
     * The media page's create-tag dialog, which reads the saved tag from the JSON answer
     * and folds it into the title's tag editor.
     */
    public function save(Request $request): Response
    {
        $result = $this->titleTagService->save(
            $request->getIntInputOrNull('id'),
            $request->getStringInput('label'),
            $request->getStringInput('description'),
            $request->getStringInputOrNull('color'),
            $request->getStringInputOrNull('icon'),
            $request->getIntInput('sort_order'),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice(sprintf('tag save failed error="%s"', $result->getMessage()), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 422);
        }
        $tag = $result->getValue();
        $this->publishChange(TitleTagsChangedEvent::forCatalog(), __METHOD__);

        return JsonResponseHeader::apply(Response::json([
            'ok' => true,
            'message' => ReaderMessage::of($result),
            'data' => [
                'tag' => [
                    'id' => $tag->id,
                    'tag_key' => $tag->tagKey,
                    'label' => $tag->label,
                    'description' => $tag->description,
                    'color' => $tag->color,
                    'icon' => $tag->icon,
                ],
            ],
        ]), self::triggerHeader([], true), $this->logger);
    }

    /**
     * GET /ui/tags/delete-preview, the Delete Tag confirm of one tag as `app/confirm` options.
     * It says what the delete removes, or what stops it and where Merge Into goes instead.
     */
    public function deletePreview(Request $request): Response
    {
        $id = $request->getIntInput('id');
        $editor = $this->editorQuery->tag($id)->log($this->resultHandler, __METHOD__);
        if ($editor->isFailure() || $editor->getValue() === null) {
            return Response::json(['ok' => false, 'error' => $editor->isFailure() ? ReaderMessage::of($editor) : 'This tag no longer exists.'], 404);
        }
        $impact = $this->deleteService->impact($editor->getValue()->tag)->log($this->resultHandler, __METHOD__);
        if ($impact->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($impact)], 500);
        }
        if ($impact->getValue()->isBlocked()) {
            return Response::json([
                'ok' => true,
                'blocked' => true,
                'merge_url' => '/partials/tags/editor/' . $id . '/merge',
                'confirm' => TagConfirm::blockedDelete($editor->getValue(), $impact->getValue()),
            ]);
        }

        return Response::json([
            'ok' => true,
            'blocked' => false,
            'confirm' => TagConfirm::delete($editor->getValue(), $impact->getValue()),
        ]);
    }

    /**
     * POST /ui/tags/delete
     *
     * Deletes the tag and answers with the pane it was taken on. `clear_remote` names the
     * links whose app titles lose the tag first. A refusal answers the pane with its reason.
     */
    public function delete(Request $request): Response
    {
        $id = $request->getIntInput('id');
        $clearRemote = array_values(array_filter(
            array_map(intval(...), Cast::toStringList($request->getBodyParam('clear_remote', []), trim: true, dropEmpty: true, unique: true, wrapNonArray: true)),
            static fn(int $linkId): bool => $linkId > 0,
        ));
        if ($clearRemote !== [] && session_status() === PHP_SESSION_ACTIVE) {
            // Clearing the app titles sends the queued removals before the answer.
            session_write_close();
        }
        $result = $this->deleteService->delete($id, $clearRemote)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->pane->response($request, ReaderMessage::of($result), true);
        }
        $this->publishChange(TitleTagsChangedEvent::forCatalog(), __METHOD__);

        return $this->pane->answer($request, ReaderMessage::of($result), true);
    }

    /**
     * POST /ui/tags/workspace/save
     *
     * A tag's workspace, the Media Table opened on the tag with its own columns, styles
     * and view. A tag has at most one, so a save without `workspace_id` updates the tag's
     * existing workspace.
     */
    public function saveWorkspace(Request $request): Response
    {
        $tagKey = $request->getStringInput('tag_key');
        $tag = $this->titleTagRepository->findByKey($tagKey)
            ->log($this->resultHandler, __METHOD__);
        if ($tag->isFailure() || $tag->getValue() === null) {
            return $this->dialogError('Choose an existing title tag.');
        }

        $workspaceId = $request->getStringInputOrNull('workspace_id');
        if ($workspaceId === null) {
            $workspaces = $this->uiPresetRepository->getTagWorkspaces()
                ->log($this->resultHandler, __METHOD__);
            foreach ($workspaces->isSuccess() ? $workspaces->getValue() : [] as $workspace) {
                if (($workspace->config['tag_key'] ?? null) === $tagKey) {
                    $workspaceId = (string) $workspace->id;
                    break;
                }
            }
        }

        $name = trim($request->getStringInput('name'));
        if ($name === '') {
            $name = $tag->getValue()->label . ' Workspace';
        }
        $result = $this->uiPresetRepository->saveTagWorkspace(
            $name,
            $tagKey,
            $request->getStringInputOrNull('column_preset_id'),
            Cast::toStringList($request->getBodyParam('style_preset_ids', []), trim: true, dropEmpty: true, unique: true, wrapNonArray: true),
            $request->getStringInput('workspace_view', 'flat'),
            $workspaceId,
        )->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? $this->dialogError(ReaderMessage::of($result))
            : $this->pane->answer($request, 'Workspace saved.');
    }

    /** POST /ui/tags/workspace/delete */
    public function deleteWorkspace(Request $request): Response
    {
        $result = $this->uiPresetRepository->deleteTagWorkspace(
            $request->getStringInput('workspace_id'),
        )->log($this->resultHandler, __METHOD__);

        return $result->isFailure()
            ? $this->pane->response($request, ReaderMessage::of($result), true)
            : $this->pane->answer($request, 'Workspace deleted.');
    }

    /** GET /partials/title/{id}/tags, the lane a live update or a save refreshes, or the editor for `?edit=1`. */
    public function titleTags(Request $request): Response
    {
        $titleId = $request->getIntRoute('id');
        if ($titleId <= 0) {
            return Response::html(EmptyState::line('Invalid title ID.', Icon::ErrorAlert, error: true), 400);
        }

        return $this->strip->response($titleId, $request->getBoolQuery('file_view'), $request->getBoolQuery('edit'));
    }

    /**
     * POST /ui/title/{id}/tags/save
     *
     * `tag_ids[]` replaces the manual tags. `app_tag_changes` is an optional JSON list of
     * `{connection_id, add, remove, create, send}`, which writes to each app before answering. The
     * `titleAppTagsSaved` trigger carries what each app kept.
     */
    public function saveTitleTags(Request $request): Response
    {
        // The save writes to the apps and sends the queued pushes before it returns, so the
        // lock goes first.
        self::releaseSessionLock();
        $titleId = $request->getIntRoute('id');
        $changes = $this->appTagChanges($request);
        if ($changes->isFailure()) {
            return $this->titleMutationError($request, ReaderMessage::of($changes), 422);
        }
        $result = $this->appTagEditService->save(
            $titleId,
            Cast::toUniquePositiveIntListFromScalarOrArray($request->getBodyParam('tag_ids', [])),
            $changes->getValue(),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->titleMutationError($request, ReaderMessage::of($result), 422);
        }

        $this->publishChange(TitleTagsChangedEvent::forTitles([$titleId]), __METHOD__);
        $trigger = self::triggerHeader([$titleId], false);
        if ($changes->getValue() !== []) {
            $trigger['titleAppTagsSaved'] = $result->getValue()->toArray();
        }

        $outcome = $result->getValue();
        $response = $this->strip->response($titleId, $request->getBoolQuery('file_view'), $outcome->hasProblems(), $outcome);
        if ($outcome->hasProblems()) {
            $response = $response->withHeader('HX-Retarget', '#title-tag-dialog-mount')->withHeader('HX-Reswap', 'innerHTML');
        }

        return JsonResponseHeader::apply($response, $trigger, $this->logger);
    }

    /**
     * The Save form's app tag changes, or none when the field is absent or blank.
     *
     * @return Result<list<AppTagChange>>
     */
    private function appTagChanges(Request $request): Result
    {
        $raw = trim($request->getStringInput('app_tag_changes'));
        if ($raw === '') {
            return Result::successWithArray([]);
        }
        $decoded = RequestJson::decodeValue($raw, $jsonError);
        if ($jsonError !== null) {
            return Result::invalidArgumentFailure('Connection tag changes must be a JSON list.');
        }

        return AppTagChange::listFromPayload($decoded);
    }

    /** POST /ui/title/{id}/tags/exclude-rule */
    public function excludeRuleForTitle(Request $request): Response
    {
        $titleId = $request->getIntRoute('id');
        $result = $this->titleTagRuleService->setExclusion(
            $request->getIntInput('rule_id'),
            $titleId,
            true,
            'Excluded from the media panel',
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->titleMutationError($request, ReaderMessage::of($result), 422);
        }
        $this->publishChange(TitleTagsChangedEvent::forTitles([$titleId]), __METHOD__);
        return JsonResponseHeader::apply($this->titleTags($request->withRouteParams(['id' => (string) $titleId])), self::triggerHeader([$titleId], false), $this->logger);
    }

    /** POST /ui/title/{id}/tags/hide */
    public function hideAppTagForTitle(Request $request): Response
    {
        return $this->setAppTagExclusion($request, true);
    }

    /** POST /ui/title/{id}/tags/show */
    public function showAppTagForTitle(Request $request): Response
    {
        return $this->setAppTagExclusion($request, false);
    }

    /** Answers a visibility change with the strip and the title refresh event. */
    private function setAppTagExclusion(Request $request, bool $excluded): Response
    {
        $titleId = $request->getIntRoute('id');
        $result = $this->mappingExclusions->setExclusion(
            $request->getIntInput('mapping_id'),
            $titleId,
            $excluded,
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return $this->titleMutationError($request, ReaderMessage::of($result), 422);
        }

        $this->publishChange(TitleTagsChangedEvent::forTitles([$titleId]), __METHOD__);
        return JsonResponseHeader::apply($this->titleTags($request->withRouteParams(['id' => (string) $titleId])), self::triggerHeader([$titleId], false), $this->logger);
    }

    /** A dialog's save that failed. htmx swaps no 4xx, so the dialog shows the reason in its footer. */
    private function dialogError(string $message): Response
    {
        $this->logger->notice(sprintf('dialog save failed error="%s"', $message), LogCategory::forClass(self::class));

        return Response::json(['ok' => false, 'error' => $message], 422);
    }

    private function titleMutationError(Request $request, string $message, int $status): Response
    {
        $this->logger->log($status >= 500 ? LogLevel::Warning : LogLevel::Notice, sprintf('title mutation failed status=%d error="%s"', $status, $message), LogCategory::forClass(self::class));
        if ($request->wantsJson()) {
            return Response::json(['ok' => false, 'error' => $message], $status);
        }

        return Response::html(
            EmptyState::line($message, Icon::ErrorAlert, error: true),
            $status,
        );
    }

    private function publishChange(TitleTagsChangedEvent $event, string $context): void
    {
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), $event)
            ->log($this->resultHandler, $context);
    }

    /**
     * The presets a workspace picks from, as `{id, label}`. A failed read offers none.
     *
     * @param Result<array<mixed>> $state
     * @return list<array{id: string, label: string}>
     */
    private static function presetOptions(Result $state): array
    {
        $presets = $state->isSuccess() ? ($state->getValue()['presets'] ?? []) : [];
        $options = [];
        foreach (is_array($presets) ? $presets : [] as $preset) {
            if ($preset instanceof UiPreset) {
                $options[] = ['id' => (string) $preset->id, 'label' => $preset->name, 'hidden' => $preset->isHidden];
            }
        }
        // The sort is stable, so the hidden presets go last and the rest keep their order.
        usort($options, static fn(array $a, array $b): int => $a['hidden'] <=> $b['hidden']);

        return $options;
    }

    /** @param list<int> $mediaTitleIds
     * @return array<string, mixed>
     */
    private static function triggerHeader(array $mediaTitleIds, bool $catalogChanged): array
    {
        return [
            'titleTagsChanged' => [
                'media_title_ids' => $mediaTitleIds,
                'catalog_changed' => $catalogChanged,
            ],
        ];
    }

    /**
     * PHP holds one flock per session for the whole request, so a synchronous
     * full-catalog rule run would freeze every other tab of the same browser until it
     * finishes. The lock is released before heavy work. The CSRF token is already
     * validated, later code only reads $_SESSION, and
     * {@see \App\Web\Security\CsrfService::ensureSessionToken()} will find the
     * existing token without needing a write.
     */
    private static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
