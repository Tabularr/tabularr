<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Config\TaskResultColumns;
use App\Web\Services\MediaResultLayoutComposer;

/**
 * Decides what each /media table header actually says.
 *
 * {@see MediaColumnReferenceCatalog} derives a column's default label from its name
 * alone, so it is group-blind. `video.format` and `audio.format` are both "Format", and
 * `title.genres` and `plex_title.genres` are both "Genres". With 35 groups the same word
 * can mean several things in one table: six groups define "Duration" and four define
 * "Format".
 *
 * Naming all 400 columns uniquely would make the common case shout, as "T:Title" and
 * "F:Filename", to fix a case that is usually absent. So a label is qualified only when
 * the ambiguity is on screen:
 *
 * - When nothing else visible shares the label, it stays bare, as "Format".
 * - When two or more visible columns share it, the ones still using their catalog default
 *   gain a short group tag: "V:Format" beside "A:Format", "Plex:Year" beside "MM:Year".
 * - The tag escalates from family to family with grain only when the family alone would
 *   not separate them, as "Plex-T:Summary" beside "Plex-E:Summary".
 *
 * A label the user typed is never touched. It still counts toward a collision, so its
 * plainly named neighbor qualifies itself, and a custom label renders as entered. The
 * column builder bakes the catalog default into every saved config, because an empty label
 * input is stored as the default text, so whether the user customized a label is answered
 * by comparing against the catalog default rather than by asking whether a label is
 * present. A user who types the exact default text is indistinguishable from one who did
 * not and is treated as default, and the result is the clearer label either way. A shorter
 * label a shipped preset gives a column, which the catalog row lists as `preset_labels`, counts
 * as the default too and keeps its text, so the Media Tracks preset's two "Language" headers
 * read "A:Language" and "S:Language". A label that starts with a tag already, such as the "A:Tracks"
 * a shipped preset gives a file's count of audio tracks, never takes a second one.
 *
 * Resolution happens at render time and never in storage. Qualifying labels when a preset
 * is saved would snapshot the collision, so dropping the Emby column later would leave a
 * stale "Plex Rating" the user never typed. Here the qualification appears and disappears
 * with the columns that cause it, and no preset is rewritten.
 *
 * The tooltip is unconditional and always states the column's identity, as
 * "Plex Title: Audience Rating". For a renamed column it is the only way back to what the
 * column is.
 *
 * A synthetic column, meaning a task's result column forced into the results view, has no
 * catalog row. It declares its identity on its own config as `meta.label` and
 * `meta.source`, the shape {@see TaskResultColumns::toPresetColumnsFor()} produces. Its
 * declared label is the header and its tooltip reads "Task Result: Fixed". It counts
 * toward a collision like any other visible label and is never qualified itself, because
 * there is no group tag to qualify it with.
 */
final class HeaderLabelResolver
{
    /**
     * Resolves the display label and identity tooltip for every visible column.
     *
     * @param  list<string>                        $visibleColumnKeys in display order
     * @param  array<string, array<string, mixed>> $columnConfigByKey saved per-column config
     * @param  array<string, array<string, mixed>> $metadataByKey     catalog rows
     * @return array<string, array{label: string, tooltip: string}> keyed by column key
     */
    public function resolve(array $visibleColumnKeys, array $columnConfigByKey, array $metadataByKey): array
    {
        /** @var array<string, array{label: string, is_default: bool, group: string}> $resolved */
        $resolved = [];
        /** @var array<string, list<string>> $byLabel */
        $byLabel = [];

        foreach ($visibleColumnKeys as $columnKey) {
            $catalogLabel = trim(Cast::toString($metadataByKey[$columnKey]['label'] ?? ''));
            $customLabel = trim(Cast::toString($columnConfigByKey[$columnKey]['label'] ?? ''));

            $defaultLabels = $metadataByKey[$columnKey]['default_labels'] ?? [];
            if (is_array($defaultLabels) && in_array($customLabel, $defaultLabels, true)) {
                $customLabel = $catalogLabel;
            }

            $label = $customLabel !== '' ? $customLabel : $catalogLabel;
            if ($label === '') {
                // A synthetic column (task_result.*) has no catalog row; its label is
                // declared on its own config.
                $label = trim(Cast::toString($this->declaredMeta($columnConfigByKey[$columnKey] ?? [])['label'] ?? ''));
            }
            if ($label === '') {
                $label = $columnKey;
            }

            $presetLabels = $metadataByKey[$columnKey]['preset_labels'] ?? [];
            $resolved[$columnKey] = [
                'label'      => $label,
                'is_default' => $catalogLabel !== ''
                    && ($label === $catalogLabel || (is_array($presetLabels) && in_array($label, $presetLabels, true))),
                'group'      => Cast::toString($metadataByKey[$columnKey]['group'] ?? ''),
            ];
        }

        // Bucketed over the distinct columns, because the builder can place the same
        // column twice and a column is not ambiguous with itself.
        foreach ($resolved as $columnKey => $entry) {
            $byLabel[mb_strtolower($entry['label'])][] = $columnKey;
        }

        /** @var array<string, string> $qualified */
        $qualified = [];
        foreach ($byLabel as $sharedKeys) {
            if (count($sharedKeys) < 2) {
                continue;
            }
            foreach ($this->qualifyCollision($sharedKeys, $resolved) as $columnKey => $label) {
                $qualified[$columnKey] = $label;
            }
        }

        $out = [];
        foreach ($visibleColumnKeys as $columnKey) {
            $out[$columnKey] = [
                'label'   => $qualified[$columnKey] ?? $resolved[$columnKey]['label'],
                'tooltip' => $this->tooltip($columnKey, $columnConfigByKey[$columnKey] ?? [], $metadataByKey)
                    . (isset($metadataByKey[$columnKey]['help']) ? "\n" . Cast::toString($metadataByKey[$columnKey]['help']) : ''),
            ];
        }

        return $out;
    }

