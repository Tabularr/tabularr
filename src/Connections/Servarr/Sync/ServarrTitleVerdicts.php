<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;

/**
 * Judges a connection's titles without a match: whether it has none of the titles of the pass,
 * which library folders it has none of, and which of those titles it has under another path.
 * The reconcile's closing warnings read the judgement, and the title-by-title reconcile takes it
 * while the catalogs are still held.
 *
 * @phpstan-import-type TitleVerdicts from ServarrSyncPass
 * @phpstan-import-type TitlesJudged from ServarrSyncPass
 */
final class ServarrTitleVerdicts
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository  $mediaManagerSatelliteRepository,
        private readonly MediaManagerTitleRepository  $servarrTitleRepository,
        private readonly ResultHandler           $resultHandler,
        private readonly ServarrTitlesElsewhere  $titlesElsewhere,
    ) {}

    /**
     * Whether the connection has none of the titles of the pass, and the library folders of which
     * it has none, each with its titles, and for both which of those titles it has under another
     * path, by {@see ServarrTitlesElsewhere}. That needs the connection's catalog, so a connection
     * whose catalog was not read, as Lidarr's is not, and the folders of a connection that has none
     * of any title, which its own verdict answers for, are asked nothing more.
     *
     * A connection has none of the titles of the pass where the pass asked it about at least
     * {@see SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES} titles, or about every one of the
     * two or more titles it holds, which {@see \App\Connections\Servarr\Services\ServarrSyncService::releaseTitles()} then keeps all of, so a small
     * connection tells the same three cases.
     *
     * @param TitleVerdicts $verdicts
     * @return TitlesJudged
     */
    public function judgeTitlesWithoutAMatch(ServarrSyncPass $pass, array $verdicts, ?ServarrCatalog $catalog): array
    {
        $none = $verdicts['matched'] === 0 && $verdicts['failed'] === 0 && $verdicts['unmatched'] !== []
            && (count($verdicts['unmatched']) >= SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES || $this->listsNoneItHolds($verdicts));
        $context = $verdicts['context'];
        $found = $none && $catalog !== null ? $this->titlesElsewhere->find($context, $pass->pathMapper($context), $catalog, $verdicts['unmatched']) : null;
        $folders = [];
        foreach ($this->foldersWithoutAMatch($verdicts, $pass->libraryFolders) as $folder => $titles) {
            $folders[$folder] = ['titles' => $titles, 'found' => match (true) {
                $catalog === null => null,
                !$none => $this->titlesElsewhere->find($context, $pass->pathMapper($context), $catalog, $titles),
                $found === null => null,
                default => array_intersect_key($found, $titles),
            }];
        }

        return ['none' => $none, 'found' => $found, 'folders' => $folders];
    }

    /**
     * Whether the pass asked the connection about every one of the two or more titles it holds,
     * which is when {@see \App\Connections\Servarr\Services\ServarrSyncService::releaseTitles()} keeps all of them.
     *
     * @param TitleVerdicts $verdicts
     */
    private function listsNoneItHolds(array $verdicts): bool
    {
        $connectionId = $verdicts['context']->getDbId() ?? 0;
        if ($connectionId < 1 || count($verdicts['unmatched']) < 2) {
            return false;
        }
        $held = $this->servarrTitleRepository->heldTitleIds($connectionId)->log($this->resultHandler, __METHOD__);

        return $held->isSuccess() && count($held->getValue()) > 1 && array_diff_key(array_fill_keys($held->getValue(), true), $verdicts['unmatched']) === [];
    }

    /**
     * The library folders of at least {@see SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES}
     * titles this pass read whole and of which the connection has none, with their titles. A pass
     * over some titles, as a plain scan makes for the ones it found changed, reads a folder whole
     * only where it asked about every title there that has a file.
     *
     * @param TitleVerdicts $verdicts
     * @param list<string> $libraryFolders
     * @return array<string, array<int, string>> the title paths of each folder, by title
     */
    private function foldersWithoutAMatch(array $verdicts, array $libraryFolders): array
    {
        /** @var array<string, array<int, string>> $asked */
        $asked = [];
        foreach ($verdicts['unmatched'] as $titleId => $titlePath) {
            $asked[ServarrSyncNames::libraryFolderOf($titlePath, $libraryFolders)][$titleId] = $titlePath;
        }
        $folders = [];
        foreach ($asked as $folder => $titles) {
            $folder = (string) $folder;
            if ($folder === '' || isset($verdicts['others'][$folder]) || count($titles) < SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES) {
                continue;
            }
            $titlePaths = array_fill_keys(array_map(PathNormalizer::normalize(...), $titles), true);
            $there = $this->mediaManagerSatelliteRepository->titlePathsWithFilesUnder($folder)->log($this->resultHandler, __METHOD__);
            if ($there->isFailure() || array_any($there->getValue(), static fn(string $titlePath): bool => !isset($titlePaths[$titlePath]) && ServarrSyncNames::libraryFolderOf($titlePath, $libraryFolders) === $folder)) {
                continue;
            }
            $folders[$folder] = $titles;
        }

        return $folders;
    }
}
