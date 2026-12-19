<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\Models\TagGroup;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\TagGroupService;
use App\Library\TitleTags\TitleTagService;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\JsonResponseHeader;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\StatusCallout;
use App\Web\Query\TagEditorQuery;
use App\Web\Query\TagEditorTag;
use App\Web\Query\TagViewLink;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The tag editor and the group dialog of the Title Tags page, both rendered into
 * `#ctx-dialog-anchor`.
 *
 * The editor's own fields save with Save. Its links act at once, because linking pulls the
 * app's titles and unlinking removes them, so each link action answers with the link section
 * alone and the page's islands refresh behind the dialog. A save that closes a dialog answers
 * with an empty body, which empties the anchor.
 */
final class TitleTagEditorController
{
    /** The event every island of the page refreshes on. */
    private const string REFRESH_EVENT = 'title-tags-refresh';

    public function __construct(
        private readonly TagEditorQuery $editorQuery,
        private readonly TitleTagService $tagService,
        private readonly TagGroupService $groupService,
        private readonly TagLinkService $linkService,
        private readonly TagReviewService $reviewService,
        private readonly TagSyncSettingsService $settingsService,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercurePublisher $mercurePublisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /partials/tags/editor, with `id` for an existing tag and none for a new one. A new
     * tag opened from a group's pane names that group in `group` and starts in it.
     */
    public function editor(Request $request): Response
    {
        $id = $request->getIntQuery('id');
        $group = $request->getIntQuery('group');

        return $this->renderEditor($id, $id <= 0 && $group > 0 ? ['group_id' => $group] : []);
    }

    /** GET /partials/tags/titles */
    public function titlesDialog(Request $request): Response
    {
        $id = $request->getIntQuery('id');
        $editor = $this->editorQuery->tag($id)->log($this->resultHandler, __METHOD__);
        if ($editor->isFailure() || $editor->getValue() === null) {
            return Response::html($this->dialogError('This tag no longer exists.'));
        }
        $titles = $this->editorQuery->titles($id)->log($this->resultHandler, __METHOD__);
        if ($titles->isFailure()) {
            return Response::html($this->dialogError('Could not load the titles. ' . ReaderMessage::of($titles)));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/tag-titles.php', [
            'tag' => $editor->getValue()->tag,
            'titles' => $titles->getValue(),
            'totalTitles' => $editor->getValue()->titleCount,
        ]));
    }

    /**
     * POST /ui/tags/editor/save
     *
     * Saves the name, color, icon, description and group. The dialog closes on success, and
     * a refusal renders it again with the values as posted and the reason.
     */
    public function save(Request $request): Response
    {
        $id = $request->getIntInput('id');
        $posted = [
            'label' => $request->getStringInput('label'),
            'color' => $request->getStringInput('color'),
            'icon' => $request->getStringInput('icon'),
            'description' => $request->getStringInput('description'),
            'group_id' => $request->getIntInput('group_id'),
            'follow_group_color' => $request->getBoolInput('follow_group_color'),
            'follow_group_icon' => $request->getBoolInput('follow_group_icon'),
        ];
        if (array_key_exists('show_in_media_panel', $request->getBodyParams())) {
            $value = $request->getStringInput('show_in_media_panel');
            if (!in_array($value, ['0', '1'], true)) {
                return $this->renderEditor($id, $posted, NameMark::fromStars('Choose *Shown* or *Hidden* for *Media Panel*.'));
            }
            $posted['show_in_media_panel'] = $value === '1';
        }
        if ($posted['group_id'] <= 0) {
            $posted['follow_group_color'] = false;
            $posted['follow_group_icon'] = false;
        }
        $sortOrder = 0;
        $currentGroup = null;
        if ($id > 0) {
            $current = $this->editorQuery->tag($id)->log($this->resultHandler, __METHOD__);
            if ($current->isFailure() || $current->getValue() === null) {
                return $this->renderEditor($id, $posted, $current->isFailure() ? ReaderMessage::of($current) : 'The tag no longer exists.');
            }
            $sortOrder = $current->getValue()->tag->sortOrder;
            $currentGroup = $current->getValue()->tag->groupId;
        }

        $saved = $this->tagService->save(
            $id > 0 ? $id : null,
            $posted['label'],
            $posted['description'],
            $posted['color'],
            $posted['icon'],
            $sortOrder,
            followGroupColor: $posted['follow_group_color'],
            followGroupIcon: $posted['follow_group_icon'],
            showInMediaPanel: $posted['show_in_media_panel'] ?? null,
        )->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->renderEditor($id, $posted, ReaderMessage::of($saved));
        }
        $tagId = $saved->getValue()->id;
        $groupId = $posted['group_id'] > 0 ? $posted['group_id'] : null;
        if ($groupId !== $currentGroup) {
            $grouped = $this->groupService->setGroup([$tagId], $groupId)->log($this->resultHandler, __METHOD__);
            if ($grouped->isFailure()) {
                return $this->renderEditor($tagId, $posted, 'The tag was saved, but its group was not. ' . ReaderMessage::of($grouped));
            }
        }

        return $this->closed();
    }

    /** POST /ui/tags/editor/{id}/archive */
    public function archive(Request $request): Response
    {
        $id = $request->getIntRoute('id');
        $archived = $this->tagService->setArchived($id, true)->log($this->resultHandler, __METHOD__);
        if ($archived->isFailure()) {
            return $this->renderEditor($id, [], ReaderMessage::of($archived));
        }

        return $this->closed();
    }

    /** GET /partials/tags/editor/{id}/merge, the step that picks the tag to merge into. */
    public function mergeStep(Request $request): Response
    {
        return $this->renderMerge($request->getIntRoute('id'));
    }

    /** POST /ui/tags/editor/{id}/merge */
    public function merge(Request $request): Response
    {
        $id = $request->getIntRoute('id');
        $targetId = $request->getIntInput('target_id');
        if ($targetId <= 0) {
            $this->logger->notice(sprintf('tag merge refused source=%d: no target', $id), LogCategory::forClass(self::class));
            return $this->renderMerge($id, 'Choose the tag to merge into.');
        }
        $merged = $this->tagService->merge($id, $targetId)->log($this->resultHandler, __METHOD__);
        if ($merged->isFailure()) {
            return $this->renderMerge($id, ReaderMessage::of($merged));
        }

        return $this->closed();
    }

    /**
     * GET /partials/tags/editor/{id}/links
     *
     * The link section, with `connection` naming the connection a new link is being made on and
     * `replace` the held link of that connection the new one takes the place of.
     */
    public function links(Request $request): Response
    {
        return $this->renderLinks(
            $request->getIntRoute('id'),
            addConnectionId: $request->getIntQuery('connection'),
            adding: $request->getBoolQuery('add'),
            replacesMappingId: $request->getIntQuery('replace'),
        );
    }

    /**
     * POST /ui/tags/editor/{id}/links
     *
     * Sets a link's direction when `mapping_id` names one, and links a new app tag from
     * `connection_id`, `remote_name` and `direction` otherwise. `replaces_mapping_id` names a held
     * link of the tag that the new link takes the place of.
     */
    public function saveLink(Request $request): Response
    {
        $tagId = $request->getIntRoute('id');
        $mappingId = $request->getIntInput('mapping_id');
        $direction = $request->getStringInput('direction');
        if ($mappingId > 0) {
            $link = $this->linkOf($tagId, $mappingId);
            if ($link->isFailure()) {
                return $this->renderLinks($tagId, error: ReaderMessage::of($link));
            }
            $changed = $this->linkService->setDirection($mappingId, $direction)->log($this->resultHandler, __METHOD__);
            if ($changed->isFailure()) {
                return $this->renderLinks($tagId, error: ReaderMessage::of($changed));
            }

            return $this->changed($this->renderLinks($tagId, notice: $direction === 'bidirectional'
                ? 'Both ways. The next sync adds it in the linked connection to the titles that have it here.'
                : 'Pull only. The link writes nothing to the linked connection.'));
        }

        $connectionId = $request->getIntInput('connection_id');
        $replaces = $request->getIntInput('replaces_mapping_id');
        $linked = $this->linkService->link($tagId, $connectionId, $request->getStringInput('remote_name'), $direction, $replaces)
            ->log($this->resultHandler, __METHOD__);
        if ($linked->isFailure()) {
            return $this->renderLinks($tagId, addConnectionId: $connectionId, adding: true, error: ReaderMessage::of($linked), replacesMappingId: $replaces);
        }
        $outcome = $linked->getValue();
        $notice = $outcome['creates_remote']
            ? sprintf('Linked. %s is created in the linked connection with the first title that has it here.', $outcome['remote_name'])
            : sprintf('Linked. %s pulled.', self::titles($outcome['added']));

        return $this->changed($this->renderLinks($tagId, notice: $notice));
    }

    /**
     * POST /ui/tags/editor/{id}/links/keep
     *
     * Keeps the held link `mapping_id` under `name`, the name its app showed in the editor.
     */
    public function keepLink(Request $request): Response
    {
        $tagId = $request->getIntRoute('id');
        $mappingId = $request->getIntInput('mapping_id');
        $link = $this->linkOf($tagId, $mappingId);
        if ($link->isFailure()) {
            return $this->renderLinks($tagId, error: ReaderMessage::of($link));
        }
        $kept = $this->linkService->keepName($mappingId, $request->getStringInput('name'))->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return $this->renderLinks($tagId, error: ReaderMessage::of($kept));
        }

        return $this->changed($this->renderLinks($tagId, notice: sprintf(
            'Kept as %s. %s pulled, %s removed.',
            $request->getStringInput('name'),
            self::titles($kept->getValue()['added']),
            CountFormatter::format($kept->getValue()['removed']),
        )));
    }

    /**
     * POST /ui/tags/editor/{id}/unlink
     *
     * Unlinks one app tag through the review service, which remembers it as unlinked so the
     * next sync does not bring it back. `clear_remote` also removes the tag from the app's
     * titles, which only a link that pushes may do.
     */
    public function unlink(Request $request): Response
    {
        $tagId = $request->getIntRoute('id');
        $mappingId = $request->getIntInput('mapping_id');
        $link = $this->linkOf($tagId, $mappingId);
        if ($link->isFailure()) {
            return $this->renderLinks($tagId, error: ReaderMessage::of($link));
        }
        $unlinked = $this->reviewService->unlink(
            $link->getValue()->connectionId,
            $link->getValue()->remoteKey,
            $request->getBoolInput('clear_remote'),
        )->log($this->resultHandler, __METHOD__);
        if ($unlinked->isFailure()) {
            return $this->renderLinks($tagId, error: ReaderMessage::of($unlinked));
        }

        return $this->changed($this->renderLinks($tagId, notice: 'Connection tag unlinked.'));
    }

    /**
     * GET /partials/tags/group-editor, with `id` for an existing group and none for a new one.
     * `return[...]` holds the unsaved fields of a tag editor whose New Group opened it, which the
     * dialog carries back to that editor.
     */
    public function groupEditor(Request $request): Response
    {
        return $this->renderGroup(
            $request->getIntQuery('id'),
            selectedTagIds: self::tagIds($request),
            returnTag: self::returnTag($request->getQueryParam('return')),
        );
    }

    /**
     * POST /ui/tags/groups/back
     *
     * Cancel in a group dialog that a tag editor's New Group opened: the editor again, with
     * its unsaved fields and the group it had before.
     */
    public function backToTag(Request $request): Response
    {
        $returnTag = self::returnTag($request->getBodyParam('return'));
        if ($returnTag === null) {
            return $this->closed();
        }

        return $this->renderEditor($returnTag['id'], $returnTag['posted']);
    }

    /** POST /ui/tags/groups/save */
    public function saveGroup(Request $request): Response
    {
        $id = $request->getIntInput('id');
        $filters = $request->getInputParam('filters', []);
        $filters = is_array($filters) ? array_values(array_filter(
            $filters,
            static fn(mixed $row): bool => is_array($row) && trim(is_string($row['value'] ?? null) ? $row['value'] : '') !== '',
        )) : [];
        $posted = ['name' => $request->getStringInput('name'), 'color' => $request->getStringInput('color'),
            'icon' => $request->getStringInput('icon'), 'filters' => $filters];
        $selectedTagIds = self::tagIds($request);
        $returnTag = self::returnTag($request->getBodyParam('return'));
        $saved = $this->groupService->save($id > 0 ? $id : null, $posted['name'], $posted['color'], $filters, $posted['icon'])
            ->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $this->renderGroup($id, $posted, ReaderMessage::of($saved), $selectedTagIds, $returnTag);
        }
        if ($returnTag !== null) {
            return $this->changed($this->renderEditor($returnTag['id'], ['group_id' => $saved->getValue()->id] + $returnTag['posted']));
        }
        if ($selectedTagIds !== []) {
            $assigned = $this->groupService->setGroup($selectedTagIds, $saved->getValue()->id)
                ->log($this->resultHandler, __METHOD__);
            if ($assigned->isFailure()) {
                return $this->renderGroup($saved->getValue()->id, $posted, ReaderMessage::of($assigned), $selectedTagIds);
            }
        }

        return $this->closed();
    }

    /**
     * POST /ui/tags/groups/delete
     *
     * Deletes a group and leaves its tags ungrouped. The dialog closes and the page stays, and
     * the refresh it triggers draws the nav and the pane again in place, where a pane that showed
     * the group shows Ungrouped, as {@see \App\Web\Presenters\TagPaneIsland::render()} says.
     */
    public function deleteGroup(Request $request): Response
    {
        $id = $request->getIntInput('id');
        $deleted = $this->groupService->delete($id)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $this->renderGroup($id, [], ReaderMessage::of($deleted));
        }

        return $this->closed();
    }

    /**
     * The editor, for an existing tag or a new one, with the values a refused save posted.
     *
     * @param array{label?: string, color?: string, icon?: string, description?: string, group_id?: int, follow_group_color?: bool, follow_group_icon?: bool, show_in_media_panel?: bool} $posted
     */
    private function renderEditor(int $id, array $posted = [], string $error = ''): Response
    {
        $editor = null;
        if ($id > 0) {
            $loaded = $this->editorQuery->tag($id)->log($this->resultHandler, __METHOD__);
            if ($loaded->isFailure()) {
                return Response::html($this->dialogError('Could not open the tag. ' . ReaderMessage::of($loaded)));
            }
            $editor = $loaded->getValue();
            if ($editor === null) {
                return Response::html($this->dialogError('This tag no longer exists.'));
            }
        }
        $groups = $this->groupService->listGroups()->log($this->resultHandler, __METHOD__);

        return Response::html($this->viewRenderer->render('partials/settings/tags/tag-editor.php', [
            'editor' => $editor,
            'groups' => $groups->isSuccess() ? $groups->getValue() : [],
            'posted' => $posted,
            'error' => $error,
            'linksHtml' => $editor === null ? '' : $this->linksHtml($editor),
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    private function renderMerge(int $id, string $error = ''): Response
    {
        $loaded = $this->editorQuery->tag($id)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure() || $loaded->getValue() === null) {
            return Response::html($this->dialogError('This tag no longer exists.'));
        }
        $targets = $this->editorQuery->mergeTargets($id)->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure()) {
            return Response::html($this->dialogError('Could not list the tags to merge into. ' . ReaderMessage::of($targets)));
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/tag-merge.php', [
            'editor' => $loaded->getValue(),
            'targets' => $targets->getValue(),
            'error' => $error,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    private function renderLinks(
        int $tagId,
        int $addConnectionId = 0,
        bool $adding = false,
        string $notice = '',
        string $error = '',
        int $replacesMappingId = 0,
    ): Response {
        $loaded = $this->editorQuery->tag($tagId)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure() || $loaded->getValue() === null) {
            return Response::html(StatusCallout::error('This tag no longer exists.'));
        }

        return Response::html($this->linksHtml($loaded->getValue(), $addConnectionId, $adding, $notice, $error, true, $replacesMappingId));
    }

    /** The link section of one tag's editor, rendered. */
    private function linksHtml(
        TagEditorTag $editor,
        int $addConnectionId = 0,
        bool $adding = false,
        string $notice = '',
        string $error = '',
        bool $withTitles = false,
        int $replacesMappingId = 0,
    ): string {
        $connections = $this->settingsService->connections()->log($this->resultHandler, __METHOD__);
        $choices = [];
        $addConnection = null;
        if ($connections->isSuccess()) {
            foreach ($connections->getValue() as $connection) {
                if ($connection->connectionId === $addConnectionId) {
                    $addConnection = $connection;
                }
            }
        }
        if ($addConnection !== null) {
            $loaded = $this->editorQuery->linkChoices($addConnection->connectionId, $addConnection->type)
                ->log($this->resultHandler, __METHOD__);
            $choices = $loaded->isSuccess() ? $loaded->getValue() : [];
        }

        return $this->viewRenderer->render('partials/settings/tags/tag-editor-links.php', [
            'editor' => $editor,
            'connections' => $connections->isSuccess() ? $connections->getValue() : [],
            'adding' => $adding || $addConnection !== null,
            'addConnection' => $addConnection,
            'choices' => $choices,
            'notice' => $notice,
            'error' => $error,
            'withTitles' => $withTitles,
            'replaces' => self::heldLinkOf($editor, $replacesMappingId, $addConnection),
        ]);
    }

    /**
     * The group dialog, with the values a refused save posted.
     *
     * @param array{name?: string, color?: string, filters?: array<int|string, mixed>} $posted
     * @param list<int> $selectedTagIds
     * @param array{id: int, posted: array<string, mixed>, fields: array<string, string>}|null $returnTag
     */
    private function renderGroup(int $id, array $posted = [], string $error = '', array $selectedTagIds = [], ?array $returnTag = null): Response
    {
        $group = null;
        $tagCount = 0;
        if ($id > 0) {
            $found = $this->groupService->findById($id)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure() || $found->getValue() === null) {
                return Response::html($this->dialogError('This group no longer exists.'));
            }
            $group = $found->getValue();
            $counts = $this->groupService->counts()->log($this->resultHandler, __METHOD__);
            $tagCount = $counts->isSuccess() ? $counts->getValue()->tagCount($id) : 0;
        }

        return Response::html($this->viewRenderer->render('partials/settings/tags/group-editor.php', [
            'group' => $group,
            'storedFilters' => $group === null || isset($posted['filters']) ? [] : $this->groupFilters($group),
            'tagCount' => $tagCount,
            'posted' => $posted,
            'error' => $error,
            'selectedTagIds' => $selectedTagIds,
            'returnFields' => $returnTag['fields'] ?? null,
            'csrfToken' => $this->csrfService->ensureSessionToken(),
        ]));
    }

    /**
     * The tag editor fields a New Group carries, read back as the editor's posted values. Only
     * the fields the editor has are kept, each as text.
     *
     * @return array{id: int, posted: array{label?: string, color?: string, icon?: string, description?: string, group_id?: int, follow_group_color?: bool, follow_group_icon?: bool, show_in_media_panel?: bool}, fields: array<string, string>}|null
     */
    private static function returnTag(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $fields = [];
        foreach (['id', 'label', 'description', 'color', 'icon', 'group_id', 'follow_group_color', 'follow_group_icon', 'show_in_media_panel'] as $key) {
            if (isset($raw[$key]) && is_scalar($raw[$key])) {
                $fields[$key] = (string) $raw[$key];
            }
        }
        $posted = [
            'label' => $fields['label'] ?? '',
            'description' => $fields['description'] ?? '',
            'color' => $fields['color'] ?? '',
            'icon' => $fields['icon'] ?? '',
            'group_id' => max(0, (int) ($fields['group_id'] ?? 0)),
            'follow_group_color' => ($fields['follow_group_color'] ?? '') === '1',
            'follow_group_icon' => ($fields['follow_group_icon'] ?? '') === '1',
        ];
        if (in_array($fields['show_in_media_panel'] ?? null, ['0', '1'], true)) {
            $posted['show_in_media_panel'] = $fields['show_in_media_panel'] === '1';
        }

        return ['id' => max(0, (int) ($fields['id'] ?? 0)), 'posted' => $posted, 'fields' => $fields];
    }

    /** @return array<int|string, mixed> */
    private function groupFilters(TagGroup $group): array
    {
        $result = TagGroupService::joinFilters($group)->log($this->resultHandler, __METHOD__);
        return $result->isSuccess() ? $result->getValue() : [];
    }

    /** @return list<int> */
    private static function tagIds(Request $request): array
    {
        $raw = $request->getInputParam('tag_ids', []);
        $ids = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[] = $id;
            }
        }

        return Cast::toUniquePositiveIntList($ids);
    }

    /**
     * The link `$mappingId` of tag `$tagId`, refused when it belongs to another tag.
     *
     * @return Result<\App\Web\Query\TagViewLink>
     */
    private function linkOf(int $tagId, int $mappingId): Result
    {
        $loaded = $this->editorQuery->tag($tagId)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return $loaded;
        }
        $editor = $loaded->getValue();
        foreach ($editor === null ? [] : $editor->links as $link) {
            if ($link->id === $mappingId) {
                return Result::successWithObject($link);
            }
        }
        $this->logger->notice(sprintf('tag editor link refused tag=%d mapping=%d', $tagId, $mappingId), LogCategory::forClass(self::class));

        return Result::invalidArgumentFailure('This link changed. Open the tag again.');
    }

    /** The held link of the tag on the connection a new link is being made on, which it replaces. */
    private static function heldLinkOf(TagEditorTag $editor, int $mappingId, ?TagSyncConnection $connection): ?TagViewLink
    {
        foreach ($editor->links as $link) {
            if ($link->id === $mappingId && $link->isHeld() && $link->connectionId === $connection?->connectionId) {
                return $link;
            }
        }

        return null;
    }

    /** An empty answer that closes the dialog, and the refresh of the page behind it and of every other tab. */
    private function closed(): Response
    {
        return $this->changed(Response::html(''));
    }

    /**
     * Refreshes this tab's islands through the trigger and every other open tab through the
     * hub, since the change reaches them no other way.
     */
    private function changed(Response $response): Response
    {
        $this->publishChange();

        return JsonResponseHeader::apply($response, [self::REFRESH_EVENT => null], $this->logger);
    }

    private function publishChange(): void
    {
        $this->mercurePublisher->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forCatalog())
            ->log($this->resultHandler, __METHOD__);
    }

    private function dialogError(string $message): string
    {
        return $this->viewRenderer->render('partials/settings/tags/dialog-error.php', ['message' => $message]);
    }

    private static function titles(int $count): string
    {
        return CountFormatter::withNoun($count, 'title', 'titles');
    }
}
