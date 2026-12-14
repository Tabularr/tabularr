<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\TitleTags\Models\TitleTagDeleteImpact;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Web\Help\HelpDialog;
use App\Web\Query\TagEditorTag;
use App\Web\Query\TagViewLink;
use App\Web\Query\TagViewRemoteRow;

/**
 * The Delete Tag and Unlink confirms of the Title Tags page, as the options `app/confirm`
 * draws them.
 *
 * The server knows what a delete or an unlink takes with it, so it writes the question and
 * the browser asks it. Every value is plain text, which confirm.js writes through
 * `textContent`. A toggle named `clear_remote:<link id>` asks a pushing link to take the tag
 * off the app's titles first.
 */
final class TagConfirm
{
    /** The prefix of a toggle that clears one pushing link's app titles. */
    public const string CLEAR_REMOTE_TOGGLE = 'clear_remote:';

    /** What each blocker kind is called in the blocked delete's list. */
    private const array KIND_LABELS = [
        'filter' => 'Saved filter',
        'style' => 'Style',
        'rule' => 'Rule condition',
        'policy' => 'Safety policy',
    ];

    /**
     * The Delete Tag confirm: what the delete removes, with a clear toggle for each link that
     * pushes to its app.
     *
     * @return array<string, mixed>
     */
    public static function delete(TagEditorTag $editor, TitleTagDeleteImpact $impact): array
    {
        $label = $editor->tag->label;
        $connections = array_values(array_unique(array_map(static fn(TagViewLink $link): string => $link->connectionName, $editor->links)));
        $list = [];
        if ($connections !== []) {
            $pushing = array_filter($editor->links, TagEditorTag::pushes(...)) !== [];
            $list[] = 'It is unlinked from ' . ListWords::joined($connections) . ', whose titles keep the connection tag' . ($pushing ? ' unless you remove it below' : '')
                . '. The next sync leaves those connection tags out until you restore them under Skipped.';
        }
        if ($impact->rulesDeleted !== []) {
            $list[] = count($impact->rulesDeleted) === 1
                ? 'The rule ' . $impact->rulesDeleted[0] . ' adds only this tag, so it is deleted.'
                : 'The rules ' . ListWords::joined($impact->rulesDeleted) . ' add only this tag, so they are deleted.';
        }
        if ($impact->rulesKept !== []) {
            $list[] = count($impact->rulesKept) === 1
                ? 'The rule ' . $impact->rulesKept[0] . ' keeps adding its other tags.'
                : 'The rules ' . ListWords::joined($impact->rulesKept) . ' keep adding their other tags.';
        }
        if ($impact->workspaceCount > 0) {
            $list[] = 'Its workspace is deleted.';
        }
        $toggles = [];
        foreach (array_filter($editor->links, TagEditorTag::pushes(...)) as $link) {
            $toggles[] = [
                'name' => self::CLEAR_REMOTE_TOGGLE . $link->id,
                'label' => 'Also remove it from the titles in ' . $link->connectionName,
                'help' => 'The link pushes to ' . $link->connectionName . ', so it can first take the tag off every title there that this library holds. The tag stays in ' . $link->connectionName . '.',
            ];
        }

        return [
            'title' => 'Delete Tag',
            'message' => match ($impact->titleCount) {
                0 => 'No title has ' . $label . '. The tag is deleted.',
                1 => $label . ' is removed from 1 title and deleted.',
                default => $label . ' is removed from ' . CountFormatter::format($impact->titleCount) . ' titles and deleted.',
            },
            'list' => $list,
            'variant' => 'danger',
            'okLabel' => 'Delete Tag',
            'helpDialog' => HelpDialog::DeleteTag->value,
            'toggles' => $toggles,
        ];
    }

