<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;
use App\Library\TitleTags\Sync\TagReviewLanding;
use App\Library\TitleTags\Sync\TagSyncResolution;

/**
 * The sentence the Title Tags pane shows after an import, a Link to or a restore.
 *
 * One app tag names the tag here it landed on and why: a new tag, the tag with its name, the
 * tag another connection links, or the earlier tag of a connection. Several are counted. The
 * sentence is text, so each name in it is written by {@see LogText::name()}, which keeps a
 * right-to-left name in its own direction and leaves any other name as it is.
 */
final class TagReviewNotice
{
    /** @param list<TagReviewLanding> $landings */
    public static function imported(array $landings, int $titlesTagged): string
    {
        $titles = match ($titlesTagged) {
            0 => '',
            1 => ' %s 1 title.',
            default => ' %s ' . CountFormatter::format($titlesTagged) . ' titles.',
        };
        if (count($landings) !== 1) {
            $created = count(array_filter(
                $landings,
                static fn(TagReviewLanding $landing): bool => $landing->resolution === TagSyncResolution::Created,
            ));
            $count = CountFormatter::format(count($landings));
            // Two of the tags can land on one title, so the batch counts assignments.
            $assignments = $titlesTagged === 0 ? '' : ' They make ' . CountFormatter::withNoun($titlesTagged, 'assignment', 'assignments') . '.';

            return $created === 0
                ? sprintf('%s connection tags linked to tags here.', $count) . $assignments
                : sprintf('%s connection tags imported, %s as new tags.', $count, CountFormatter::format($created)) . $assignments;
        }

        $landing = $landings[0];
        $tag = LogText::name($landing->tagLabel);
        $other = LogText::name((string) $landing->linkedConnectionName);
        $where = match ($landing->resolution) {
            TagSyncResolution::Created => sprintf('the new tag %s', $tag),
            TagSyncResolution::FormerLink => sprintf('%s, the earlier tag of %s', $tag, $other),
            TagSyncResolution::LinkedName => sprintf('%s, which %s also links', $tag, $other),
            TagSyncResolution::Label, TagSyncResolution::Chosen, null => $tag,
        };
        $restored = $landing->restoredTag ? ' Its tag is restored from Archived.' : '';

        return sprintf('%s is linked to %s.', LogText::name($landing->remoteName), $where) . sprintf($titles, 'It tags') . $restored;
    }

    public static function skipped(int $count): string
    {
        return CountFormatter::withNoun($count, 'connection tag', 'connection tags')
            . ($count === 1
                ? ' skipped. The sync leaves it out until you restore it.'
                : ' skipped. The sync leaves them out until you restore them.');
    }
}
