<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\Tasks\TrackEdit\Issues\TrackOutputProjectionFactory;
use App\Tasks\TrackEdit\Issues\TrackSelectionGroupsFactory;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\Recipe\TrackEdits;
use App\Tasks\TrackEdit\Recipe\V2\CustomRuleTiming;
use App\Tasks\TrackEdit\Recipe\V2\DefaultMode;
use App\Tasks\TrackEdit\Recipe\V2\FlagMode;
use App\Tasks\TrackEdit\Recipe\V2\IfNoneMatch;
use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\MissingLanguageMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesMode;
use App\Tasks\TrackEdit\Recipe\V2\NamesSetting;
use App\Tasks\TrackEdit\Recipe\V2\SortCriterion;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Factory;
use App\Tasks\TrackEdit\Recipe\V2\TrackTypeSettings;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;

/**
 * Compiles version 2 recipes into the preview of one file that the result panel shows and
 * the launch turns into a plan.
 *
 * The order is fixed: custom rules, Missing Languages, Tracks to Keep, If None Match, the
 * minimum of one video and one audio track, Order, extra tracks of one language, Forced
 * flag, SDH Flag, Default Track and Track Names. The first rule or setting to set a property wins.
 * With several recipes, every custom rule runs in recipe order, and each setting comes
 * whole from the first recipe that does not leave it as is.
 */
final class TrackRecipeV2Compiler
{
    /** The word a note uses for a track of each type. */
    private const array TRACK_NOUNS = ['video' => 'video track', 'audio' => 'audio track', 'text' => 'subtitle track'];
    private const array TRACK_PLURALS = ['video' => 'video tracks', 'audio' => 'audio tracks', 'text' => 'subtitle tracks'];

    public function __construct(
        private readonly TrackLanguageNormalizer $languageNormalizer,
        private readonly TrackRoleDetector $roleDetector,
        private readonly TrackConditionEvaluator $conditionEvaluator,
        private readonly TrackKeepSelector $keepSelector,
        private readonly TrackSortRuleSorter $sortRuleSorter,
        private readonly TrackSafetyValidator $safetyValidator,
        private readonly TrackTitleTransformer $titleTransformer,
    ) {}

