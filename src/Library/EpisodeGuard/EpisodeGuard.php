<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;

/**
 * Marks the files a media server shows as another episode or with no match, and takes the mark off
 * when the server agrees. It runs inside the merge, after the episode map, and asks no server.
 */
class EpisodeGuard
{
    /**
     * Specials Shown as Another Episode: while it is on, a special whose match is sure is judged as a
     * regular episode is, and while it is off no special is marked and a special's mark goes.
     */
    public const string SPECIALS_SETTING = 'episode_guard.specials';

    public function __construct(
        private readonly ShownEpisodeRepository $repository,
        private readonly Config $config,
    ) {}

    /**
     * @param list<int> $titleIds
     * @param ChangedRows|null $changes Takes the entry of each mark set, changed, or taken off.
     * @return Result<int> The marks set, changed, or taken off.
     */
    public function check(array $titleIds, ?ChangedRows $changes = null): Result
    {
        $changed = 0;
        $specials = $this->config->settingBool(self::SPECIALS_SETTING);
        foreach (array_chunk($titleIds, SettingsRegistry::EPISODE_MAP_TITLE_CHUNK) as $chunk) {
            $shown = $this->repository->suspects(array_values($chunk), $specials);
            if ($shown->isFailure()) {
                return Result::databaseFailure($shown->getMessage())->withCategory(LogCategory::forClass(self::class));
            }
            $marks = [];
            $markedEntries = [];
            foreach ($shown->getValue() as $episode) {
                $kind = $episode->kind();
                if ($kind !== $episode->stored) {
                    $marks[$episode->rowId] = ['from' => $episode->stored, 'to' => $kind];
                    $markedEntries[] = $episode->entryId;
                }
            }
            $saved = $this->repository->mark($marks);
            if ($saved->isFailure()) {
                return $saved;
            }
            $changed += $saved->getValue();
            foreach ($markedEntries as $entryId) {
                $changes?->entry($entryId);
            }
        }

        return Result::successWithInt($changed, sprintf('%s changed.', CountFormatter::withNoun($changed, 'media server episode mark', 'media server episode marks')), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
