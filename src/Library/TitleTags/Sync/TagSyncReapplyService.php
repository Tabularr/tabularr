<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagService;

/** Saves sync settings and reapplies enabled creation options to eligible existing tags. */
final readonly class TagSyncReapplyService
{
    public function __construct(
        private TagSyncSettingsService $settings,
        private TagSyncCreatedTagRepository $createdTags,
        private TagNameSmartCaseConverter $smartCaseConverter,
        private TagAppearancePicker $appearance,
        private TitleTagService $tags,
        private TitleTagRepository $tagRepository,
        private MediaWriteTransaction $transaction,
    ) {}

    /** @return Result<int> tags whose name, color or icon changed */
    public function eligibleCount(int $connectionId): Result
    {
        $tags = $this->createdTags->eligible($connectionId);

        return $tags->isFailure()
            ? $tags
            : Result::successWithInt(count($tags->getValue()), 'Eligible imported tags counted.', LogLevel::Debug);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result<array{changed: int, name_conflicts: int}>
     */
    public function saveAndReapply(int $connectionId, array $input): Result
    {
        $candidate = $this->settings->candidate($connectionId, $input);
        if ($candidate->isFailure()) {
            return $candidate;
        }
        if ($candidate->getValue()->mode === TagSyncMode::Off) {
            return Result::invalidArgumentFailure('Turn on tag sync before reapplying its options.');
        }

        $outcome = $this->transaction->run(function () use ($connectionId, $input): Result {
            $eligible = $this->createdTags->eligible($connectionId);
            if ($eligible->isFailure()) {
                return $eligible;
            }
            $saved = $this->settings->save($connectionId, $input);
            if ($saved->isFailure()) {
                return $saved;
            }
            $settings = $saved->getValue();
            $changed = 0;
            $nameConflicts = 0;
            foreach ($eligible->getValue() as $tag) {
                $label = $this->smartCaseConverter->convert(
                    $tag['label'],
                    $settings->cleanSeparators,
                    $settings->smartCase,
                    $settings->keepShortUpper,
                );
                if ($label !== $tag['label']) {
                    $available = $this->tagRepository->labelAvailable(TitleTagService::normalizeLabel($label), $tag['id']);
                    if ($available->isFailure()) {
                        return $available;
                    }
                    if (!$available->getValue()) {
                        $label = $tag['label'];
                        $nameConflicts++;
                    }
                }
                $seed = $connectionId . ':' . $tag['remote_key'];
                $color = $settings->groupColors ? $tag['group_color']
                    : ($settings->color ?? ($settings->randomColors ? $this->appearance->color(true, $seed . ':color') : $tag['color']));
                $icon = $settings->groupIcons ? $tag['group_icon']
                    : ($settings->icon ?? ($settings->randomIcons ? $this->appearance->icon(true, $seed . ':icon') : $tag['icon']));
                $followColor = $settings->groupColors;
                $followIcon = $settings->groupIcons;
                if ($label === $tag['label'] && $color === $tag['color'] && $icon === $tag['icon']
                    && $followColor === $tag['follow_group_color']
                    && $followIcon === $tag['follow_group_icon']) {
                    continue;
                }
                $updated = $this->tags->save(
                    $tag['id'],
                    $label,
                    $tag['description'],
                    $color,
                    $icon,
                    $tag['sort_order'],
                    followGroupColor: $followColor,
                    followGroupIcon: $followIcon,
                );
                if ($updated->isFailure()) {
                    return $updated;
                }
                $changed++;
            }

            return Result::successWithArray(
                ['changed' => $changed, 'name_conflicts' => $nameConflicts],
                sprintf('Reapplied sync options to %s.', CountFormatter::withNoun($changed, 'tag', 'tags')),
            );
        });

        return $outcome instanceof Result
            ? $outcome
            : Result::databaseFailure('Could not reapply the tag sync options.');
    }
}