    /**
     * The preview lists, for each type, the kept tracks in output order and then the removed
     * tracks in source order. A file that Skip the File applies to comes back skipped with
     * its source tracks unchanged.
     *
     * @param list<TrackRecipeV2> $recipes in the order the presets apply
     * @param array<string, string> $languageNames language names by uppercase ISO 639-1 code
     */
    public function compile(TrackFileSnapshot $snapshot, array $recipes, array $languageNames = []): TrackCompilationPreview
    {
        $context = TrackCompileContextFactory::create(
            $this->languageNormalizer,
            $this->roleDetector,
            $this->languageNormalizer->normalize($snapshot->originalLanguage),
            $snapshot->container,
        );
        $tracks = $this->sourceTracks($snapshot);
        $settings = $this->effectiveSettings($recipes);
        $warnings = $snapshot->warnings;
        $notes = [];
        $presetLabels = array_values(array_unique(array_filter(array_map(static fn(TrackRecipeV2 $recipe): string => $recipe->label, $recipes), static fn(string $label): bool => $label !== '')));

        $matchCounts = $this->applyCustomRules($snapshot, $tracks, $recipes, $context, $warnings);
        if ($context->originalLanguage === null && $this->usesOriginalLanguage($settings)) {
            $notes[] = new TrackCompilationNote(
                TrackCompilationNoteCode::OriginalLanguageUnknown,
                null,
                NameMark::fromStars('The title has no original language on record, so *Original Language* matches no track in this file.'),
            );
        }
        foreach ($settings as $typeSettings) {
            $this->fillMissingLanguages($this->ofKind($tracks, $typeSettings->kind), $typeSettings, $context);
        }
        foreach ($settings as $typeSettings) {
            $skip = $this->keep($this->ofKind($tracks, $typeSettings->kind), $typeSettings, $context, $notes);
            if ($skip !== null) {
                return $this->skipped($snapshot, $warnings, [...$notes, $skip], $matchCounts, $presetLabels);
            }
        }
        foreach ($this->safetyValidator->keepOneVideoAndAudio($tracks) as $kind) {
            $noun = self::TRACK_NOUNS[$kind->value];
            $notes[] = new TrackCompilationNote(
                TrackCompilationNoteCode::MinimumKept,
                $kind,
                sprintf('Every %s is kept, because a file keeps at least one %s.', $noun, $noun),
            );
        }

        $kept = [];
        foreach ($settings as $kind => $typeSettings) {
            $kept[$kind] = $this->order($this->ofKind($tracks, $typeSettings->kind, true), $typeSettings, $context);
        }
        $this->number($kept);
        $this->applyFlagFromTitle($kept['text'], 'forced', $settings['text']->forced, $context->isForcedByTitle(...));
        $this->applyFlagFromTitle($kept['text'], 'hearing_impaired', $settings['text']->sdh, $context->isSdhByTitle(...));
        foreach ($settings as $kind => $typeSettings) {
            $this->applyDefault($kept[$kind], $typeSettings, $context, $languageNames, $notes);
        }
        $flagsRulesRemoveBy = $this->flagsRulesRemoveBy($recipes);
        foreach ($settings as $kind => $typeSettings) {
            $this->applyNames($kept[$kind], $typeSettings, $this->namesFor($kept[$kind], $languageNames, $context), $context, $flagsRulesRemoveBy);
        }
        $keptTracks = [...$kept['video'], ...$kept['audio'], ...$kept['text']];
        $matchCounts += $this->applyAfterRules($snapshot, $keptTracks, $recipes, $context, $this->namesFor($keptTracks, $languageNames, $context), $warnings);

        $ordered = [];
        foreach ($kept as $kind => $kindKept) {
            $removed = array_filter($this->ofKind($tracks, $settings[$kind]->kind), static fn(TrackCompiledStream $track): bool => $track->removed);
            array_push($ordered, ...$kindKept, ...$removed);
        }
        array_push($notes, ...$this->multipleDefaultNotes($snapshot, $ordered));

        $streams = array_map(static fn(TrackCompiledStream $track): array => [
            'kind' => $track->source->streamKind->value,
            'default' => $track->projectedFlag('default'),
        ], array_values(array_filter($ordered, static fn(TrackCompiledStream $track): bool => !$track->removed)));
        $refusal = Mp4TrackDefaults::refusalReason($snapshot->container, $streams);
        if ($refusal !== null) {
            $refusedKind = Mp4TrackDefaults::refusedKind($snapshot->container, $streams);
            $notes[] = new TrackCompilationNote(TrackCompilationNoteCode::Mp4WithoutDefault, StreamKind::tryFrom($refusedKind === 'subtitle' ? 'text' : (string) $refusedKind), $refusal);
            return $this->skipped($snapshot, $warnings, $notes, $matchCounts, $presetLabels);
        }
        // Only what the presets change counts, as TrackEditDefaultProjection::written() says.
        $written = array_map(static fn(TrackCompiledStream $track): array => [
            'kind' => $track->source->streamKind->value,
            'language' => $track->language === $track->source->language ? '' : $track->languageTag(),
            'flags' => array_map(static fn(string $flag): ?bool => ($track->flags[$flag] ?? TrackFlagEdit::Leave)->value(), array_combine(array_keys(MovTrackLimits::FLAGS), array_keys(MovTrackLimits::FLAGS))),
        ], array_values(array_filter($ordered, static fn(TrackCompiledStream $track): bool => !$track->removed)));
        $unheld = MovTrackLimits::unheld($snapshot->container, $written);
        if ($unheld !== null) {
            $refusedKind = MovTrackLimits::refusedKind($snapshot->container, $written);
            $notes[] = new TrackCompilationNote(TrackCompilationNoteCode::MovCannotHold, StreamKind::tryFrom($refusedKind === 'subtitle' ? 'text' : (string) $refusedKind), (string) MovTrackLimits::refusalReason($snapshot->container, $written), $unheld);
            return $this->skipped($snapshot, $warnings, $notes, $matchCounts, $presetLabels);
        }

        return new TrackCompilationPreview(
            mediaFileId: $snapshot->mediaFileId,
            path: $snapshot->path,
            container: $snapshot->container,
            tracks: $ordered,
            warnings: array_values(array_unique($warnings, SORT_REGULAR)),
            provenance: $this->provenance($ordered),
            matchCounts: $matchCounts,
            notes: $notes,
            presetLabels: $presetLabels,
        );
    }

    /**
     * @param list<TrackRecipeV2> $recipes
     * @return array{video: TrackTypeSettings, audio: TrackTypeSettings, text: TrackTypeSettings}
     */
    private function effectiveSettings(array $recipes): array
    {
        return [
            'video' => $this->mergedSettings(StreamKind::Video, $recipes),
            'audio' => $this->mergedSettings(StreamKind::Audio, $recipes),
            'text' => $this->mergedSettings(StreamKind::Text, $recipes),
        ];
    }

