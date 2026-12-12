<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Utils\ResultHandler;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;

/**
 * How many titles a scan's provider pass will fetch, counted before the pass, so the scan's bar
 * sizes the pass by its fetches rather than by the walk's new titles. See
 * docs/LIBRARY_SCAN_CONTRACT.md "The progress bar spends time".
 *
 * A title of the pass's scope is due when its row is missing, its last fetch failed, or it was
 * asked in another language or country than the install's, and the owed titles the pass takes are
 * due too, which for a pass that does not fetch every title is at most a thousand beyond its scope.
 * An `Every` pass fetches its whole scope and the whole owed list. The count leaves out what only the pass
 * learns, a moved id or a series wanting its episodes in another order, and a title's own choice
 * of language, so it can fall short, and the pass's own pace sizes the rest once it has run.
 */
readonly class MetadataProviderDueTitles
{
    public function __construct(
        private ProviderAvailability $availability,
        private MetadataProviderScanPhases $phases,
        private MetadataProviderTitleRepository $rows,
        private MetadataProviderOwedFetchRepository $owed,
        private ConnectionRepository $connections,
        private MetadataChoiceResolver $choices,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The titles the pass covers, the most any one connection of the type will fetch, and how many
     * of those are series. Null when the pass has no count to give, as the refresh has none.
     *
     * Inside a fence over selected paths only the owed titles the fence holds count, because only
     * they are fetched, see {@see MetadataProviderScanPhases::run()}.
     *
     * @param ScanPaths $changedTitlePaths The scan's changed-title ledger.
     * @return array{titles: int, due: int, dueSeries: int}|null
     */
    public function count(string $type, MetadataProviderPassKind $kind, ScanPaths $changedTitlePaths, ScanFence $fence): ?array
    {
        if ($kind === MetadataProviderPassKind::Refresh) {
            return null;
        }
        $connections = $this->availability->usableConnections($type);
        if ($connections === []) {
            return null;
        }
        ['scope' => $scope, 'inside' => $inside] = $this->phases->scopeOf($kind, $changedTitlePaths, $fence);
        $insideSet = $inside === null ? null : array_fill_keys($inside, true);
        $locale = $this->choices->install();
        $best = null;
        foreach ($connections as $connection) {
            $id = $this->connections->getIdByConfigKey($connection->id)->log($this->resultHandler, __METHOD__);
            if ($id->isFailure() || $id->getValue() < 1) {
                continue;
            }
            $due = $this->rows->dueTitles($id->getValue(), $scope, $locale->providerLanguage, $locale->certificationCountry, $kind === MetadataProviderPassKind::Every)->log($this->resultHandler, __METHOD__);
            $owed = $this->owed->owed($id->getValue())->log($this->resultHandler, __METHOD__);
            if ($due->isFailure() || $owed->isFailure()) {
                continue;
            }
            $titles = $due->getValue();
            $owedIds = self::owedThePassTakes($insideSet === null ? $owed->getValue() : array_intersect_key($owed->getValue(), $insideSet), $scope, $kind);
            $owedIds = array_diff_key($owedIds, $titles);
            if ($owedIds !== []) {
                $owedKinds = $this->rows->dueTitles($id->getValue(), array_keys($owedIds), '', '', true)->log($this->resultHandler, __METHOD__);
                $titles += $owedKinds->isSuccess() ? $owedKinds->getValue() : [];
            }
            $count = ['titles' => count($scope), 'due' => count($titles), 'dueSeries' => count(array_filter($titles))];
            if ($best === null || $count['due'] > $best['due']) {
                $best = $count;
            }
        }

        return $best;
    }

    /**
     * The owed titles the pass fetches. A pass that does not fetch every title takes the owed
     * titles of its own scope and at most a thousand others, oldest first, as
     * {@see \App\MetadataProvider\MetadataProviderTitleSync} takes them, so the count holds no more
     * of them than the pass fetches. An `Every` pass takes the whole list.
     *
     * @param array<int, bool> $owed The owed titles, oldest first.
     * @param list<int> $scope
     * @return array<int, bool>
     */
    private static function owedThePassTakes(array $owed, array $scope, MetadataProviderPassKind $kind): array
    {
        if ($kind === MetadataProviderPassKind::Every) {
            return $owed;
        }
        $inScope = array_fill_keys($scope, true);

        return array_intersect_key($owed, $inScope)
            + array_slice(array_diff_key($owed, $inScope), 0, SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS, true);
    }
}
