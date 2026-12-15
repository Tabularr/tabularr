<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\Result;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UnicodeLower;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\State\TitleTagSendStatus;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\Web\Query\AppTagWarningSource;
use App\Web\Query\TitleAppTagEditorLink;
use App\Web\Query\TitleAppTagEditorQuery;
use App\Web\Query\TitleAppTagEditorTag;

/**
 * Builds the app sections and saved outcome of one title's tag editor from stored data.
 *
 * Each section carries the connection's links by the tag here they belong to, and how many of
 * the connection's titles have each tag here, so a tag here typed or picked in the section is
 * offered as that tag, and a send that links it says how many titles the link reaches. `save_sends`
 * is how many other titles a Save sends a new link's tag to, so the editor can say that the next
 * Sync Title Tags run sends it to the rest.
 *
 * @phpstan-type EditorLink array{mapping_id: int, tag_id: int, direction: string, enabled: bool, hidden: bool}
 * @phpstan-type HideChoice array{mapping_id: int, warnings: list<string>}
 * @phpstan-type EditorOption array{remote_key: string, remote_name: string, label: string, color: string, icon: string, current: bool, linked_tag: int|null, links: list<EditorLink>, add_warnings: list<string>, remove_warnings: list<string>, hide: list<HideChoice>}
 * @phpstan-type HiddenTag array{mapping_id: int, remote_key: string, label: string, color: string, icon: string}
 * @phpstan-type RefusedPush array{mapping_id: int, operation: string, copy: bool, reason: string, remote_key: string, label: string, message: string}
 * @phpstan-type WaitingSend array{mapping_id: int, operation: string, sent: bool, remote_key: string, label: string, message: string}
 * @phpstan-type TagLink array{tag_id: int, remote_name: string, both_ways: bool, hidden: bool}
 * @phpstan-type TagTitles array{tag_id: int, titles: int}
 * @phpstan-type EditorSection array{connection_id: int, name: string, type: string, tag_noun: string, normalize_names: bool, current_tags: list<EditorOption>, options: list<EditorOption>, hidden_tags: list<HiddenTag>, refused_pushes: list<RefusedPush>, waiting_sends: list<WaitingSend>, settings_url: string, note: string, tag_links: list<TagLink>, tag_titles: list<TagTitles>, save_sends: int}
 * @phpstan-type EditorResult array{connection_id: int, connection_name: string, tag_key: string, tag_label: string, operation: string, status: string, message: string, rule_names: list<string>, created: bool, text: string, settings_url: string, hide: list<HideChoice>}
 * @phpstan-type EditorConfig array{connections: list<EditorSection>, results: list<EditorResult>, mapping_ids: list<int>}
 */