    /**
     * Each setting of one type from the first recipe that does not leave it as is.
     *
     * @param list<TrackRecipeV2> $recipes
     */
    private function mergedSettings(StreamKind $kind, array $recipes): TrackTypeSettings
    {
        $merged = TrackRecipeV2Factory::typeSettings($kind);
        $keep = $merged->keep;
        $order = $merged->order;
        $default = $merged->default;
        $missingLanguage = $merged->missingLanguage;
        $names = $merged->names;
        $forced = $merged->forced;
        $sdh = $merged->sdh;
        foreach (array_reverse($recipes) as $recipe) {
            $own = $recipe->settingsFor($kind);
            $keep = $own->keep->isLeave() ? $keep : $own->keep;
            $order = $own->order->isLeave() ? $order : $own->order;
            $default = $own->default->isLeave() ? $default : $own->default;
            $missingLanguage = $own->missingLanguage->isLeave() ? $missingLanguage : $own->missingLanguage;
            $names = $own->names->isLeave() ? $names : $own->names;
            $forced = $own->forced === FlagMode::Leave ? $forced : $own->forced;
            $sdh = $own->sdh === FlagMode::Leave ? $sdh : $own->sdh;
        }

        return TrackRecipeV2Factory::typeSettings($kind, $keep, $order, $default, $missingLanguage, $names, $forced, $sdh);
    }

    /**
     * Runs every enabled Before rule on source values and returns how many tracks each matched.
     *
     * @param list<TrackCompiledStream> $tracks
     * @param list<TrackRecipeV2> $recipes
     * @param list<TrackCompilationWarning> $warnings
     * @return array<string, int>
     */
    private function applyCustomRules(TrackFileSnapshot $snapshot, array $tracks, array $recipes, TrackCompileContext $context, array &$warnings): array
    {
        $kindCounts = $this->kindCounts($snapshot);
        $originalLanguage = $context->originalLanguage ?? 'und';
        $matchCounts = [];
        foreach ($recipes as $recipe) {
            foreach ($recipe->customRules as $rule) {
                if (!$rule->enabled || $rule->timing !== CustomRuleTiming::Before) {
                    continue;
                }
                $matched = 0;
                foreach ($tracks as $track) {
                    $result = $this->conditionEvaluator->evaluate($rule->match, $track, $originalLanguage, $kindCounts, leavesUnknownOriginal: $rule->edits->disposition !== 'keep');
                    if ($result === TrackConditionMatch::Unknown) {
                        $warnings[] = TrackCompilationWarning::RuleValueUnreadable;
                    }
                    if ($result !== TrackConditionMatch::Match) {
                        continue;
                    }
                    $matched++;
                    $this->applyEdits($track, $rule->edits, 'custom:' . $rule->id);
                }
                $matchCounts[$rule->id] = $matched;
            }
        }

        return $matchCounts;
    }

