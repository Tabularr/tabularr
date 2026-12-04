<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Config\Config;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerVersionTagFormatPusher;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;

/**
 * Creates `{prefix}v1` through `vN` custom formats on every usable Sonarr/Radarr
 * connection, skipping names that already exist and repairing the rename-include flag
 * through a full-object PUT.
 *
 * Usable, not merely enabled, because
 * {@see \App\Web\Presenters\VersionTagSettingsPresenter::hasServarrConnection()} decides
 * whether to offer the button at all by that rule. Reading the wider set here made the
 * push report a failed connection the page had already declined to count, a report row
 * about a Sonarr the rest of the app says this install does not have, and one that no
 * retry could turn green.
 */
final class VersionTagCustomFormatPusher implements MediaManagerVersionTagFormatPusher
{
    public function __construct(
        private readonly ProviderAvailability            $providerAvailability,
        private readonly ServarrConnectionContextFactory $contextFactory,
        private readonly ServarrCustomFormatClient       $customFormatClient,
        private readonly MediaManagerSatelliteRepository          $mediaManagerSatelliteRepository,
        private readonly VersionTagStyleFactory          $styleFactory,
        private readonly Config                          $config,
        private readonly ResultHandler                   $resultHandler,
    ) {}

    public function types(): array
    {
        return ['sonarr', 'radarr'];
    }

