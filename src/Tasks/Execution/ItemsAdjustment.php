<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;

/**
 * The Choose Items kind of a staged output's adjustment, {@see StagedAdjustmentKind::ChooseItems}:
 * the dialog that lists the items a task chose for a file, such as the tracks a track removal
 * removed or the parts a join joined, and runs the task again with the items a person keeps,
 * leaves out, or puts in another order.
 *
 * The task carries the items in its file report as the adjustment, each with an ID of its own, a
 * label, a line that says why the task chose as it did, and whether the task kept it, so the dialog
 * opens on what the task did. Apply runs the task through {@see StagedRerun} with a
 * {@see \App\Tasks\Plans\ChosenItemsPlan} of the person's choices, so the old output goes to the
 * trash only once the new one exists, and the person chooses whether the new output waits in
 * Staged Files or is installed at once, as Adjust Cuts asks.
 */
class ItemsAdjustment
{
    /**
     * The key of a report's adjustment that says every item kept leaves the original as it is,
     * which holds where the items are what the task takes out of the file, such as the tracks a
     * track removal removes, and not where they are what the task puts together, such as the
     * parts of a join.
     */
    public const string KEEPING_ALL_IS_ORIGINAL = 'keeping_all_is_original';

    /**
     * The key of a report's adjustment that says no item kept leaves the original as it is, which
     * holds where the items are what the task adds to the file, such as the audio tracks Add Stereo
     * AAC Track adds.
     */
    public const string KEEPING_NONE_IS_ORIGINAL = 'keeping_none_is_original';