    /**
     * Runs every enabled After rule on the kept tracks as the standard rules left them and
     * returns how many tracks each matched.
     *
     * Every rule reads the same state, so one rule never sees another's edit. A rule higher
     * in the list wins a title or a flag. A rule's title replaces the one Track Names wrote,
     * and every matching rule's transforms then run in rule order.
     *
     * @param list<TrackCompiledStream> $kept
     * @param list<TrackRecipeV2> $recipes
     * @param array<string, string> $languageNames
     * @param list<TrackCompilationWarning> $warnings
     * @return array<string, int>
     */
    private function applyAfterRules(TrackFileSnapshot $snapshot, array $kept, array $recipes, TrackCompileContext $context, array $languageNames, array &$warnings): array
    {
        $kindCounts = $this->kindCounts($snapshot);
        $originalLanguage = $context->originalLanguage ?? 'und';
        $matchCounts = [];
        /** @var array<int, array{base: ?TrackEdits, base_source: string, transforms: list<array{operation:string,value?:string|null,pattern?:string,replacement?:string,flags?:string}>, flags: array<string, array{edit: TrackFlagEdit, source: string}>}> $pending */
        $pending = [];
        foreach ($recipes as $recipe) {
            foreach ($recipe->customRules as $rule) {
                if (!$rule->enabled || $rule->timing !== CustomRuleTiming::After) {
                    continue;
                }
                $matched = 0;
                foreach ($kept as $position => $track) {
                    $result = $this->conditionEvaluator->evaluate($rule->match, $track, $originalLanguage, $kindCounts, CustomRuleTiming::After);
                    if ($result === TrackConditionMatch::Unknown) {
                        $warnings[] = TrackCompilationWarning::RuleValueUnreadable;
                    }
                    if ($result !== TrackConditionMatch::Match) {
                        continue;
                    }
                    $matched++;
                    $edits = $pending[$position] ?? ['base' => null, 'base_source' => '', 'transforms' => [], 'flags' => []];
                    $source = 'custom:' . $rule->id;
                    if ($edits['base'] === null && $rule->edits->baseTitleOperation !== 'leave') {
                        $edits['base'] = $rule->edits;
                        $edits['base_source'] = $source;
                    }
                    foreach ($rule->edits->flags as $name => $edit) {
                        if ($edit !== TrackFlagEdit::Leave && !isset($edits['flags'][$name])) {
                            $edits['flags'][$name] = ['edit' => $edit, 'source' => $source];
                        }
                    }
                    array_push($edits['transforms'], ...$rule->edits->titleTransforms);
                    $pending[$position] = $edits;
                }
                $matchCounts[$rule->id] = $matched;
            }
        }
        foreach ($pending as $position => $edits) {
            $track = $kept[$position];
            if ($edits['base'] !== null) {
                $this->titleTransformer->applyBaseTitle($track, $edits['base'], $languageNames);
                $track->provenance['base_title'] = $edits['base_source'];
            }
            $this->titleTransformer->applyTransforms($track, $edits['transforms'], $languageNames);
            foreach ($edits['flags'] as $name => $flag) {
                $track->flags[$name] = $flag['edit'];
                $track->provenance['flag.' . $name] = $flag['source'];
            }
        }

        return $matchCounts;
    }

    /**
     * The number of tracks of each type in the source file.
     *
     * @return array<string, int>
     */
    private function kindCounts(TrackFileSnapshot $snapshot): array
    {
        $kindCounts = [];
        foreach (StreamKind::ordered() as $kind) {
            $kindCounts[$kind->value] = $snapshot->streamCount($kind);
        }

        return $kindCounts;
    }

    private function applyEdits(TrackCompiledStream $track, TrackEdits $edits, string $source): void
    {
        if ($edits->disposition !== 'leave' && !isset($track->provenance['disposition'])) {
            $track->removed = $edits->disposition === 'remove';
            $track->provenance['disposition'] = $source;
        }
        if ($edits->languageOperation === 'set' && !isset($track->provenance['language'])) {
            $track->language = $edits->languageValue ?? 'und';
            $track->provenance['language'] = $source;
        }
        if ($edits->baseTitleOperation !== 'leave' && !isset($track->provenance['base_title'])) {
            $track->baseTitleEdit = $edits;
            $track->provenance['base_title'] = $source;
        }
        foreach ($edits->flags as $name => $edit) {
            if ($edit !== TrackFlagEdit::Leave && !isset($track->provenance['flag.' . $name])) {
                $track->flags[$name] = $edit;
                $track->provenance['flag.' . $name] = $source;
            }
        }
        foreach ($edits->titleTransforms as $transform) {
            $track->titleTransforms[] = $transform;
        }
    }