    /**
     * The Delete Tag confirm of a tag something matches on: it names each one and offers Merge
     * Into instead, because deleting the tag would change what they show or protect.
     *
     * @return array<string, mixed>
     */
    public static function blockedDelete(TagEditorTag $editor, TitleTagDeleteImpact $impact): array
    {
        return [
            'title' => 'Delete Tag',
            'message' => $editor->tag->label . ' cannot be deleted while these match on it.',
            'detail' => 'Deleting it would change what they show or protect. Edit them or merge the tag into another.',
            'list' => array_map(
                static fn(array $blocker): string => self::KIND_LABELS[$blocker['kind']] . ' ' . $blocker['name'],
                $impact->blockers,
            ),
            'variant' => 'warning',
            'okLabel' => 'Merge Into…',
            'cancelLabel' => 'Close',
            'helpDialog' => HelpDialog::DeleteTag->value,
        ];
    }

    /**
     * The Unlink confirm of one imported app tag on the page's app view: the tag stays, this
     * link's assignments go, and the next sync leaves the app tag out until it is restored.
     *
     * @return array<string, mixed>
     */
    public static function unlink(TagSyncConnection $connection, TagViewRemoteRow $row, int $assignments): array
    {
        $app = ConnectionTypeCatalog::label($connection->type);
        $pushes = in_array($row->direction, ['outbound', 'bidirectional'], true);

        return [
            'title' => 'Unlink from ' . $connection->name,
            'message' => ($row->tagLabel ?? '') . ' stays, with its other links.',
            'detail' => match ($assignments) {
                0 => 'No title has it from ' . $connection->name . ' yet, and the next sync leaves',
                1 => 'The one assignment ' . $connection->name . ' gave it is removed, and the next sync leaves',
                default => 'The ' . CountFormatter::format($assignments) . ' assignments ' . $connection->name . ' gave it are removed, and the next sync leaves',
            } . ' “' . $row->remoteName . '” out until you restore it under ' . $connection->name . ' → Skipped.',
            'variant' => 'warning',
            'okLabel' => 'Unlink',
            'helpDialog' => HelpDialog::UnlinkTag->value,
            'checkbox' => $pushes ? self::clearRemote($app) : null,
        ];
    }

    /**
     * The Unlink confirm of the links selected on a connection's Imported list, which says what
     * the confirm of one link says for all of them and lists the connection's tags it unlinks.
     * Only the links that push are cleared when its box is checked.
     *
     * @param non-empty-list<TagViewRemoteRow> $rows
     * @return array<string, mixed>
     */
    public static function unlinkMany(TagSyncConnection $connection, array $rows, int $assignments): array
    {
        $app = ConnectionTypeCatalog::label($connection->type);
        $labels = array_values(array_unique(array_map(static fn(TagViewRemoteRow $row): string => $row->tagLabel ?? '', $rows)));
        $pushes = array_filter($rows, static fn(TagViewRemoteRow $row): bool => in_array($row->direction, ['outbound', 'bidirectional'], true));

        return [
            'title' => 'Unlink ' . CountFormatter::format(count($rows)) . ' ' . ucfirst(ConnectionTypeCatalog::tagNoun($connection->type, count($rows))) . ' from ' . $connection->name,
            'message' => (count($labels) <= 3 ? ListWords::joined($labels) : 'The ' . CountFormatter::format(count($labels)) . ' tags here')
                . (count($labels) === 1 ? ' stays, with its other links.' : ' stay, with their other links.'),
            'detail' => match ($assignments) {
                0 => 'No title has them from ' . $connection->name . ' yet, and the next sync leaves',
                1 => 'The one assignment ' . $connection->name . ' gave them is removed, and the next sync leaves',
                default => 'The ' . CountFormatter::format($assignments) . ' assignments ' . $connection->name . ' gave them are removed, and the next sync leaves',
            } . ' these ' . $app . ' ' . ConnectionTypeCatalog::tagNoun($connection->type, count($rows)) . ' out until you restore them under ' . $connection->name . ' → Skipped.',
            'list' => array_map(static fn(TagViewRemoteRow $row): string => $row->remoteName, $rows),
            'variant' => 'warning',
            'okLabel' => 'Unlink',
            'helpDialog' => HelpDialog::UnlinkTag->value,
            'checkbox' => $pushes === [] ? null : [
                'label' => 'Also remove them from the titles in ' . $app,
                'help' => (count($pushes) === count($rows) ? 'These links push' : CountFormatter::withNoun(count($pushes), 'of these links pushes', 'of these links push'))
                    . ' to ' . $app . ', so they can first take their tags off every title there that this library holds. The tags stay in ' . $app . '.',
            ],
        ];
    }