    /**
     * Prefixes the default-labeled members of one colliding set with a group tag.
     *
     * Escalation is decided over the prefixed members only, because a custom-labeled
     * column displays no tag and so cannot make two tags look alike. When two members
     * would show the same level-1 tag, meaning the same family with a different grain,
     * both move to their level-2 tag, which is unique per group.
     *
     * A group with no tag falls back to its full heading, and a member whose group is
     * unknown is left bare, where the tooltip still identifies it. A label that starts with a
     * tag already stays as it is, because "A:A:Tracks" says nothing that "A:Tracks" does not.
     *
     * @param  list<string>                                                       $sharedKeys
     * @param  array<string, array{label: string, is_default: bool, group: string}> $resolved
     * @return array<string, string> qualified label per column key
     */
    private function qualifyCollision(array $sharedKeys, array $resolved): array
    {
        $tags = MediaColumnReferenceCatalog::groupHeaderTags();
        $knownTags = array_merge(...array_values($tags));

        /** @var array<string, array{0: string, 1: string}> $candidates */
        $candidates = [];
        /** @var array<string, int> $levelOneUses */
        $levelOneUses = [];

        foreach ($sharedKeys as $columnKey) {
            $label = $resolved[$columnKey]['label'];
            if (!$resolved[$columnKey]['is_default'] || in_array(strstr($label, ':', true), $knownTags, true)) {
                continue;
            }

            $group = $resolved[$columnKey]['group'];
            $groupTags = $tags[$group] ?? null;
            if ($groupTags === null) {
                $fallback = $group === '' ? '' : MediaColumnReferenceCatalog::groupLabel($group);
                if ($fallback === '') {
                    continue;
                }
                $groupTags = [$fallback, $fallback];
            }

            $candidates[$columnKey] = $groupTags;
            $levelOneUses[$groupTags[0]] = ($levelOneUses[$groupTags[0]] ?? 0) + 1;
        }

        $qualified = [];
        foreach ($candidates as $columnKey => $groupTags) {
            $tag = ($levelOneUses[$groupTags[0]] ?? 0) > 1 ? $groupTags[1] : $groupTags[0];
            $qualified[$columnKey] = $tag . ':' . $resolved[$columnKey]['label'];
        }

        return $qualified;
    }

    /**
     * The group heading and the column's catalog name, as "Plex Title: Rating Audience",
     * and never the custom label. It degrades to whichever half is known.
     *
     * Calculated groups are spelled out as "Calculated Season / Disc" rather than the
     * builder-facing "Calc: Season / Disc" returned by
     * {@see MediaColumnReferenceCatalog::groupLabel()}. A tooltip stands alone, and an
     * aggregate over a season is a different thing from a column on it.
     *
     * A column with no catalog row falls back to the identity its config declares
     * ("Task Result: Fixed"), and to the bare column key when it declares none.
     *
     * @param array<string, mixed>                $config
     * @param array<string, array<string, mixed>> $metadataByKey
     */
    private function tooltip(string $columnKey, array $config, array $metadataByKey): string
    {
        $catalogLabel = trim(Cast::toString($metadataByKey[$columnKey]['label'] ?? ''));
        $group = Cast::toString($metadataByKey[$columnKey]['group'] ?? '');

        if ($catalogLabel === '' && $group === '') {
            $declaredMeta = $this->declaredMeta($config);
            $declaredLabel = trim(Cast::toString($declaredMeta['label'] ?? ''));
            if ($declaredLabel === '') {
                return $columnKey;
            }

            return Cast::toString($declaredMeta['source'] ?? '') === TaskResultColumns::SOURCE
                ? TaskResultColumns::HEADER_GROUP_LABEL . ': ' . $declaredLabel
                : $declaredLabel;
        }

        $groupLabel = Cast::toString($metadataByKey[$columnKey]['group_label'] ?? ($group === '' ? '' : MediaColumnReferenceCatalog::groupLabel($group)));
        if ($groupLabel !== '' && CalculatedFieldCatalog::isCalculatedSource($group)) {
            if (str_starts_with($groupLabel, 'Calc: ')) {
                $groupLabel = substr($groupLabel, strlen('Calc: '));
            }
            $groupLabel = CalculatedFieldCatalog::PARENT_LABEL . ' ' . $groupLabel;
        }

        if ($groupLabel === '') {
            return $catalogLabel === '' ? $columnKey : $catalogLabel;
        }

        $identity = $catalogLabel === '' ? $groupLabel : $groupLabel . ': ' . $catalogLabel;
        return MediaResultLayoutComposer::belongsToTaskBlock($columnKey, $config) ? 'Current values: ' . $identity : $identity;
    }

    /**
     * The self-declared metadata a synthetic column carries on its config, in the shape
     * {@see TaskResultColumns::toPresetColumnsFor()} produces. A regular preset config
     * carries no `meta`, so this is empty for every catalog-backed column.
     *
     * @param  array<string, mixed> $config
     * @return array<mixed>
     */
    private function declaredMeta(array $config): array
    {
        $meta = $config['meta'] ?? null;

        return is_array($meta) ? $meta : [];
    }
}