    /**
     * Whether a setting other than Tracks to Keep, which has a note of its own, reads the
     * original language.
     *
     * @param array<string, TrackTypeSettings> $settings
     */
    private function usesOriginalLanguage(array $settings): bool
    {
        foreach ($settings as $typeSettings) {
            if ($typeSettings->default->mode === DefaultMode::OriginalLanguage
                || $typeSettings->missingLanguage->mode === MissingLanguageMode::OriginalLanguage) {
                return true;
            }
            foreach ($typeSettings->order->isLeave() ? [] : $typeSettings->order->rules as $rule) {
                if ($rule->by === SortCriterion::Language && in_array(TrackRecipeV2::ORIGINAL_LANGUAGE, $rule->values, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Gives the tracks with no language the language Missing Languages names, unless a custom
     * rule set their language.
     *
     * @param list<TrackCompiledStream> $kindTracks
     */
    private function fillMissingLanguages(array $kindTracks, TrackTypeSettings $settings, TrackCompileContext $context): void
    {
        $setting = $settings->missingLanguage;
        $language = match ($setting->mode) {
            MissingLanguageMode::Leave => null,
            MissingLanguageMode::OriginalLanguage => $context->originalLanguage,
            MissingLanguageMode::Language => $setting->language,
        };
        if ($language === null) {
            return;
        }
        $value = $context->writableCode($language);
        foreach ($kindTracks as $track) {
            if (isset($track->provenance['language']) || !$context->hasNoLanguage($track)) {
                continue;
            }
            $track->language = $value;
            $track->provenance['language'] = $settings->kind->value . '.missing_language';
        }
    }

    /**
     * Applies Tracks to Keep and If None Match to one type, and returns the note that skips
     * the file, or null.
     *
     * If None Match applies when this setting removed every track of the type. Keep All Tracks
     * and Skip the File apply too when commentary alone is left, because they save the better
     * tracks. Remove Them would take a track the list keeps, so it leaves the commentary. None
     * removes the tracks on purpose, so If None Match never applies there. A list that names
     * Original Language leaves the type of a title with none on record, because the tracks it
     * would remove may be the original ones. An empty list of Only These Languages keeps every
     * track.
     *
     * @param list<TrackCompiledStream> $kindTracks
     * @param list<TrackCompilationNote> $notes
     */
    private function keep(array $kindTracks, TrackTypeSettings $settings, TrackCompileContext $context, array &$notes): ?TrackCompilationNote
    {
        $settingId = $settings->kind->value . '.keep';
        if ($this->leavesUnknownOriginal($settings, $context)) {
            if ($kindTracks !== []) {
                $notes[] = new TrackCompilationNote(
                    TrackCompilationNoteCode::OriginalLanguageUnknown,
                    $settings->kind,
                    sprintf(NameMark::fromStars('The title has no original language on record, so *Tracks to Keep* leaves every %s as it is.'), self::TRACK_NOUNS[$settings->kind->value]),
                );
            }

            return null;
        }
        if ($settings->keep->keepsEverything()) {
            if ($kindTracks !== []) {
                $notes[] = new TrackCompilationNote(
                    TrackCompilationNoteCode::KeepListEmpty,
                    $settings->kind,
                    sprintf(NameMark::fromStars('*Tracks to Keep* lists no language, so every %s is kept.'), self::TRACK_NOUNS[$settings->kind->value]),
                );
            }

            return null;
        }
        $removed = $this->keepSelector->select($kindTracks, $settings->keep, $settingId, $context);
        $kept = array_filter($kindTracks, static fn(TrackCompiledStream $track): bool => !$track->removed);
        $ifNoneMatch = $settings->keep->ifNoneMatch;
        $countsCommentary = $ifNoneMatch === IfNoneMatch::Remove;
        $anyMatches = array_any($kept, static fn(TrackCompiledStream $track): bool => $countsCommentary || !$context->isCommentary($track));
        if ($removed === 0 || $anyMatches || $settings->keep->mode === KeepMode::None) {
            return null;
        }
        $noun = self::TRACK_NOUNS[$settings->kind->value];
        $reason = $kept === [] ? sprintf(NameMark::fromStars('No %s matches *Tracks to Keep*'), $noun) : sprintf(NameMark::fromStars('No %s but commentary matches *Tracks to Keep*'), $noun);
        if ($ifNoneMatch === IfNoneMatch::SkipFile) {
            return new TrackCompilationNote(
                TrackCompilationNoteCode::FileSkipped,
                $settings->kind,
                $reason . ', so the file is skipped.',
            );
        }
        if ($ifNoneMatch === IfNoneMatch::KeepAll) {
            $this->keepSelector->restore($kindTracks, $settingId);
            $ruleRemoved = array_filter($kindTracks, static fn(TrackCompiledStream $track): bool => $track->removed) !== [];
            $notes[] = new TrackCompilationNote(
                TrackCompilationNoteCode::NoneMatchedKeptAll,
                $settings->kind,
                $ruleRemoved
                    ? sprintf('%s, so every %s a custom rule does not remove is kept. The other settings still apply.', $reason, $noun)
                    : sprintf('%s, so every %s is kept. The other settings still apply.', $reason, $noun),
            );

            return null;
        }
        $notes[] = new TrackCompilationNote(
            TrackCompilationNoteCode::NoneMatchedRemoved,
            $settings->kind,
            sprintf('%s, so every %s is removed.', $reason, $noun),
        );

        return null;
    }

    /** Whether Tracks to Keep leaves a type as it is, because its list names an original language not on record. */
    private function leavesUnknownOriginal(TrackTypeSettings $settings, TrackCompileContext $context): bool
    {
        return $context->originalLanguage === null
            && $settings->keep->mode->readsLanguages()
            && in_array(TrackRecipeV2::ORIGINAL_LANGUAGE, $settings->keep->languages, true);
    }

    /**
     * Sorts the kept tracks of one type by Order, then removes the extra tracks of one
     * language. A track the sort moved records `<type>.order` as its order provenance.
     *
     * @param list<TrackCompiledStream> $kindKept
     * @return list<TrackCompiledStream>
     */
    private function order(array $kindKept, TrackTypeSettings $settings, TrackCompileContext $context): array
    {
        $ordered = $kindKept;
        if (!$settings->order->isLeave()) {
            $ordered = $this->sortRuleSorter->sort($kindKept, $settings->order->rules, $context);
            foreach ($ordered as $position => $track) {
                if ($kindKept[$position] !== $track) {
                    $track->provenance['order'] = $settings->kind->value . '.order';
                }
            }
        }
        if (!$settings->keep->onePerLanguage || $settings->keep->keepsEverything() || $this->leavesUnknownOriginal($settings, $context)) {
            return $ordered;
        }
        $this->keepSelector->removeExtras($ordered, $settings->kind->value . '.keep', $context);

        return array_values(array_filter($ordered, static fn(TrackCompiledStream $track): bool => !$track->removed));
    }

    /**
     * Numbers the kept tracks across the file and within their type.
     *
     * @param array<string, list<TrackCompiledStream>> $kept
     */
    private function number(array $kept): void
    {
        $position = 0;
        foreach ($kept as $kindKept) {
            foreach ($kindKept as $kindPosition => $track) {
                $track->outputOrder = $position++;
                $track->outputKindOrder = $kindPosition;
            }
        }
    }

    /**
     * Makes the first kept track the mode picks the default and clears the flag on every
     * other kept track of the type. A custom rule's default flag stays.
     *
     * A forced subtitle is never picked, which is why Forced Flag runs first, so Track Number
     * passes a forced subtitle's turn to the next one. The rule covers subtitles alone. When
     * nothing matches, no track of the type is the default. An unknown original language leaves
     * the type as it is instead.
     *
     * @param list<TrackCompiledStream> $kept
     * @param array<string, string> $languageNames
     * @param list<TrackCompilationNote> $notes
     */
    private function applyDefault(array $kept, TrackTypeSettings $settings, TrackCompileContext $context, array $languageNames, array &$notes): void
    {
        $setting = $settings->default;
        if ($setting->isLeave() || $kept === []) {
            return;
        }
        if ($setting->mode === DefaultMode::OriginalLanguage && $context->originalLanguage === null) {
            return;
        }
        $chosen = null;
        foreach ($kept as $track) {
            if ($this->isDefaultCandidate($track, $settings, $context)) {
                $chosen = $track;
                break;
            }
        }
        if ($chosen === null && $setting->mode !== DefaultMode::None) {
            $notes[] = $this->noDefaultNote($settings, count($kept), $languageNames);
        }
        foreach ($kept as $track) {
            if (isset($track->provenance['flag.default'])) {
                continue;
            }
            $track->flags['default'] = $track === $chosen ? TrackFlagEdit::On : TrackFlagEdit::Off;
            $track->provenance['flag.default'] = $settings->kind->value . '.default';
        }
    }

    private function isDefaultCandidate(TrackCompiledStream $track, TrackTypeSettings $settings, TrackCompileContext $context): bool
    {
        $setting = $settings->default;
        if ($track->source->streamKind === StreamKind::Text && $context->isForced($track)) {
            return false;
        }

        return match ($setting->mode) {
            DefaultMode::Position => $track->outputKindOrder >= ($setting->position ?? 1) - 1,
            DefaultMode::OriginalLanguage => $context->matchesLanguage($track, TrackRecipeV2::ORIGINAL_LANGUAGE),
            DefaultMode::Language => $setting->language !== null && $context->matchesLanguage($track, $setting->language),
            DefaultMode::None, DefaultMode::Leave => false,
        };
    }

    /** @param array<string, string> $languageNames */
    private function noDefaultNote(TrackTypeSettings $settings, int $keptCount, array $languageNames): TrackCompilationNote
    {
        $noun = self::TRACK_NOUNS[$settings->kind->value];
        $language = (string) $settings->default->language;
        $position = $settings->default->position ?? 1;
        $unforced = $settings->kind === StreamKind::Text ? ' that is not forced' : '';
        $message = match ($settings->default->mode) {
            DefaultMode::Position => match (true) {
                $keptCount < $position => sprintf(
                    'The file keeps %s, so no %s is number %d and none is the default.',
                    CountFormatter::withNoun($keptCount, $noun, self::TRACK_PLURALS[$settings->kind->value]),
                    $noun,
                    $position,
                ),
                $position === 1 => sprintf('Every %s is forced, so no %s is the default.', $noun, $noun),
                default => sprintf('Every %s from number %d on is forced, so no %s is the default.', $noun, $position, $noun),
            },
            DefaultMode::OriginalLanguage => sprintf('No %s%s is in the original language, so no %s is the default.', $noun, $unforced, $noun),
            // A language with no ISO 639-1 code, such as Middle English, is not in the name map.
            default => sprintf('No %s%s is in %s, so no %s is the default.', $noun, $unforced, $languageNames[strtoupper($language)] ?? $this->languageNormalizer->listedName($language), $noun),
        };

        return new TrackCompilationNote(TrackCompilationNoteCode::NoDefaultMatch, $settings->kind, $message);
    }

    /**
     * Sets one flag of each kept subtitle for Forced Flag or SDH Flag. From Title sets it where
     * `$titleSays` finds the title marks the track, and leaves the rest. Clear removes it.
     *
     * @param list<TrackCompiledStream> $kept
     * @param 'forced'|'hearing_impaired' $flag
     * @param \Closure(TrackCompiledStream): bool $titleSays
     */
    private function applyFlagFromTitle(array $kept, string $flag, FlagMode $mode, \Closure $titleSays): void
    {
        if ($mode === FlagMode::Leave) {
            return;
        }
        $source = $flag === 'forced' ? 'text.forced' : 'text.sdh';
        foreach ($kept as $track) {
            if (isset($track->provenance['flag.' . $flag])) {
                continue;
            }
            if ($mode === FlagMode::FromTitle && !$titleSays($track)) {
                continue;
            }
            $track->flags[$flag] = $mode === FlagMode::Clear ? TrackFlagEdit::Off : TrackFlagEdit::On;
            $track->provenance['flag.' . $flag] = $source;
        }
    }

    /**
     * Rewrites the title of each kept track: a custom rule's base title, else Track Names,
     * then the custom rules' title transforms. Under Template, the first exception whose role
     * the track has replaces the template.
     *
     * Track Names sets the flag of a role the old title alone gave and the new one does not, so
     * a commentary track stays one. The title is written again with the flag, because
     * `{properties}` and an exception read it and a second run would.
     *
     * @param list<TrackCompiledStream> $kept
     * @param array<string, string> $languageNames
     * @param list<string> $flagsRulesRemoveBy
     */
    private function applyNames(array $kept, TrackTypeSettings $settings, array $languageNames, TrackCompileContext $context, array $flagsRulesRemoveBy): void
    {
        $names = $settings->names;
        foreach ($kept as $track) {
            if ($track->baseTitleEdit !== null) {
                $this->titleTransformer->applyBaseTitle($track, $track->baseTitleEdit, $languageNames);
            } elseif (!$names->isLeave()) {
                $operation = match ($names->mode) {
                    NamesMode::LanguageName => 'language_name',
                    NamesMode::Template => 'template',
                    NamesMode::Clear => 'set',
                    NamesMode::Leave => 'leave',
                };
                $source = $settings->kind->value . '.names';
                $track->provenance['base_title'] = $source;
                do {
                    $value = $names->mode === NamesMode::Template ? $this->templateFor($track, $names, $context) : '';
                    $this->titleTransformer->applyBaseTitleOperation($track, $operation, $value, $languageNames);
                    $this->titleTransformer->applyTransforms($track, $track->titleTransforms, $languageNames);
                    $lost = array_diff($context->flagsOnlyTheTitleGives($track, $track->title), $flagsRulesRemoveBy);
                    foreach ($lost as $flag) {
                        $track->flags[$flag] = TrackFlagEdit::On;
                        $track->provenance['flag.' . $flag] = $source;
                    }
                } while ($lost !== []);
                continue;
            }
            $this->titleTransformer->applyTransforms($track, $track->titleTransforms, $languageNames);
        }
    }

    /**
     * The flags an enabled rule that removes tracks tests. Track Names sets none of them, because
     * the next run of the same presets would remove the track for it.
     *
     * @param list<TrackRecipeV2> $recipes
     * @return list<string>
     */
    private function flagsRulesRemoveBy(array $recipes): array
    {
        $fields = [];
        foreach ($recipes as $recipe) {
            foreach ($recipe->customRules as $rule) {
                if ($rule->enabled && $rule->edits->disposition === 'remove') {
                    array_push($fields, ...$this->conditionFields($rule->match));
                }
            }
        }
        $flags = TrackRoleDetector::FLAGS_OF_TITLES;

        // The service kind is read from the same flags.
        return in_array('service_kind', $fields, true) ? $flags : array_values(array_intersect($flags, $fields));
    }

    /** @return list<string> */
    private function conditionFields(TrackConditionGroup $group): array
    {
        $fields = [];
        foreach ($group->children as $child) {
            array_push($fields, ...($child instanceof TrackConditionGroup ? $this->conditionFields($child) : [$child->field]));
        }

        return $fields;
    }

    /** The template of the first exception whose role the track has, else the setting's own. */
    private function templateFor(TrackCompiledStream $track, NamesSetting $names, TrackCompileContext $context): ?string
    {
        foreach ($names->exceptions as $exception) {
            if ($context->hasRole($track, $exception->role)) {
                return $exception->template;
            }
        }

        return $names->template;
    }

    /**
     * The language names with an entry for each kept track's own tag, so a three-letter tag
     * such as `jpn` reads as its name.
     *
     * @param list<TrackCompiledStream> $kept
     * @param array<string, string> $languageNames
     * @return array<string, string>
     */
    private function namesFor(array $kept, array $languageNames, TrackCompileContext $context): array
    {
        foreach ($kept as $track) {
            $language = $track->language;
            if (isset($languageNames[$language]) || isset($languageNames[strtoupper($language)])) {
                continue;
            }
            $code = $context->code($language);
            if ($code !== null && isset($languageNames[strtoupper($code)])) {
                $languageNames[$language] = $languageNames[strtoupper($code)];
            }
        }

        return $languageNames;
    }

    /**
     * @param list<TrackCompilationWarning> $warnings
     * @param list<TrackCompilationNote> $notes
     * @param array<string, int> $matchCounts
     * @param list<string> $presetLabels
     */
    private function skipped(TrackFileSnapshot $snapshot, array $warnings, array $notes, array $matchCounts, array $presetLabels): TrackCompilationPreview
    {
        $reason = '';
        foreach ($notes as $note) {
            if ($note->code->skipsTheFile()) {
                $reason = $note->message;
            }
        }

        return new TrackCompilationPreview(
            mediaFileId: $snapshot->mediaFileId,
            path: $snapshot->path,
            container: $snapshot->container,
            tracks: $this->sourceTracks($snapshot),
            warnings: array_values(array_unique($warnings, SORT_REGULAR)),
            matchCounts: $matchCounts,
            notes: $notes,
            presetLabels: $presetLabels,
            skipped: true,
            skipReason: $reason,
        );
    }

    /** @return list<TrackCompiledStream> */
    private function sourceTracks(TrackFileSnapshot $snapshot): array
    {
        return array_map(static fn(TrackSnapshot $track): TrackCompiledStream => TrackCompiledStreamFactory::fromSnapshot($track), $snapshot->tracks);
    }

    /**
     * @param list<TrackCompiledStream> $tracks
     * @return list<TrackCompiledStream>
     */
    private function ofKind(array $tracks, StreamKind $kind, bool $keptOnly = false): array
    {
        return array_values(array_filter(
            $tracks,
            static fn(TrackCompiledStream $track): bool => $track->source->streamKind === $kind && !($keptOnly && $track->removed),
        ));
    }

    /**
     * @param list<TrackCompiledStream> $tracks
     * @return array<string, string>
     */
    private function provenance(array $tracks): array
    {
        $provenance = [];
        foreach ($tracks as $track) {
            foreach ($track->provenance as $property => $source) {
                $provenance[$track->source->streamOrder . '.' . $property] = $source;
            }
        }

        return $provenance;
    }

    /**
     * Reports competing defaults through the canonical language and role detector.
     * @param list<TrackCompiledStream> $tracks
     * @return list<TrackCompilationNote>
     */
    private function multipleDefaultNotes(TrackFileSnapshot $snapshot, array $tracks): array
    {
        $projection = TrackOutputProjectionFactory::compiled($snapshot, $tracks);
        $groups = TrackSelectionGroupsFactory::create($this->languageNormalizer, $this->roleDetector);
        $notes = [];
        foreach ($groups->defaults($projection->tracks) as $group) {
            $kind = $group[0]->streamKind;
            $notes[] = new TrackCompilationNote(
                TrackCompilationNoteCode::MultipleDefaults,
                $kind,
                sprintf('More than one equivalent %s is the default.', self::TRACK_NOUNS[$kind->value]),
            );
        }
        return $notes;
    }
}