    /**
     * The key of a report's adjustment that lists MediaInfo's formats of the tracks its items name,
     * each as {@see \App\Tasks\TrackEdit\TrackLabel::format()} gives it, so the dialog and the
     * Staged Files page name each as the media table does, TrueHD for "MLP FBA", through
     * {@see ReportFormatNames}, while the labels keep MediaInfo's own.
     */
    public const string FORMATS = 'formats';

    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly TaskRegistry           $taskRegistry,
        private readonly StagedRerun            $rerun,
        private readonly ResultHandler          $resultHandler,
        private readonly Config                 $config,
    ) {}

    /**
     * What the dialog draws for staged row `$stagedId`: the task's items in the task's order, each
     * as the task left it.
     *
     * @return Result<array<string, mixed>>
     */
    public function forStaged(int $stagedId): Result
    {
        $staged = $this->stagedRow($stagedId);
        if ($staged->isFailure()) {
            return $staged;
        }
        ['row' => $row, 'definition' => $definition, 'adjustment' => $declared, 'items' => $items] = $staged->getValue();

        return Result::successWithArray([
            'staged_id' => $row->id,
            'title' => $declared->text('label'),
            'task_label' => $definition->getLabel(),
            'item' => $declared->text('item'),
            'items_name' => $declared->text('items'),
            'orders' => $declared->flag('orders'),
            'kept_line' => $declared->text('kept'),
            'left_line' => $declared->text('left'),
            'file_name' => PathNormalizer::baseName($row->sourcePath),
            'items' => $items,
            'keeping_all_is_original' => $staged->getValue()['keepingAllIsOriginal'],
            'keeping_none_is_original' => $staged->getValue()['keepingNoneIsOriginal'],
            'trim_line' => self::trimLine($row->report->adjustment ?? [], $definition->stagedAdjustmentOf(StagedAdjustmentKind::Timeline)?->text('label') ?? ''),
        ], 'Read the items of the staged output.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs the task again for staged row `$stagedId` with the person's items, each by its ID with
     * whether it is kept, in the person's order. A choice that is what the task did already starts
     * nothing.
     *
     * @param list<array{id: string, kept: bool}> $chosen
     * @return Result<mixed>
     */
    public function applyStaged(int $stagedId, array $chosen, string $then): Result
    {
        $staged = $this->stagedRow($stagedId);
        if ($staged->isFailure()) {
            return $staged;
        }
        ['row' => $row, 'adjustment' => $declared, 'items' => $items, 'keepingAllIsOriginal' => $keepingAllIsOriginal, 'keepingNoneIsOriginal' => $keepingNoneIsOriginal] = $staged->getValue();
        $known = array_map(static fn(array $item): string => $item['id'], $items);
        $given = array_map(static fn(array $item): string => $item['id'], $chosen);
        $sortedKnown = $known;
        $sortedGiven = $given;
        sort($sortedKnown);
        sort($sortedGiven);
        if ($sortedKnown !== $sortedGiven) {
            return self::refusal('The ' . $declared->text('items') . ' of this output changed since the dialog read them. Open it again.');
        }
        foreach ($items as $index => $item) {
            if ($item['fixed'] && ($chosen[$index] ?? null) !== ['id' => $item['id'], 'kept' => true]) {
                return self::refusal($item['label'] . ' stays where it is and stays kept, so choose the other ' . $declared->text('items') . '.');
            }
        }
        if (self::keptIds($chosen) === self::keptIds($items)) {
            return self::refusal('These are the ' . $declared->text('items') . ' the output already has, so nothing runs again.');
        }

        // Where the items are what the task takes out of the file, every one kept is the original
        // as it is, which Reject keeps, while every part of a join kept is the whole join.
        if ($keepingAllIsOriginal && array_all($chosen, static fn(array $item): bool => $item['kept'])) {
            return self::refusal('Keeping every ' . $declared->text('item') . ' leaves the original as it is, so reject the output instead.');
        }
        // Where the items are what the task adds to the file, none kept is the original as it is.
        if ($keepingNoneIsOriginal && !array_any($chosen, static fn(array $item): bool => $item['kept'])) {
            return self::refusal('Keeping no ' . $declared->text('item') . ' leaves the original as it is, so reject the output instead.');
        }

        return $this->rerun->launch([$row->id], [FinishedOutput::OPTION => self::finishedOutput($then)], [], [
            'version' => 1,
            'entries' => [['media_file_id' => $row->mediaFileId, 'path' => $row->sourcePath, 'items' => $chosen]],
        ]);
    }

    /**
     * The staged row, its task, the task's Choose Items declaration, and the items its report
     * carries, or the refusal of a row that is gone, being installed, of a task that offers no
     * items, or of a row staged before its task offered them.
     *
     * @return Result<array{row: StagedOutput, definition: TaskDefinition, adjustment: StagedAdjustment, items: list<array{id: string, label: string, detail: string, kept: bool, fixed: bool}>, keepingAllIsOriginal: bool, keepingNoneIsOriginal: bool}>
     */
    private function stagedRow(int $stagedId): Result
    {
        $found = $this->stagedOutputs->find($stagedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $row = $found->getValue();
        if (!$row instanceof StagedOutput) {
            return Result::fileNotFoundFailure(NameMark::fromStars('This file no longer waits in *Staged Files*, because it was accepted or rejected.'), LogLevel::Notice)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $busy = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        if ($busy->isFailure()) {
            return $busy;
        }
        if (isset($busy->getValue()[$row->id])) {
            return self::refusal(PathNormalizer::baseName($row->sourcePath) . ' is being installed now, so it cannot be adjusted.');
        }
        $definition = $this->taskRegistry->get($row->taskKey);
        $declared = $definition?->stagedAdjustmentOf(StagedAdjustmentKind::ChooseItems);
        if ($definition === null || $declared === null) {
            return self::refusal(($definition?->getLabel() ?? 'This task') . ' offers no items to choose.');
        }
        // The tracks are named as the media table names their formats, so the dialog and its refusals read as the page does.
        $items = self::itemsOf($row->report === null ? [] : ReportFormatNames::shown($row->report, $this->config->settingBool('ui.mediainfo_friendly_labels'))->adjustment);
        if ($items === []) {
            return self::refusal('This output was staged before ' . $definition->getLabel() . ' kept its ' . $declared->text('items') . NameMark::fromStars(', so they cannot be chosen here. *Run Again with Other Options* runs it again.'));
        }

        return Result::successWithArray(['row' => $row, 'definition' => $definition, 'adjustment' => $declared, 'items' => $items, 'keepingAllIsOriginal' => Cast::toBool($row->report->adjustment[self::KEEPING_ALL_IS_ORIGINAL] ?? false), 'keepingNoneIsOriginal' => Cast::toBool($row->report->adjustment[self::KEEPING_NONE_IS_ORIGINAL] ?? false)]);
    }

    /**
     * The items a report's adjustment carries, each with an ID, or none for an adjustment of
     * another kind. A fixed item stays where the task put it and stays kept, as a join's part 1
     * does, because the joined file takes its place.
     *
     * @param array<string, mixed> $adjustment
     * @return list<array{id: string, label: string, detail: string, kept: bool, fixed: bool}>
     */
    public static function itemsOf(array $adjustment): array
    {
        if (($adjustment['kind'] ?? null) !== StagedAdjustmentKind::ChooseItems->value || !is_array($adjustment['items'] ?? null)) {
            return [];
        }
        $items = [];
        foreach ($adjustment['items'] as $item) {
            $id = is_array($item) ? Cast::toString($item['id'] ?? '') : '';
            if ($id !== '' && is_array($item)) {
                $items[] = ['id' => $id, 'label' => Cast::toString($item['label'] ?? ''), 'detail' => Cast::toString($item['detail'] ?? ''), 'kept' => Cast::toBool($item['kept'] ?? false), 'fixed' => Cast::toBool($item['fixed'] ?? false)];
            }
        }

        return $items;
    }

    /**
     * The line beside Apply on an output that a timeline adjustment of the same task cut stretches
     * out of, as Trim at the Joins cuts them out of a join, which names each stretch, because the
     * task runs again with the person's items and no stretch cut out, since a stretch marked on
     * one order of the parts lies elsewhere in another. It is empty for an output with no stretch
     * cut out. The stretches cut out lie between the stretches the output keeps, in the times of
     * the parts joined whole, which the adjustment's `whole` gives the length of.
     *
     * @param array<string, mixed> $adjustment
     */
    private static function trimLine(array $adjustment, string $label): string
    {
        $also = is_array($adjustment['also'] ?? null) ? $adjustment['also'] : [];
        $timeline = array_find($also, static fn(mixed $entry): bool => is_array($entry) && ($entry['kind'] ?? null) === StagedAdjustmentKind::Timeline->value);
        if (!is_array($timeline) || $label === '' || !is_array($timeline['kept'] ?? null) || $timeline['kept'] === []) {
            return '';
        }
        $cut = [];
        $at = 0.0;
        foreach ($timeline['kept'] as $stretch) {
            if (!is_array($stretch)) {
                continue;
            }
            $from = Cast::toFloat($stretch[0] ?? 0.0);
            if ($from - $at > 0.0005) {
                $cut[] = DurationFormatter::position($at) . ' to ' . DurationFormatter::position($from);
            }
            $at = Cast::toFloat($stretch[1] ?? $at);
        }
        $whole = Cast::toFloat($timeline['whole'] ?? $at);
        if ($whole - $at > 0.0005) {
            $cut[] = DurationFormatter::position($at) . ' to ' . DurationFormatter::position($whole);
        }
        if ($cut === []) {
            return '';
        }

        return $label . ' cut out ' . ListWords::joined($cut) . ', and the new output keeps ' . (count($cut) === 1 ? 'that stretch.' : 'those stretches.');
    }

    /**
     * The IDs of the kept items in their order, which is all that makes the output, so a left-out
     * item's place in the list counts for nothing.
     *
     * @param list<array{id: string, kept: bool}> $items
     * @return list<string>
     */
    private static function keptIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item['kept']) {
                $ids[] = $item['id'];
            }
        }

        return $ids;
    }

    /** The Finished Output Apply's choice runs with. */
    private static function finishedOutput(string $then): string
    {
        return $then === TimelineAdjustment::THEN_INSTALL ? FinishedOutput::Install->value : FinishedOutput::AlwaysWait->value;
    }

    /** @return Result<never> */
    private static function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