    /**
     * @return Result<list<array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string}>>
     */
    public function push(?string $prefix = null, ?int $count = null): Result
    {
        $style = $this->styleFactory->fromConfig();
        $prefix = VersionTagStyleFactory::normalizePrefix($prefix ?? $style->prefix);
        if ($prefix === '') {
            return Result::invalidArgumentFailure('Prefix is empty.')->withCategory(LogCategory::forClass(self::class));
        }

        $count = $count ?? $this->config->settingInt('tasks.version_tag.servarr_format_count');
        $count = max(1, min(20, $count));
        $connections = array_merge(
            $this->providerAvailability->usableConnections('sonarr'),
            $this->providerAvailability->usableConnections('radarr'),
        );
        if ($connections === []) {
            return Result::commandFailure('No usable Sonarr or Radarr connection.');
        }

        $reports = [];
        foreach ($connections as $connection) {
            $reports[] = $this->pushConnection($connection, $prefix, $count);
        }

        return Result::successWithArray(
            $reports,
            'Finished pushing custom formats.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @return array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string}
     */
    private function pushConnection(Connection $connection, string $prefix, int $count): array
    {
        $report = [
            'connectionName'      => $connection->name,
            'type'                => $connection->type,
            'created'             => 0,
            'alreadyPresent'      => 0,
            'repaired'            => 0,
            'failed'              => 0,
            'createdNames'        => [],
            'alreadyPresentNames' => [],
            'repairedNames'       => [],
            'failedNames'         => [],
            'message'             => '',
        ];

        $context = $this->contextFactory->fromConnection($connection);
        if ($context === null) {
            $report['failed'] = $count;
            $report['message'] = $connection->name . ' has no address to send to.';
            return $report;
        }

        $listed = $this->customFormatClient->list($context)->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            $report['failed'] = $count;
            $report['message'] = ReaderMessage::of($listed);
            return $report;
        }

        $byName = [];
        foreach ($listed->getValue() as $format) {
            $name = trim(Cast::toString($format['name'] ?? ''));
            if ($name !== '') {
                $byName[strtolower($name)] = $format;
            }
        }

        $createdRows = [];
        for ($n = 1; $n <= $count; $n++) {
            $stamp = $prefix . 'v' . $n;
            $existing = $byName[strtolower($stamp)] ?? null;
            if ($existing !== null) {
                $this->handleExisting($context, $existing, $stamp, $report);
                continue;
            }

            $created = $this->customFormatClient->create($context, $this->createBody($stamp))
                ->log($this->resultHandler, __METHOD__);
            if ($created->isFailure()) {
                $report['failed']++;
                $report['failedNames'][] = $stamp;
                continue;
            }

            $report['created']++;
            $report['createdNames'][] = $stamp;
            $row = $created->getValue();
            $id = Cast::toInt($row['id'] ?? 0);
            if ($id > 0) {
                $createdRows[] = ['id' => $id, 'name' => $stamp, 'include_when_renaming' => 1];
            }
        }

        if ($createdRows !== []) {
            // A config connection carries its config key, and the catalog is keyed by the row id.
            $connectionId = $this->mediaManagerSatelliteRepository->getConnectionIdByConfigKey($connection->id)
                ->log($this->resultHandler, __METHOD__);
            if ($connectionId->isSuccess() && $connectionId->getValue() > 0) {
                $this->mediaManagerSatelliteRepository->upsertServarrCustomFormats($connectionId->getValue(), $createdRows);
            }
        }

        $report['message'] = $this->formatReportMessage($report);

        return $report;
    }

    /**
     * @param array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string} $report
     */
    private function formatReportMessage(array $report): string
    {
        $bits = [];
        if ($report['createdNames'] !== []) {
            $bits[] = 'created ' . $this->formatStampList($report['createdNames']);
        }
        if ($report['alreadyPresentNames'] !== []) {
            $bits[] = 'already present ' . $this->formatStampList($report['alreadyPresentNames']);
        }
        if ($report['repairedNames'] !== []) {
            $bits[] = 'turned on Include Custom Format when Renaming for ' . $this->formatStampList($report['repairedNames']);
        }
        if ($report['failedNames'] !== []) {
            $bits[] = 'failed ' . $this->formatStampList($report['failedNames']);
        }
        if ($bits === []) {
            return $report['connectionName'] . ': nothing to do.';
        }

        return $report['connectionName'] . ': ' . implode(', ', $bits) . '.';
    }

    /**
     * @param list<string> $names
     */
    private function formatStampList(array $names): string
    {
        if ($names === []) {
            return '';
        }
        if (count($names) === 1) {
            return $names[0];
        }
        if ($this->isConsecutiveStampRange($names)) {
            return $names[0] . '–' . $names[array_key_last($names)];
        }

        return implode(', ', $names);
    }

    /**
     * @param list<string> $names
     */
    private function isConsecutiveStampRange(array $names): bool
    {
        $numbers = [];
        $prefix = null;
        foreach ($names as $name) {
            if (preg_match('/^(.*)v(\d+)$/i', $name, $m) !== 1) {
                return false;
            }
            if ($prefix !== null && strcasecmp($prefix, $m[1]) !== 0) {
                return false;
            }
            $prefix = $m[1];
            $numbers[] = (int) $m[2];
        }

        $expected = $numbers[0];
        foreach ($numbers as $n) {
            if ($n !== $expected) {
                return false;
            }
            $expected++;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array{connectionName: string, type: string, created: int, alreadyPresent: int, repaired: int, failed: int, createdNames: list<string>, alreadyPresentNames: list<string>, repairedNames: list<string>, failedNames: list<string>, message: string} $report
     */
    private function handleExisting(ServarrContext $context, array $existing, string $stamp, array &$report): void
    {
        if (Cast::toBool($existing['includeCustomFormatWhenRenaming'] ?? false)) {
            $report['alreadyPresent']++;
            $report['alreadyPresentNames'][] = $stamp;
            return;
        }

        $body = $existing;
        $body['includeCustomFormatWhenRenaming'] = true;
        $id = Cast::toInt($existing['id'] ?? 0);
        if ($id <= 0) {
            $report['failed']++;
            $report['failedNames'][] = $stamp;
            return;
        }

        $updated = $this->customFormatClient->update($context, $id, $body)
            ->log($this->resultHandler, __METHOD__);
        if ($updated->isFailure()) {
            $report['failed']++;
            $report['failedNames'][] = $stamp;
            return;
        }

        $report['repaired']++;
        $report['repairedNames'][] = $stamp;
    }

    /**
     * @return array<string, mixed>
     */
    private function createBody(string $stamp): array
    {
        return [
            'name' => $stamp,
            'includeCustomFormatWhenRenaming' => true,
            'specifications' => [
                [
                    'name'           => $stamp,
                    'implementation' => 'ReleaseTitleSpecification',
                    'negate'         => false,
                    'required'       => true,
                    'fields'         => [
                        ['name' => 'value', 'value' => '(\\b|\\d)(' . $stamp . ')\\b'],
                    ],
                ],
            ],
        ];
    }
}
