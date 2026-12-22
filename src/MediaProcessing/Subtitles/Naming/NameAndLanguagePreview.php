<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

use App\Core\Files\TempDirectoryNames;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;

/**
 * The preview of Label: each subtitle's properties and name now and after, whether a new name
 * is taken, and what the change sets that the subtitle cannot hold.
 *
 * It reads no file. A name is taken when the inventory lists another subtitle of that name in
 * the folder, or when an earlier subtitle of the same Apply claims it, so two files never
 * rename onto one name. Names compare without case, because a library share usually ignores
 * case. The subtitle's own name never takes its new name, so a rename that changes only the
 * case is a change. The rename task checks the disk again when it runs.
 */
final readonly class NameAndLanguagePreview
{
    public function __construct(
        private SubtitleFileNamer $namer,
    ) {}

    /**
     * @param list<array{SubtitleSource, SubtitleNameChange}> $items
     * @return array<string, SubtitleNameOutcome> keyed by source key, in the order given
     */
    public function preview(array $items, SubtitleInventory $inventory): array
    {
        $listed = self::listedNames($inventory);
        $claimed = [];
        $outcomes = [];
        foreach ($items as [$source, $change]) {
            $outcomes[$source->key()] = $source->isExternal()
                ? $this->external($source, $change, $inventory, $listed, $claimed)
                : self::embedded($source, $change);
        }

        return $outcomes;
    }

    /**
     * @param array<string, array<string, array<string, true>>> $listed
     * @param array<string, array<string, true>> $claimed
     */
    private function external(
        SubtitleSource     $source,
        SubtitleNameChange $change,
        SubtitleInventory  $inventory,
        array              $listed,
        array              &$claimed,
    ): SubtitleNameOutcome {
        $videoStem = self::videoStem($source, $inventory);
        $after = $this->namer->rename($source->fileName, $videoStem, $change);
        $modified = $after !== $source->fileName;
        $folder = self::fold(dirname($source->path));
        $taken = false;
        $keepBoth = '';
        if ($modified) {
            $taken = self::taken($after, $source->fileName, $listed[$folder] ?? [], $claimed[$folder] ?? []);
            if ($taken) {
                $stem = $this->namer->stem($source->fileName, $videoStem, $change->fileName);
                for ($counter = 1; $keepBoth === '' || self::taken($keepBoth, $source->fileName, $listed[$folder] ?? [], $claimed[$folder] ?? []); $counter++) {
                    $keepBoth = SubtitleFileNamer::numbered($after, $stem, $counter);
                }
            }
            $claim = match (true) {
                !$taken, $change->onConflict === SubtitleNameConflict::Replace => $after,
                $change->onConflict === SubtitleNameConflict::KeepBoth => $keepBoth,
                default => '',
            };
            if ($claim !== '') {
                $claimed[$folder][self::fold($claim)] = true;
            }
        }

        $now = self::stateOf($source);
        $state = self::applied($now, $change);
        $dropped = [];
        if ($state->commentary && !$now->commentary) {
            $dropped[] = SubtitleDroppedProperty::Commentary;
        }
        if ($state->visualImpaired) {
            $dropped[] = SubtitleDroppedProperty::VisualImpaired;
        }
        if ($state->original) {
            $dropped[] = SubtitleDroppedProperty::Original;
        }
        if (($change->title ?? '') !== '') {
            $dropped[] = SubtitleDroppedProperty::Title;
        }

        return new SubtitleNameOutcome($source->key(), $change, true, $now, $state, $source->fileName, $after, $modified, $taken, $keepBoth, $dropped);
    }

    /**
     * An embedded track's properties after the change. A video of the MP4 family cannot hold the original flag,
     * which ffmpeg drops on the remux.
     */
    private static function embedded(SubtitleSource $source, SubtitleNameChange $change): SubtitleNameOutcome
    {
        $now = self::stateOf($source);
        $after = self::applied($now, $change);
        $mp4 = VideoContainers::has(VideoContainers::MP4_FAMILY, TempDirectoryNames::extensionOf($source->path));
        $dropped = $mp4 && $change->original === SubtitleFlagChoice::On ? [SubtitleDroppedProperty::Original] : [];

        return new SubtitleNameOutcome($source->key(), $change, false, $now, $after, '', '', !$now->equals($after), false, '', $dropped);
    }

    private static function stateOf(SubtitleSource $source): SubtitleTrackState
    {
        return new SubtitleTrackState(
            $source->languageCode,
            $source->default,
            $source->forced,
            $source->hearingImpaired,
            $source->hearingImpairedFlag,
            $source->visualImpaired,
            $source->commentary,
            $source->original,
            $source->title,
        );
    }

    /**
     * The state `$change` asks for. A chosen SDH sets the track's own flag to match, so a
     * track whose title alone says SDH gains the flag, and the row counts as a change.
     */
    private static function applied(SubtitleTrackState $now, SubtitleNameChange $change): SubtitleTrackState
    {
        $hearingImpaired = $change->sdh->applyTo($now->hearingImpairedFlag);

        return new SubtitleTrackState(
            $change->language !== '' ? $change->language : $now->languageCode,
            $change->role->default($now->default),
            $change->role->forced($now->forced),
            $change->sdh === SubtitleFlagChoice::Keep ? $now->hearingImpaired : $hearingImpaired,
            $hearingImpaired,
            $change->ad->applyTo($now->visualImpaired),
            $change->commentary->applyTo($now->commentary),
            $change->original->applyTo($now->original),
            $change->title ?? $now->title,
        );
    }

    private static function videoStem(SubtitleSource $source, SubtitleInventory $inventory): string
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $source->videoId) {
                return pathinfo($video->path, PATHINFO_FILENAME);
            }
        }

        return pathinfo($source->fileName, PATHINFO_FILENAME);
    }

    /**
     * Whether `$name` is held by a listed subtitle other than `$own`, or claimed. A sibling
     * that differs from `$name` only in case holds it, which a case-sensitive disk allows.
     *
     * @param array<string, array<string, true>> $listed exact names by folded name
     * @param array<string, true> $claimed
     */
    private static function taken(string $name, string $own, array $listed, array $claimed): bool
    {
        $holders = $listed[self::fold($name)] ?? [];
        unset($holders[$own]);

        return $holders !== [] || isset($claimed[self::fold($name)]);
    }

    /**
     * Every subtitle file name the inventory lists, by folder and folded name.
     *
     * @return array<string, array<string, array<string, true>>>
     */
    private static function listedNames(SubtitleInventory $inventory): array
    {
        $names = [];
        foreach ($inventory->videos as $video) {
            foreach ($video->sources as $source) {
                if ($source->isExternal()) {
                    $names[self::fold(dirname($source->path))][self::fold($source->fileName)][$source->fileName] = true;
                }
            }
        }
        foreach ($inventory->unmatched as $unmatched) {
            $names[self::fold(dirname($unmatched->path))][self::fold($unmatched->fileName())][$unmatched->fileName()] = true;
        }

        return $names;
    }

    private static function fold(string $value): string
    {
        return mb_strtolower(PathNormalizer::toUnix($value));
    }
}