    /**
     * The Unlink confirm of one link in the tag editor, which says what the editor's own row
     * shows: the titles the app tagged lose the tag here.
     *
     * @return array<string, mixed>
     */
    public static function editorUnlink(TagEditorTag $editor, TagViewLink $link): array
    {
        // A held link's id names another connection tag now, which is the one the skip leaves out and
        // the one a clear would take off, so the confirm names it and offers no clear. A link
        // whose number the app no longer has offers no clear either, because nothing holds it.
        $remote = match (true) {
            $link->appName !== '' => $link->appName,
            $link->remoteName !== '' => $link->remoteName,
            default => $link->remoteKey,
        };

        return [
            'title' => 'Unlink from ' . $link->connectionName,
            'message' => $editor->tag->label . ' stays, with its other links.',
            'detail' => 'The ' . CountFormatter::withNoun($link->titleCount, 'title', 'titles') . ' ' . $link->connectionName
                . ' tagged ' . ($link->titleCount === 1 ? 'loses' : 'lose') . ' it here, and the next sync skips “' . $remote . '” until you restore it from '
                . $link->connectionName . ' → Skipped.',
            'variant' => 'warning',
            'okLabel' => 'Unlink',
            'helpDialog' => HelpDialog::UnlinkTag->value,
            'checkbox' => TagEditorTag::pushes($link) && !$link->isHeld() ? self::clearRemote(ConnectionTypeCatalog::label($link->connectionType)) : null,
        ];
    }

    /** @return array{label: string, help: string} the option that takes the tag off the app's titles first */
    private static function clearRemote(string $app): array
    {
        return [
            'label' => 'Also remove it from the titles in ' . $app,
            'help' => 'The link pushes to ' . $app . ', so it can first take the tag off every title there that this library holds. The tag stays in ' . $app . '.',
        ];
    }

    /**
     * Enable All's question: how many rules the search shows that it turns on, and how many of
     * them send their tags to the apps named, by type, Plex, Jellyfin, and Emby among them. A
     * search names itself in quotes.
     *
     * @param list<string> $types the connection types the sending rules reach, in role order
     */
    public static function enableAll(int $rules, int $sending, array $types, string $search): string
    {
        $match = $search === '' ? '' : ($rules > 1 ? ' that match “' : ' that matches “') . $search . '”';
        if ($rules === 0) {
            return ($search === '' ? 'Every rule here' : 'Every rule' . $match) . ' is on already.';
        }
        // One sending rule reaches every app named, and several rules each reach some of them.
        $apps = ListWords::joined(array_map(ConnectionTypeCatalog::label(...), $types), $sending === 1 ? 'and' : 'or');
        $sends = match (true) {
            $sending === 0 => '',
            $rules === 1 => ' It sends its tags to ' . $apps . '.',
            $sending === 1 => ' 1 of them sends its tags to ' . $apps . '.',
            default => ' ' . CountFormatter::format($sending) . ' of them send their tags to ' . $apps . '.',
        };

        return 'This turns on ' . CountFormatter::withNoun($rules, 'rule', 'rules') . $match . '.' . $sends
            . ($rules === 1 ? ' The next Sync Title Tags run applies it, and Run Now applies it at once.' : ' The next Sync Title Tags run applies them, and Run Now applies one at once.');
    }
}
