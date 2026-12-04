<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFileSnapshotFactory;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\Assert;

/** The real parser and compiler on invented files, and a file as a run of a recipe writes it. */
final class TrackRecipes
{
    private readonly TrackRecipeV2Parser $parser;
    private readonly TrackRecipeV2Compiler $compiler;
    private readonly LanguageUtils $languages;

    public function __construct()
    {
        $this->languages = new LanguageUtils();
        $normalizer = new TrackLanguageNormalizer($this->languages);
        $this->parser = new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser());
        $this->compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator($normalizer),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );
    }

    public function parser(): TrackRecipeV2Parser
    {
        return $this->parser;
    }

    public function compiler(): TrackRecipeV2Compiler
    {
        return $this->compiler;
    }

    public function languages(): LanguageUtils
    {
        return $this->languages;
    }

    /** @param array<string, mixed> $recipe */
    public function parse(array $recipe): TrackRecipeV2
    {
        $parsed = $this->parser->parse($recipe);
        Assert::assertTrue($parsed->isSuccess(), $parsed->getMessage());

        return $parsed->getValue();
    }

    /** @param array<string, mixed> $recipe */
    public function compile(TrackFileSnapshot $file, array $recipe): TrackCompilationPreview
    {
        return $this->compileChain($file, [$recipe]);
    }

    /**
     * A chain of presets compiled as a launch compiles it, each recipe in order.
     *
     * @param list<array<string, mixed>> $chain
     */
    public function compileChain(TrackFileSnapshot $file, array $chain): TrackCompilationPreview
    {
        return $this->compiler->compile($file, array_map($this->parse(...), $chain), $this->languages->trackTitleNameMap());
    }

    /**
     * A file of one video track and the given audio and subtitles.
     *
     * @param list<array{0: 'audio'|'text', 1: string, 2?: string, 3?: list<string>, 4?: int, 5?: string}> $tracks
     *     kind, language, title, the flags that are on, channels, format
     */
    public static function file(array $tracks, string $originalLanguage = 'ja'): TrackFileSnapshot
    {
        $streams = [self::track(StreamKind::Video, 0, 0, 'und', '', ['default'], null, 'HEVC')];
        $places = [];
        foreach ($tracks as $index => $track) {
            $place = $places[$track[0]] ?? 0;
            $places[$track[0]] = $place + 1;
            $streams[] = self::track(StreamKind::from($track[0]), $index + 1, $place, $track[1], $track[2] ?? '', $track[3] ?? [], $track[4] ?? null, $track[5] ?? ($track[0] === 'audio' ? 'AAC' : 'UTF-8'));
        }

        return TrackFileSnapshotFactory::create(1, '/media/a.mkv', 'mkv', $originalLanguage, $streams, []);
    }

    /** The file as a run writes it, which the next run reads. */
    public static function written(TrackFileSnapshot $file, TrackCompilationPreview $preview): TrackFileSnapshot
    {
        $streams = [];
        $places = [];
        foreach ($preview->keptTracks() as $order => $track) {
            $source = $track->source;
            $kind = $source->streamKind->value;
            $place = $places[$kind] ?? 0;
            $places[$kind] = $place + 1;
            $flags = [];
            foreach (array_keys($source->flags) as $flag) {
                $flags[$flag] = TrackFlagState::fromNullable($track->projectedFlag($flag));
            }
            $raw = $track->language === $source->language ? $source->rawLanguage : $track->language;
            $streams[] = new TrackSnapshot($source->uid, $source->streamKind, $order, $place, $track->language, $raw, $track->title, $source->format, $source->channels, '', '', $flags, bitRate: $source->bitRate);
        }

        return TrackFileSnapshotFactory::create(1, $file->path, $file->container, $file->originalLanguage, $streams, []);
    }

    /** @return list<string> what a run changes, a removal, a move, a title, a language, or a flag */
    public static function changes(TrackCompilationPreview $preview): array
    {
        $changes = [];
        $orders = [];
        foreach ($preview->tracks as $track) {
            $source = $track->source;
            $label = $source->streamKind->value . ' ' . $source->streamOrder;
            if ($track->removed) {
                $changes[] = $label . ' removed';
                continue;
            }
            $orders[$source->streamKind->value][] = $source->streamOrder;
            if ($track->title !== $source->title) {
                $changes[] = "$label title {$source->title} to {$track->title}";
            }
            if ($track->language !== $source->language) {
                $changes[] = "$label language to {$track->language}";
            }
            foreach ($track->flags as $flag => $edit) {
                if ($edit !== TrackFlagEdit::Leave && $edit->value() !== $source->flag($flag)->value()) {
                    $changes[] = "$label $flag " . $edit->value;
                }
            }
        }
        foreach ($orders as $kind => $order) {
            $sorted = $order;
            sort($sorted);
            if ($sorted !== $order) {
                $changes[] = "$kind order " . implode(',', $order);
            }
        }

        return $changes;
    }

    /**
     * The kept tracks of one type as `language title`, the default one with a star.
     *
     * @return list<string>
     */
    public static function kept(TrackCompilationPreview $preview, StreamKind $kind): array
    {
        $kept = [];
        foreach ($preview->keptTracks() as $track) {
            if ($track->source->streamKind === $kind) {
                $kept[] = trim($track->language . ' ' . $track->title) . ($track->projectedFlag('default') === true ? ' *' : '');
            }
        }

        return $kept;
    }

    /** @param list<string> $on */
    private static function track(StreamKind $kind, int $order, int $place, string $language, string $title, array $on, ?int $channels, string $format): TrackSnapshot
    {
        $flags = [];
        foreach (['default', 'forced', 'enabled', 'hearing_impaired', 'visual_impaired', 'commentary', 'original'] as $flag) {
            $flags[$flag] = in_array($flag, $on, true) ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse;
        }

        return new TrackSnapshot('u' . $order, $kind, $order, $place, $language, $language, $title, $format, $channels, '', '', $flags);
    }
}
