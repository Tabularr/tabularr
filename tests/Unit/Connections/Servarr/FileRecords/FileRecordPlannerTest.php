<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\FileRecords;

use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFileRecordClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\FileRecords\FileRecordPlanner;
use App\Connections\Servarr\FileRecords\ServarrFileRecordLists;
use App\Connections\Servarr\FileRecords\ServarrNameReader;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\FileRecords\TitleFileRecords;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\FakeSonarrRecords as Sonarr;
use Tests\Support\Logging\SpyLogger;

/**
 * What Lidarr and Radarr do differently with the records of renamed files. `ServarrFileRecordsTest` tests the
 * rest with a Sonarr. The answers are the ones a lab Lidarr and a lab Radarr 6.3.0 gave.
 */
final class FileRecordPlannerTest extends TestCase
{
    private const string FOLDER = '/media/Title (2018)';

    /**
     * Lidarr keeps the record at the path of a track that another one replaced, where the new one is no better,
     * and reads its quality and its size again. A person who changed a record changes no size.
     */
    public function testARecordLidarrReadAgainIsNoPersonsChange(): void
    {
        $one = $this->record(1, [11], 'G1', Sonarr::BLURAY, size: 100);
        $two = $this->record(2, [12], 'G2', Sonarr::WEBDL, size: 200);
        $reread = [
            'one' => $this->record(1, [11], 'G1', Sonarr::HDTV, size: 200),
            'two' => $this->record(2, [12], 'G2', Sonarr::HDTV, size: 100),
        ];
        $files = [$this->owed('one', 'two', $one, $two), $this->owed('two', 'one', $two, $one)];

        self::assertSame(['two' => '11 G1 Bluray-1080p', 'one' => '12 G2 WEBDL-1080p'], $this->planned('lidarr', $reread, $files));

        $changed = ['one' => $this->record(1, [11], 'G1', Sonarr::HDTV, size: 100), 'two' => $two];
        self::assertSame(['two'], array_keys($this->planned('lidarr', $changed, $files)), 'the record a person changed stays');

        $regrouped = ['one' => $this->record(1, [11], 'Mine', Sonarr::HDTV, size: 200), 'two' => $reread['two']];
        self::assertSame(['two'], array_keys($this->planned('lidarr', $regrouped, $files)), 'the record a person changed stays');
    }

    /** Radarr shows the file of a movie that it read last, so the one it showed before is imported last. */
    public function testTheFileRadarrShowedIsShownAgain(): void
    {
        $shown = $this->record(1, [7], 'G1', Sonarr::BLURAY);
        $other = $this->record(2, [7], 'G2', Sonarr::WEBDL, isMain: false);
        $now = ['shown' => $this->record(1, [7], 'G1', Sonarr::BLURAY, isMain: false), 'new' => $this->record(3, [7], '', Sonarr::HDTV)];

        self::assertSame(
            ['shown' => '7 G1 Bluray-1080p shown', 'new' => '7 G2 WEBDL-1080p'],
            $this->planned('radarr', $now, [$this->owed('shown', 'shown', $shown, $shown), $this->owed('other', 'new', $other, null)]),
        );
    }

    /** A file Radarr has no record of takes the path of one that it has, whose details belong to the other file. */
    public function testAFileWithoutARecordDoesNotTakeTheDetailsOfTheOther(): void
    {
        $own = $this->record(1, [7], 'G1', Sonarr::BLURAY);

        self::assertSame(
            ['extra' => '7 G1 Bluray-1080p shown', 'movie' => '7  HDTV-1080p'],
            $this->planned('radarr', ['movie' => $own], [$this->owed('movie', 'extra', $own, null), $this->owed('extra', 'movie', null, $own)]),
        );
    }

    /**
     * @param array<string, ManagedFileRecord> $now The records after the rename, by file name.
     * @param non-empty-list<OwedFileRecord> $files
     * @return array<string, string> What each file is to have, by file name.
     */
    private function planned(string $type, array $now, array $files): array
    {
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $logger = new SpyLogger();
        $answers = new Sonarr();
        $failures = new ServarrFetchFailureTracker();
        $planner = new FileRecordPlanner(new ServarrNameReader(new ServarrFileRecordClient($logger, $answers, $failures)), new ServarrFileRecordLists(
            new ServarrQualityDefinitionClient($logger, $answers, $failures),
            new ServarrLanguageClient($logger, $answers, $failures),
            new ServarrLanguageMapper(new LanguageUtils()),
            new ResultHandler($logger),
        ));
        $byPath = [];
        $paths = [];
        foreach ($now as $name => $record) {
            $path = self::FOLDER . '/' . $name . '.mkv';
            $byPath[PathNormalizer::onDiskKey($path)][] = $record;
            $paths[PathNormalizer::onDiskKey($path)] = $path;
        }
        $context = new ServarrContext($meta, self::FOLDER, 'http://host', 'key', 5, 'Lab', connectionKey: $type);
        $plans = $planner->plan($context, 7, ['id' => 7, 'title' => 'Title'], new TitleFileRecords(5, 7, 'Lab', $byPath, $paths), [], $files);
        self::assertTrue($plans->isSuccess(), $plans->getMessage());

        $planned = [];
        foreach ($plans->getValue() as $plan) {
            $planned[basename($plan->path, '.mkv')] = implode(',', $plan->on) . ' ' . $plan->details->releaseGroup . ' ' . Cast::toString($plan->details->qualityItself()['name'] ?? '') . ($plan->isMain ? ' shown' : '');
        }

        return $planned;
    }

    /**
     * @param list<int> $on
     * @param array<string, mixed> $quality
     */
    private function record(int $id, array $on, string $group, array $quality, bool $isMain = true, int $size = 0): ManagedFileRecord
    {
        return new ManagedFileRecord($id, $on, FileRecordDetails::from([
            'quality'      => ['quality' => $quality, 'revision' => ['version' => 1, 'real' => 0, 'isRepack' => false]],
            'languages'    => [['id' => 1, 'name' => 'English']],
            'releaseGroup' => $group,
        ]), 'eng', $isMain, $size);
    }

    private function owed(string $old, string $new, ?ManagedFileRecord $own, ?ManagedFileRecord $former): OwedFileRecord
    {
        return new OwedFileRecord(1, self::FOLDER, self::FOLDER . "/$old.mkv", self::FOLDER . "/$new.mkv", RenamedFilePlace::Named, 5, 7, ['size' => 1, 'mtime' => 1, 'inode' => 1], $own, null, $former, ProcessIdentity::current());
    }
}
