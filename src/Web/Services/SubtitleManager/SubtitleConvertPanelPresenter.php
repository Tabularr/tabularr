<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaProcessing\Subtitles\Conversion\AssStyle;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\Models\SubtitleCleaningTaskOption;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * The Convert panel of step 2: the file the preview shows and the way to the next one, what
 * the target format keeps and drops, the sample frame, the kinds and the diff, and the
 * result the left column shows for that file.
 *
 * The sample frame draws one cue as the Apply writes it, in the ASS style the options set, so
 * a style change shows without the video. The video, when it is on, shows the source or the
 * After text.
 *
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}
 * @phpstan-type SampleCue array{lines: list<string>, italic: bool, top: bool}
 * @phpstan-type Sample array{before: SampleCue, after: SampleCue, style: array{font: string, size: int, color: string, outline: float, shadow: float, margin: int}|null}
 * @phpstan-type ConvertPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, mercureUrl: string, playerKind: string, target: string, targetLabel: string, summary: string, cleanNote: string, sample: Sample|null, after: array{kind: string, text: string}|null, diff: CueDiff|null, options: StepOptionsView, videoId: int, result: RowResult|null}
 */
final readonly class SubtitleConvertPanelPresenter
{
    private const array KEEP_NAMES = ['Italics' => 'italics', 'Bold' => 'bold', 'Underline' => 'underline', 'Top position' => 'the top position'];

    public function __construct(
        private LanguageUtils $languageUtils,
        private MercureSettings $mercureSettings,
    ) {}

    /**
     * @param list<string> $keys the subtitles the Convert processes, in the left column's order
     * @param StepOptionsView $options
     * @param string $target the run's target format for external files
     * @return ConvertPanel
     */
    public function present(
        SubtitleInventory       $inventory,
        array                   $keys,
        string                  $focus,
        ?SubtitleConvertPreview $preview,
        array                   $options,
        string                  $target,
    ): array {
        $position = array_search($focus, $keys, true);
        $source = $position === false ? null : $inventory->find($focus);
        $video = $source === null ? null : self::videoOf($inventory, $source->videoId);
        if ($position === false || $source === null || $video === null || $preview === null) {
            return self::empty($options, count($keys), $target);
        }

        $converted = $preview->converted;
        $diff = $converted === null ? null : SubtitleConvertDiff::rows($converted, $preview->cleaned);
        $previewTarget = $preview->target !== '' ? $preview->target : ($source->isExternal() ? $target : 'srt');

        return [
            'focus' => $focus,
            'external' => $source->isExternal(),
            'videoName' => $video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName,
            'name' => $this->nameOf($source),
            'position' => $position + 1,
            'total' => count($keys),
            'previous' => $keys[$position - 1] ?? '',
            'next' => $keys[$position + 1] ?? '',
            'state' => $preview->state->value,
            'reason' => $preview->reason,
            'mercureUrl' => $preview->state === SubtitlePreviewState::Pending
                ? $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)])
                : '',
            'playerKind' => in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa], true) ? 'ass' : 'text',
            'target' => $target,
            'targetLabel' => strtoupper($previewTarget),
            'summary' => $converted === null ? '' : self::summary($previewTarget, $converted['keeps'], $converted['drops']),
            'cleanNote' => self::cleanNote($preview),
            'sample' => $diff === null ? null : self::sample($diff, $previewTarget === 'ass' ? self::style($options['values']) : null),
            'after' => $converted === null ? null : ['kind' => $previewTarget === 'ass' ? 'ass' : 'text', 'text' => $preview->afterText()],
            'diff' => $diff,
            'options' => $options,
            'videoId' => $video->videoId,
            'result' => self::result($source, $preview, $diff),
        ];
    }

    /**
     * What the target format keeps and drops, as one or two sentences.
     *
     * @param list<string> $keeps
     * @param list<string> $drops
     */
    public static function summary(string $target, array $keeps, array $drops): string
    {
        $kept = array_map(static fn(string $name): string => self::KEEP_NAMES[$name] ?? strtolower($name), $keeps);
        $lead = $target === 'ass' ? 'Every cue takes the style the options set. ASS keeps ' : 'SRT keeps ';
        $text = $lead . ListWords::joined($kept) . '.';
        if ($drops !== []) {
            $text .= ' ' . ucfirst(ListWords::joined(array_map('strtolower', $drops))) . ' are dropped.';
        }

        return $text;
    }

    /** What the video task's clean does after the conversion, for an embedded track. */
    private static function cleanNote(SubtitleConvertPreview $preview): string
    {
        $cleaned = $preview->cleaned;

        return match (true) {
            $cleaned === null => '',
            $cleaned['skipped'] !== '' => SubtitleCleaningTaskOption::skippedNote(),
            default => 'The task cleans the converted track too, as Clean Subtitle Files does.',
        };
    }

    /**
     * The cue the sample frame draws: the first one the conversion changed, else the first.
     *
     * @param array{font: string, size: int, color: string, outline: float, shadow: float, margin: int}|null $style
     * @return array{before: array{lines: list<string>, italic: bool, top: bool}, after: array{lines: list<string>, italic: bool, top: bool}, style: array{font: string, size: int, color: string, outline: float, shadow: float, margin: int}|null}|null
     */
    private static function sample(CueDiff $diff, ?array $style): ?array
    {
        $chosen = null;
        foreach ($diff->rows as $row) {
            if ($row->after === [] || $row->before === []) {
                continue;
            }
            $chosen ??= $row;
            if ($row->isChanged()) {
                $chosen = $row;
                break;
            }
        }
        if ($chosen === null) {
            return null;
        }

        return [
            'before' => self::sampleCue($chosen->before[0]->lines),
            'after' => self::sampleCue($chosen->after[0]->lines),
            'style' => $style,
        ];
    }

    /**
     * A cue's lines as a player draws them: without tags, italic and at the top when its tags
     * say so.
     *
     * @param list<string> $lines
     * @return array{lines: list<string>, italic: bool, top: bool}
     */
    private static function sampleCue(array $lines): array
    {
        $markup = implode("\n", $lines);
        $plain = preg_replace(['/\{[^}]*}/', '/<[^>]*>/'], '', $markup) ?? $markup;

        return [
            'lines' => array_values(array_filter(explode("\n", $plain), static fn(string $line): bool => trim($line) !== '')),
            'italic' => preg_match('/<i>|\\\\i1/i', $markup) === 1,
            'top' => str_contains($markup, '\\an8'),
        ];
    }

    /**
     * The ASS style the options set, or null when a value is out of range, which the preview
     * already reports.
     *
     * @param array<string, mixed> $values
     * @return array{font: string, size: int, color: string, outline: float, shadow: float, margin: int}|null
     */
    private static function style(array $values): ?array
    {
        $style = AssStyle::fromOptions($values);
        if ($style->isFailure()) {
            return null;
        }
        $value = $style->getValue();

        return [
            'font' => $value->font,
            'size' => $value->size,
            'color' => $value->textColor,
            'outline' => $value->outline,
            'shadow' => $value->shadow,
            'margin' => $value->bottomMargin,
        ];
    }

    /**
     * What the left column shows for the previewed subtitle: what the conversion loses, and for
     * an embedded track that it goes back into the video.
     *
     * @return RowResult|null
     */
    private static function result(SubtitleSource $source, SubtitleConvertPreview $preview, ?CueDiff $diff): ?array
    {
        if ($preview->state !== SubtitlePreviewState::Ready || $diff === null) {
            return null;
        }
        $fingerprint = $preview->fingerprint === null ? null : ['size' => $preview->fingerprint->size, 'mtime' => $preview->fingerprint->mtime];
        $chips = [];
        $effects = $diff->count('effects_dropped');
        if ($effects > 0) {
            $chips[] = ['text' => 'Effects dropped in ' . CountFormatter::withNoun($effects, 'cue', 'cues'), 'kind' => 'warn'];
        }
        $dropped = $diff->count('dropped');
        if ($dropped > 0) {
            $chips[] = ['text' => CountFormatter::withNoun($dropped, 'cue dropped', 'cues dropped'), 'kind' => 'warn'];
        }
        $removed = $diff->count('removed');
        if ($removed > 0) {
            $chips[] = ['text' => $removed . ' removed', 'kind' => 'danger'];
        }
        if ($chips === []) {
            $chips[] = ['text' => 'Nothing dropped', 'kind' => 'muted'];
        }
        $corrected = $diff->count('corrected');
        if ($corrected > 0) {
            $chips[] = ['text' => $corrected . ' corrected', 'kind' => 'note'];
        }
        if (!$source->isExternal()) {
            $chips[] = ['text' => 'Converted and put back', 'kind' => 'note'];
        }

        return ['chips' => $chips, 'changed' => true, 'fingerprint' => $fingerprint];
    }

    /** The name the file bar shows: the external file's name, or the track's language, number and format. */
    private function nameOf(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->fileName;
        }
        $language = $source->languageCode === '' ? 'No language' : $this->languageUtils->displayName($source->language !== '' ? $source->language : $source->languageCode);

        return implode(', ', [$source->title !== '' ? $source->title : $language, 'Track ' . ($source->streamOrder ?? '?'), $source->format->label()]);
    }

    private static function videoOf(SubtitleInventory $inventory, int $videoId): ?VideoSubtitles
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $videoId) {
                return $video;
            }
        }

        return null;
    }

    /**
     * @param StepOptionsView $options
     * @return ConvertPanel
     */
    private static function empty(array $options, int $total, string $target): array
    {
        return [
            'focus' => '',
            'external' => false,
            'videoName' => '',
            'name' => '',
            'position' => 0,
            'total' => $total,
            'previous' => '',
            'next' => '',
            'state' => 'empty',
            'reason' => '',
            'mercureUrl' => '',
            'playerKind' => 'text',
            'target' => $target,
            'targetLabel' => strtoupper($target),
            'summary' => '',
            'cleanNote' => '',
            'sample' => null,
            'after' => null,
            'diff' => null,
            'options' => $options,
            'videoId' => 0,
            'result' => null,
        ];
    }
}