final readonly class TitleAppTagEditor
{
    public function __construct(
        private TitleAppTagEditorQuery $query,
        private TagSyncSettingsRepository $settings,
        private RemoteTagGatewayRegistry $gateways,
        private TitleTagMappingExclusionRepository $exclusions,
        private TitleTagSendStatus $sendStatus,
        private AppTagWarningPresenter $warnings,
        private ConnectionRegistry $connections,
        private MediaManagerDeepLinks $deepLinks,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<EffectiveTitleTag> $effective
     * @return Result<EditorConfig>
     */
    public function config(int $titleId, array $effective, ?TitleAppTagEditOutcome $outcome = null): Result
    {
        $reaching = $this->query->reachingIds($titleId)->log($this->resultHandler, __METHOD__);
        if ($reaching->isFailure()) {
            return $reaching;
        }
        $connections = $this->settings->listConnections($this->gateways->types())->log($this->resultHandler, __METHOD__);
        if ($connections->isFailure()) {
            return $connections;
        }
        $hidden = $this->exclusions->mappingIdsForTitle($titleId)->log($this->resultHandler, __METHOD__);
        if ($hidden->isFailure()) {
            return $hidden;
        }
        $sends = $this->sendStatus->sendsForTitle($titleId)->log($this->resultHandler, __METHOD__);
        if ($sends->isFailure()) {
            return $sends;
        }

        $byId = [];
        $links = [];
        $tags = [];
        $counts = [];
        foreach ($connections->getValue() as $connection) {
            if (!in_array($connection->connectionId, $reaching->getValue(), true)) {
                continue;
            }
            $server = ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer;
            $readLinks = $this->query->links($connection->connectionId, $server)->log($this->resultHandler, __METHOD__);
            if ($readLinks->isFailure()) {
                return $readLinks;
            }
            $readTags = $this->query->tags($titleId, $connection->connectionId, $server)->log($this->resultHandler, __METHOD__);
            if ($readTags->isFailure()) {
                return $readTags;
            }
            $readCounts = $this->query->tagTitleCounts($connection->connectionId, $server)->log($this->resultHandler, __METHOD__);
            if ($readCounts->isFailure()) {
                return $readCounts;
            }
            $byId[$connection->connectionId] = $connection;
            $links = [...$links, ...$readLinks->getValue()];
            $tags[$connection->connectionId] = $readTags->getValue();
            $counts[$connection->connectionId] = $readCounts->getValue();
        }

        // Indexed once, because comparing a catalog of hundreds of labels with every link costs
        // more than all of the editor's queries together.
        $byKey = [];
        $byTag = [];
        foreach ($links as $link) {
            $byTag[$link->tag->id][] = $link;
            foreach ($link->values as $value) {
                $byKey[$link->connectionId][self::key($value, $byId[$link->connectionId])][$link->id] = $link;
            }
        }
        $heldLinkIds = [];
        foreach ($tags as $connectionId => $connectionTags) {
            foreach ($connectionTags as $tag) {
                foreach ($tag->current ? $byKey[$connectionId][self::key($tag->key, $byId[$connectionId])] ?? [] : [] as $link) {
                    $heldLinkIds[$link->id] = true;
                }
            }
        }
        $sections = [];
        foreach ($byId as $connectionId => $connection) {
            $url = $this->settingsUrl($connection)->log($this->resultHandler, __METHOD__);
            if ($url->isFailure()) {
                return $url;
            }
            // Read once for the whole catalog, which runs to hundreds of tags on a media server.
            $warnings = $this->warnings->forConnection($connection)->log($this->resultHandler, __METHOD__);
            if ($warnings->isFailure()) {
                return $warnings;
            }
            $options = [];
            foreach ($tags[$connectionId] as $tag) {
                $matched = array_values($byKey[$connectionId][self::key($tag->key, $connection)] ?? []);
                $options[] = $this->option($connection, $tag, $warnings->getValue()[$tag->key] ?? [], $matched, $byTag, $hidden->getValue(), $byId, $effective, $heldLinkIds);
            }
            $hiddenTags = [];
            foreach ($links as $link) {
                if ($link->connectionId !== $connectionId || !in_array($link->id, $hidden->getValue(), true)) {
                    continue;
                }
                $hiddenTags[] = ['mapping_id' => $link->id, 'remote_key' => $link->remoteKey,
                    'label' => $link->tag->label, 'color' => $link->tag->color ?? '', 'icon' => $link->tag->icon ?? ''];
            }
            $refusedLines = [];
            $waitingLines = [];
            foreach ($sends->getValue() as $send) {
                foreach ($links as $link) {
                    if ($link->id !== $send['mapping_id'] || $link->connectionId !== $connectionId || !$link->enabled) {
                        continue;
                    }
                    $remoteKey = $link->remoteKey;
                    foreach ($tags[$connectionId] as $tag) {
                        if (isset($byKey[$connectionId][self::key($tag->key, $connection)][$link->id])) {
                            $remoteKey = $tag->key;
                            break;
                        }
                    }
                    $adds = $send['operation'] === 'add';
                    if (in_array($send['state'], ['waiting', 'sent'], true)) {
                        $waitingLines[] = ['mapping_id' => $link->id, 'operation' => $send['operation'], 'sent' => $send['state'] === 'sent',
                            'remote_key' => $remoteKey, 'label' => $link->tag->label,
                            'message' => $send['state'] === 'sent'
                                ? sprintf('%s was sent to %s, which has not confirmed it yet.', $adds ? 'Adding ' . $link->tag->label : 'Removing ' . $link->tag->label, $connection->name)
                                : sprintf('%s waits to be %s in %s.', $link->tag->label, $adds ? 'added' : 'removed', $connection->name)];
                        continue;
                    }
                    $copy = $send['state'] === 'copy';
                    $refusedLines[] = ['mapping_id' => $link->id, 'operation' => $send['operation'], 'copy' => $copy, 'reason' => $send['reason'],
                        'remote_key' => $remoteKey, 'label' => $link->tag->label,
                        'message' => $copy ? $send['reason'] : sprintf(
                            '%s %s %s %s each time it was sent. Tabularr sends it again once it changes here.',
                            $connection->name,
                            $adds ? 'removed' : 'added',
                            $link->tag->label,
                            $adds ? 'again' : 'back',
                        )];
                }
            }
            $tagLinks = [];
            foreach ($links as $link) {
                if ($link->connectionId === $connectionId) {
                    $tagLinks[] = ['tag_id' => $link->tag->id, 'remote_name' => $link->remoteName !== '' ? $link->remoteName : $link->remoteKey,
                        'both_ways' => $link->enabled && $link->direction === 'bidirectional', 'hidden' => in_array($link->id, $hidden->getValue(), true)];
                }
            }
            $tagTitles = [];
            foreach ($counts[$connectionId] as $tagId => $titles) {
                $tagTitles[] = ['tag_id' => $tagId, 'titles' => $titles];
            }
            $noun = ConnectionTypes::find($connection->type)->tagNoun ?? 'tag';
            $sections[] = ['connection_id' => $connectionId, 'name' => $connection->name, 'type' => $connection->type,
                'tag_noun' => $noun, 'normalize_names' => ConnectionRole::forType($connection->type) === ConnectionRole::MediaManager,
                'current_tags' => array_values(array_filter($options, static fn(array $option): bool => $option['current'])),
                'options' => $options, 'hidden_tags' => $hiddenTags, 'refused_pushes' => $refusedLines, 'waiting_sends' => $waitingLines,
                'settings_url' => $url->getValue(),
                'note' => sprintf('Other programs that edit %s %ss can change them again.', $connection->name, $noun),
                'tag_links' => $tagLinks, 'tag_titles' => $tagTitles, 'save_sends' => SettingsRegistry::TITLE_TAG_PUSH_INLINE_LIMIT];
        }

        return Result::successWithArray([
            'connections' => $sections,
            'results' => $this->results($outcome, $sections),
            'mapping_ids' => array_map(static fn(TitleAppTagEditorLink $link): int => $link->id, $links),
        ]);
    }

    /** @return Result<string> */
    private function settingsUrl(TagSyncConnection $connection): Result
    {
        $path = $this->deepLinks->forType($connection->type)?->tagSettingsPath() ?? '';
        if ($path === '') {
            return Result::successWithString('');
        }
        $key = $this->query->configKey($connection->connectionId)->log($this->resultHandler, __METHOD__);
        if ($key->isFailure()) {
            return $key;
        }
        foreach ($this->connections->getConnections() as $configured) {
            if ($configured->id === $key->getValue()) {
                $base = $this->connections->buildConnectionWebUrl($configured);
                return Result::successWithString($base === '' ? '' : rtrim($base, '/') . $path);
            }
        }

        return Result::successWithString('');
    }

    /**
     * @param list<AppTagWarningSource> $warningSources
     * @param list<TitleAppTagEditorLink> $matched
     * @param array<int, list<TitleAppTagEditorLink>> $byTag
     * @param list<int> $hidden
     * @param array<int, TagSyncConnection> $connections
     * @param list<EffectiveTitleTag> $effective
     * @param array<int, true> $heldLinkIds
     * @return EditorOption
     */
    private function option(TagSyncConnection $connection, TitleAppTagEditorTag $tag, array $warningSources, array $matched, array $byTag, array $hidden, array $connections, array $effective, array $heldLinkIds): array
    {
        $local = $matched[0]->tag ?? null;
        $removeLines = $this->warnings->lines($connection, $warningSources, RemoteTagOperation::Remove);
        $hide = [];
        foreach ($matched as $link) {
            if (in_array($link->id, $hidden, true) || !$link->enabled) {
                continue;
            }
            $sameTag = $byTag[$link->tag->id] ?? [];
            $hide[] = ['mapping_id' => $link->id, 'warnings' => $this->ownerWarnings($link, false, $matched, $sameTag, $hidden, $connections, $effective, $heldLinkIds)];
            $removeLines = [...$removeLines, ...$this->ownerWarnings($link, true, $matched, $sameTag, $hidden, $connections, $effective, $heldLinkIds)];
        }

        return [
            'remote_key' => $tag->key, 'remote_name' => $tag->name, 'label' => $local->label ?? $tag->name,
            'color' => $local->color ?? '', 'icon' => $local->icon ?? '', 'current' => $tag->current, 'linked_tag' => $local?->id,
            'links' => array_map(static fn(TitleAppTagEditorLink $link): array => ['mapping_id' => $link->id, 'tag_id' => $link->tag->id,
                'direction' => $link->direction, 'enabled' => $link->enabled, 'hidden' => in_array($link->id, $hidden, true)], $matched),
            'add_warnings' => $this->warnings->lines($connection, $warningSources, RemoteTagOperation::Add),
            'remove_warnings' => array_values(array_unique($removeLines)), 'hide' => $hide,
        ];
    }

    /** The spelling a link value and a catalog key compare by: case folded for a media server's labels. */
    private static function key(string $value, TagSyncConnection $connection): string
    {
        return ConnectionRole::forType($connection->type) === ConnectionRole::MediaServer ? UnicodeLower::lower($value) : $value;
    }

    /**
     * The warning lines for removing one link's tag on the title in its app's section. The
     * removal is a person's change, so the tag comes off the title here and every other
     * connection whose link sends it and holds it loses it too. A hide changes no tag.
     *
     * @param list<TitleAppTagEditorLink> $matched
     * @param list<TitleAppTagEditorLink> $sameTag
     * @param list<int> $hidden
     * @param array<int, TagSyncConnection> $connections
     * @param list<EffectiveTitleTag> $effective
     * @param array<int, true> $heldLinkIds
     * @return list<string>
     */
    private function ownerWarnings(TitleAppTagEditorLink $target, bool $removal, array $matched, array $sameTag, array $hidden, array $connections, array $effective, array $heldLinkIds): array
    {
        // A hide changes no tag here, so it takes the tag off no other connection.
        if (!$removal) {
            return [];
        }
        $on = false;
        foreach ($effective as $owned) {
            $on = $on || $owned->tag->id === $target->tag->id;
        }
        if (!$on) {
            return [];
        }
        $lines = [];
        foreach ($sameTag as $other) {
            if ($other->connectionId === $target->connectionId
                || !$other->enabled || in_array($other->id, $hidden, true) || !$other->pushes() || !isset($heldLinkIds[$other->id])) {
                continue;
            }
            $noun = ConnectionTypes::find($connections[$other->connectionId]->type)->tagNoun ?? 'tag';
            $lines[] = sprintf('%s loses this %s too, because the tag comes off this title here.', $connections[$other->connectionId]->name, $noun);
        }

        return array_values(array_unique($lines));
    }

    /**
     * @param list<EditorSection> $sections
     * @return list<EditorResult>
     */
    private function results(?TitleAppTagEditOutcome $outcome, array $sections): array
    {
        $lines = [];
        foreach ($outcome->writes ?? [] as $write) {
            if ($write->status === AppTagWriteStatus::Kept) {
                continue;
            }
            $removal = $write->operation === RemoteTagOperation::Remove;
            $url = '';
            $type = '';
            $hide = [];
            foreach ($sections as $section) {
                if ($section['connection_id'] !== $write->connectionId) {
                    continue;
                }
                $url = $section['settings_url'];
                $type = $section['type'];
                // The saved state supplies the same hide warnings as a staged removal.
                $options = $section['options'];
                foreach ($options as $option) {
                    if ($option['remote_key'] === $write->tagKey && $write->status === AppTagWriteStatus::Reverted && $removal) {
                        $hide = [...$hide, ...$option['hide']];
                    }
                }
            }
            $message = match ($write->status) {
                AppTagWriteStatus::Failed => trim(sprintf('%s could not %s %s. %s', $write->connectionName, $write->operation->value, $write->tagLabel, $write->message)),
                AppTagWriteStatus::Reverted => sprintf('%s %s %s %s.', $write->connectionName, $removal ? 'added' : 'removed', $write->tagLabel, $removal ? 'back' : 'again')
                    . self::ruleLine($write->ruleNames, $removal, AppTagWarningPresenter::subject($type)),
                AppTagWriteStatus::UndoneByLink => $removal
                    ? sprintf('%s removed %s, but a link adds it back because this title still has the tag in this library.', $write->connectionName, $write->tagLabel)
                    : sprintf('%s added %s, but a link removes it again because this title does not have the tag in this library.', $write->connectionName, $write->tagLabel),
            };
            $lines[] = $write->toArray() + ['text' => $message, 'settings_url' => $url, 'hide' => $hide];
        }

        return $lines;
    }

    /**
     * Names the rules behind a revert, as TITLE_TAG_SYNC.md "Save and results" says.
     *
     * A reverted removal means a rule naming the tag matches, and a stripped add means a rule
     * that removes tags automatically does not. With several rules, one of them is the cause.
     *
     * @param list<string> $names
     */
    private static function ruleLine(array $names, bool $removal, string $subject): string
    {
        if ($names === []) {
            return '';
        }
        $verb = $removal ? 'still matches' : 'does not match';
        if (count($names) === 1) {
            return sprintf(' Rule %s %s this %s.', $names[0], $verb, $subject);
        }

        return sprintf(' One of the rules %s %s this %s.', ListWords::joined($names), $verb, $subject);
    }
}
