<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Json;

/** The Undo button beside a note that an episode order moved its series' first source. */
final class FirstSourceUndo
{
    /**
     * Saves the first source as the Metadata Choices dialog does, and leaves the order as it is.
     *
     * @param string|null $before The first source before, '' for the default, or null where none moved.
     */
    public static function html(int $titleId, ?string $before): string
    {
        if ($before === null) {
            return '';
        }
        $vals = Json::encodeValue(['title_ids' => (string) $titleId, 'first_source' => $before]) ?? '{}';

        return '<div><button type="button" class="btn btn--link" hx-post="/partials/ctx-dialog/metadata-choices" hx-params="title_ids,first_source"'
            . ' hx-vals="' . ViewEscape::escape($vals) . '" hx-trigger="click" hx-swap="none">Undo First Source</button></div>';
    }
}
