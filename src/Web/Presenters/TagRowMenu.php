<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\TitleTags\Models\TitleTag;
use App\MediaTable\Presets\UiPreset;
use App\Web\Config\Icon;
use App\Web\Query\TagViewRemoteRow;

/**
 * The menu at the end of a tag's row on the Title Tags page, which every view that lists tags
 * draws, so a change here reaches every section of the page.
 *
 * The menu is the shared combobox collapsed to an icon, and `settings-title-tags-tag-menu.js`
 * runs it from the row's attributes: Edit Tag, Open in Media Table, the tag's workspace, Export
 * This Tag, Merge Into and Archive, then Delete Workspace and Delete Tag behind a separator. An
 * archived tag offers only what still applies to it. A connection's Imported row is a link, so
 * its menu also sets that link's direction and unlinks it.
 */
final class TagRowMenu
{
    /** The menu kind of a tag's row, which `registerRowMenu()` keys its handler by. */
    public const string TAG = 'tag';

    /** The menu kind of a link's row on a connection's Imported list. */
    public const string LINK = 'link';

    /**
     * The menu's options as the shared combobox reads them.
     *
     * @param TagViewRemoteRow|null $link the link a connection's Imported row shows, whose direction and unlink the menu adds
     * @return array<string, mixed>
     */
    public static function config(?UiPreset $workspace, bool $archived = false, ?TagViewRemoteRow $link = null): array
    {
        $options = [['value' => 'edit', 'label' => 'Edit Tag', 'icon' => Icon::EditItem->classes()]];
        if (!$archived) {
            $options[] = ['value' => 'browse', 'label' => 'Open in Media Table', 'icon' => 'fa-solid fa-arrow-up-right-from-square'];
            $options[] = ['value' => 'workspace', 'label' => $workspace === null ? 'Create Workspace' : 'Edit Workspace', 'icon' => Icon::Workspace->classes()];
        }
        $options[] = ['value' => 'export', 'label' => 'Export This Tag', 'icon' => Icon::Export->classes()];
        if (!$archived) {
            $options[] = ['value' => 'merge', 'label' => 'Merge Into…', 'icon' => 'fa-solid fa-code-merge'];
            $options[] = ['value' => 'archive', 'label' => 'Archive', 'icon' => Icon::Archive->classes()];
        }
        if ($link !== null) {
            foreach (TagLinkDirections::CHOICES as $direction) {
                $options[] = array_filter([
                    'value' => 'direction:' . $direction,
                    'label' => TagLinkDirections::label($direction),
                    'description' => TagLinkDirections::description($direction, $link->connectionName),
                    'group' => 'Direction',
                    'badge' => $link->direction === $direction ? 'Current' : null,
                ], static fn(?string $value): bool => $value !== null);
            }
            $options[] = ['value' => 'unlink', 'label' => 'Unlink…', 'icon' => Icon::UnlinkAppTag->classes()];
        }
        $danger = [];
        if ($workspace !== null) {
            $danger[] = ['value' => 'workspace-delete', 'label' => 'Delete Workspace', 'icon' => Icon::Workspace->classes(), 'optClass' => 'menu-item--danger'];
        }
        $danger[] = ['value' => 'delete', 'label' => 'Delete Tag…', 'icon' => Icon::DeleteItem->classes(), 'optClass' => 'menu-item--danger'];
        $options[count($options) - 1]['separator'] = true;

        return [
            'icon' => Icon::MoreActions->classes(),
            'placeholder' => '',
            'closeOnSelect' => true,
            'checkmark' => false,
            'options' => array_merge($options, $danger),
        ];
    }

    /**
     * The row attributes the menu reads: the tag, its Media Table link and its workspace.
     *
     * @return array<string, string>
     */
    public static function attributes(int $tagId, string $tagKey, string $label, ?UiPreset $workspace): array
    {
        $config = $workspace !== null ? $workspace->config : [];
        $styleIds = [];
        foreach (is_array($config['style_preset_ids'] ?? null) ? $config['style_preset_ids'] : [] as $styleId) {
            if (is_string($styleId) || is_int($styleId)) {
                $styleIds[] = (string) $styleId;
            }
        }

        return [
            'data-ttag-tag-id' => (string) $tagId,
            'data-ttag-key' => $tagKey,
            'data-ttag-label' => $label,
            'data-ttag-browse-url' => TitleTag::filterUrl($tagKey),
            'data-ttag-workspace-id' => $workspace !== null ? (string) $workspace->id : '',
            'data-ttag-workspace-name' => $workspace !== null ? $workspace->name : $label . ' Workspace',
            'data-ttag-workspace-column' => is_string($config['column_preset_id'] ?? null) ? $config['column_preset_id'] : '',
            'data-ttag-workspace-view' => is_string($config['view'] ?? null) ? $config['view'] : 'flat',
            'data-ttag-workspace-styles' => implode(',', $styleIds),
        ];
    }

    /**
     * The attributes as they stand in a row's opening tag, each escaped and led by a space.
     *
     * @param array<string, string> $attributes
     */
    public static function attributeHtml(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= ' ' . ViewEscape::escape($name) . '="' . ViewEscape::escape($value) . '"';
        }

        return $html;
    }

    /**
     * The menu's container, which `initRowMenus()` builds the combobox in.
     *
     * @param array<string, mixed> $config
     */
    public static function html(string $id, string $kind, array $config): string
    {
        return '<div id="' . ViewEscape::escape($id) . '" class="ttag-actions-combo" data-ttag-menu="' . ViewEscape::escape($kind) . '"'
            . "\n" . '     data-ttag-combo="' . ViewEscape::jsonAttribute($config) . '"></div>';
    }
}
