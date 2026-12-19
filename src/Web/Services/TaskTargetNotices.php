<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MetadataProvider\EpisodeRename\EpisodeRenameNfoFiles;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Nfo\OtherWriters\NfoOtherWriterText;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Rename\RenameToEpisodeOrder;

/**
 * What the Run Task panel says above the options of a task, because of the files chosen. A task
 * that has something to say declares `targetNotices`.
 */
class TaskTargetNotices
{
    public function __construct(
        private readonly EpisodeRenameRepository $series,
        private readonly EpisodeRenameNfoFiles $nfoFiles,
        private readonly ConnectionRegistry $connections,
        private readonly NfoOtherWriterText $otherNfoWriters,
    ) {}

    /**
     * @param string $taskClass The task, by its class.
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     * @return Result<list<string>>
     */
    public function of(string $taskClass, array $mediaFileIds, array $folders): Result
    {
        if ($taskClass === WriteNfoFiles::class) {
            $line = $this->otherNfoWriters->ofChosen($mediaFileIds, $folders);

            return Result::successWithArray($line === '' ? [] : [$line], 'Notices made.', LogLevel::Debug);
        }

        return $taskClass === RenameToEpisodeOrder::class ? $this->ofEpisodeOrder($mediaFileIds, $folders) : Result::successWithArray([], 'Nothing to say.', LogLevel::Debug);
    }

    /**
     * @param list<int> $mediaFileIds
     * @param list<string> $folders
     * @return Result<list<string>>
     */
    private function ofEpisodeOrder(array $mediaFileIds, array $folders): Result
    {
        $titles = $this->series->seriesOf($mediaFileIds, $folders);
        if ($titles->isFailure()) {
            return $titles;
        }
        $servers = $this->series->serversOf($titles->getValue());
        if ($servers->isFailure()) {
            return $servers;
        }
        $managers = $this->series->managersOf($titles->getValue());
        if ($managers->isFailure()) {
            return $managers;
        }
        $notices = [];
        foreach (self::labels($servers->getValue(), static fn(ConnectionTypeDescriptor $type): bool => $type->keepsEditsByNumber) as $server => $count) {
            $notices[] = sprintf('Episodes that get another season or number lose the posters and locks set on them by hand in %s.', $server);
        }
        $renamed = array_values(array_diff($titles->getValue(), array_keys($managers->getValue())));
        $nfo = $this->nfoFiles->count($renamed);
        if ($nfo->isFailure()) {
            return $nfo;
        }
        $count = $nfo->getValue()['count'];
        if ($count > 0) {
            $notices[] = ($nfo->getValue()['whole'] ? '' : 'At least ') . CountFormatter::withNoun($count, 'episode has', 'episodes have') . ' an NFO file beside ' . ($count === 1
                ? 'it. The NFO file moves along and keeps the old number, and a media server that reads NFO files goes by it.'
                : 'them. The NFO files move along and keep the old numbers, and a media server that reads NFO files goes by them.');
        }
        $total = count($titles->getValue());
        foreach (self::labels($managers->getValue(), static fn(ConnectionTypeDescriptor $type): bool => true) as $manager => $count) {
            // Sonarr numbers episodes in TheTVDB's order and names the files by those numbers, so a
            // file renamed to another order is renamed back on Sonarr's next rename.
            [$series, $files, $skipped] = match (true) {
                $total === 1      => ['this series', 'the files', 'the series'],
                $count === $total => ['all ' . CountFormatter::format($total) . ' series', 'their files', 'them'],
                $count === 1      => [sprintf('1 of the %s series', CountFormatter::format($total)), 'that series\' files', 'it'],
                default           => [sprintf('%s of the %s series', CountFormatter::format($count), CountFormatter::format($total)), 'those series\' files', 'them'],
            };
            $notices[] = sprintf('%s manages %s and would rename %s back to TVDB\'s episode numbers, so this task skips %s.', $manager, $series, $files, $skipped);
        }
        // The run saves the history of the connections that hold a chosen series, so the notice names those alone.
        $held = $this->series->seriesOnServers($titles->getValue());
        if ($held->isFailure()) {
            return $held;
        }
        $refusing = array_values(array_unique(array_map(
            static fn(Connection $connection): string => $connection->name,
            array_filter($this->connections->getEnabledConnections(), static fn(Connection $connection): bool => $connection->isUsable()
                && in_array(ConnectionChange::WatchHistory, ConnectionTypeCatalog::changesOf($connection->type), true)
                && !$connection->allows(ConnectionChange::WatchHistory)
                && array_key_exists($connection->id, $held->getValue())),
        )));
        if ($refusing !== []) {
            $notices[] = sprintf(
                NameMark::fromStars('Watch history of %s is saved and not put back, because %s is off under %s *Permissions* in ') . NameMark::of(SettingsPath::Connections->value) . '.',
                ListWords::joined($refusing),
                ConnectionChange::WatchHistory->label(),
                count($refusing) === 1 ? 'its' : 'their',
            );
        }

        return Result::successWithArray($notices, 'Notices made.', LogLevel::Debug);
    }

    /**
     * How many titles each type holds, by its label.
     *
     * @param array<int, list<string>> $services By title.
     * @param callable(ConnectionTypeDescriptor): bool $only
     * @return array<string, int>
     */
    private static function labels(array $services, callable $only): array
    {
        $counts = [];
        foreach ($services as $types) {
            foreach ($types as $type) {
                $descriptor = ConnectionTypes::find($type);
                if ($descriptor !== null && $only($descriptor)) {
                    $counts[$descriptor->label] = ($counts[$descriptor->label] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }
}
