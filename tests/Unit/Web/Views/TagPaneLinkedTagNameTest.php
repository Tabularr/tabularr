<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Web\Presenters\ValueTitle;
use App\Web\Query\TagViewPage;
use App\Web\Query\TagViewRemoteRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The tag a connection's link reaches, in the Tag Here column of the connection's Imported list
 * on the Title Tags page.
 *
 * The column shares the row with the connection's own name, the group, the direction, and the
 * title count, so at a window 1280 pixels wide a tag's chip ends in an ellipsis. The chip then
 * carries its whole name as a value title, which the browser shows on hover, because the name is
 * the one thing the column is for.
 *
 * Mirrors: src/Web/Views/partials/settings/tags/pane-app.php
 */
final class TagPaneLinkedTagNameTest extends TestCase
{
    public function testTheLinkedTagsChipCarriesItsWholeNameAsAValueTitle(): void
    {
        $name = 'Top Movies On Streaming Sites Today';

        $html = $this->importedList(TagViewRemoteRow::imported([
            'connection_id' => 1, 'connection_name' => 'Plex', 'connection_type' => 'plex',
            'remote_key' => $name, 'remote_name' => $name, 'mapping_id' => 7, 'tag_id' => 3,
            'tag_label' => $name, 'direction' => 'bidirectional',
        ]));

        self::assertMatchesRegularExpression(
            '~<span class="title-tag-chip"[^>]*' . preg_quote(ValueTitle::attribute($name), '~') . '[^>]*><span class="title-tag-chip-label"><bdi>'
                . preg_quote($name, '~') . '</bdi></span>~',
            $html,
        );
    }

    /**
     * A group's name is a person's own and of any length, so in the Group column it ends in an
     * ellipsis as the All tags list's does, with its whole name as its value title.
     */
    public function testTheGroupNameIsClippedWithItsWholeNameAsAValueTitle(): void
    {
        $group = rtrim(str_repeat('Group ', 40));

        $html = $this->importedList(TagViewRemoteRow::imported([
            'connection_id' => 1, 'connection_name' => 'Plex', 'connection_type' => 'plex',
            'remote_key' => 'k', 'remote_name' => 'k', 'mapping_id' => 7, 'tag_id' => 3,
            'tag_label' => 'Kids', 'direction' => 'inbound', 'group_id' => 2, 'group_name' => $group,
        ]));

        self::assertStringContainsString('<span class="ttag-group-name"' . ValueTitle::attribute($group) . '><bdi>' . $group . '</bdi></span>', $html);
    }

    /** A name with markup characters stays text in the title as it does in the label. */
    public function testTheValueTitleOfANameWithMarkupIsEscaped(): void
    {
        $name = "<b>\"Kids\" & 'Teens'</b>";

        $html = $this->importedList(TagViewRemoteRow::imported([
            'connection_id' => 1, 'connection_name' => 'Plex', 'connection_type' => 'plex',
            'remote_key' => 'k', 'remote_name' => 'k', 'mapping_id' => 7, 'tag_id' => 3,
            'tag_label' => $name, 'direction' => 'inbound',
        ]));

        self::assertStringContainsString(ValueTitle::attribute($name), $html);
        self::assertStringNotContainsString('<b>"Kids"', $html);
    }

    private function importedList(TagViewRemoteRow $row): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/tags/pane-app.php', [
            'connection' => new TagSyncConnection(1, 'Plex', 'plex', TagSyncSettings::defaults(1)),
            'rows' => new TagViewPage([$row], 1, 1, 50), 'state' => 'imported',
            'view' => 'app:1', 'kind' => 'app', 'query' => ['view' => 'app:1'],
            'activeSort' => 'remote', 'activeDir' => 'asc', 'sortChanged' => false,
        ]);
    }
}
