<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Core\Utils\NameMark;
use App\Config\Model\PathMapper;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\MissingApiKeyText;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrQualityDefinitionClient;
use App\Connections\Servarr\Models\ServarrReleaseTarget;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\Models\MediaManagerReleaseSelection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;

/** Verifies selected remote files and reuses the shared file editor for release updates. */
class ServarrReleaseEditor
{
    public function __construct(
        private readonly MediaManagerSatelliteRepository $satellites,
        private readonly ConnectionRepository $connections,
        private readonly ConnectionRegistry $registry,
        private readonly ServarrConnectionContextFactory $contexts,
        private readonly ServarrFilesClient $files,
        private readonly ServarrQualityDefinitionClient $qualities,
        private readonly ServarrFileEditorProcessor $editor,
        private readonly ResultHandler $resultHandler,
        private readonly ServarrReleaseTargetFactory $targets,
    ) {}

    /** @param array<int, string> $paths */
    public function inspect(array $paths): MediaManagerReleaseSelection
    {
        $groups = [];
        $unavailable = [];
        foreach ($paths as $id => $path) {
            $row = $this->satellites->findFileByMediaFileId($id);
            if ($row === null || !in_array($row->service, ['sonarr', 'radarr'], true)) {
                $unavailable[$id] = NameMark::fromStars('No Sonarr or Radarr file match. Run *Scan & Update* to refresh file matches.');
                continue;
            }
            $resolved = $this->connections->resolveById($row->connectionId)->log($this->resultHandler, __METHOD__);
            if ($resolved->isFailure()) {
                $unavailable[$id] = ReaderMessage::of($resolved);
                continue;
            }
            $identity = $resolved->getValue();
            $connection = $identity === null ? null : $this->registry->getConnection($identity['config_key']);
            if ($connection !== null && $connection->lacksApiKey() && $connection->type === $row->service) {
                $unavailable[$id] = ucfirst(MissingApiKeyText::clause([$connection])) . '.';
                continue;
            }
            if ($connection === null || !$connection->isUsable() || $connection->type !== $row->service) {
                $unavailable[$id] = 'The matching Sonarr or Radarr connection is unavailable or disabled.';
                continue;
            }
            $context = $this->contexts->fromConnection($connection, $row->connectionId);
            $remoteId = Cast::toInt($row->remoteFileId);
            if ($context === null || $remoteId < 1 || $context->getDbId() !== $row->connectionId) {
                $unavailable[$id] = NameMark::fromStars('The file match no longer fits its Sonarr or Radarr connection. Run *Scan & Update* to refresh file matches.');
                continue;
            }
            $groups[$row->connectionId]['context'] = $context;
            $groups[$row->connectionId]['files'][$id] = ['path' => $path, 'remote' => $remoteId];
        }
        $targets = [];
        $connectedIds = [];
        foreach ($groups as $group) {
            array_push($connectedIds, ...array_keys($group['files']));
            $context = $group['context'];
            $catalog = $this->qualities->choices($context)->log($this->resultHandler, __METHOD__);
            if ($catalog->isFailure()) {
                foreach ($group['files'] as $id => $file) {
                    $unavailable[$id] = ReaderMessage::of($catalog);
                }
                continue;
            }
            $read = $this->files->getFilesByIds($context, array_values(array_column($group['files'], 'remote')))->log($this->resultHandler, __METHOD__);
            if ($read->isFailure()) {
                foreach ($group['files'] as $id => $file) {
                    $unavailable[$id] = ReaderMessage::of($read);
                }
                continue;
            }
            $remoteFiles = [];
            foreach ($read->getValue() as $file) {
                $remoteFiles[$file->id] = $file;
            }
            $mapper = (new PathMapper($context->getPathMappings()))->withRefusalLog($this->resultHandler, __METHOD__);
            foreach ($group['files'] as $id => $selected) {
                $file = $remoteFiles[$selected['remote']] ?? null;
                $matches = false;
                if ($file !== null) {
                    foreach ($mapper->toLocalCandidates($file->path) as $candidate) {
                        $matches = $matches || PathNormalizer::equalsOnDisk($candidate, $selected['path']);
                    }
                }
                if (!$matches || $file === null) {
                    $unavailable[$id] = NameMark::fromStars('The remote file no longer matches this path. Run *Scan & Update* to refresh file matches.');
                    continue;
                }
                $targets[$id] = $this->targets->create($id, $context, $file, $catalog->getValue());
            }
        }
        return new MediaManagerReleaseSelection($targets, $unavailable, $connectedIds);
    }

    /** Sends each payload whose target this editor verified. A target of another adapter is skipped.
     * @param array<int, array<string, mixed>> $payloads
     * @return array{updated: list<int>, failed: array<int, string>}
     */
    public function update(MediaManagerReleaseSelection $selection, array $payloads): array
    {
        $groups = [];
        $owned = [];
        foreach ($payloads as $id => $fields) {
            $target = $selection->targets[$id] ?? null;
            if (!$target instanceof ServarrReleaseTarget || $fields === []) {
                continue;
            }
            $owned[$id] = $target;
            $key = $target->context->getDbId() ?? 0;
            $groups[$key]['context'] = $target->context;
            $groups[$key]['changes'][] = ['id' => $target->file->id, 'fields' => $fields];
            $groups[$key]['ids'][$target->file->id] = $id;
        }
        $updated = [];
        $failed = [];
        foreach ($groups as $group) {
            $successful = [];
            foreach ($group['ids'] as $id) {
                $failed[$id] = 'The remote update returned no result in ' . $group['context']->getConnectionName() . '.';
            }
            foreach ($this->editor->updateFiles($group['context'], $group['changes'], respectDryRun: false) as $result) {
                foreach ($result['fileIds'] as $remoteId) {
                    $id = $group['ids'][$remoteId];
                    if (!$result['success']) {
                        $failed[$id] = 'The remote update failed in ' . $group['context']->getConnectionName() . '.';
                        continue;
                    }
                    $target = $owned[$id];
                    $this->files->invalidate($target->context, $target->file->titleId);
                    $successful[$remoteId] = $id;
                }
            }
            if ($successful === []) {
                continue;
            }
            $read = $this->files->getFilesByIds($group['context'], array_keys($successful))->log($this->resultHandler, __METHOD__);
            $freshFiles = [];
            if ($read->isSuccess()) {
                foreach ($read->getValue() as $file) {
                    $freshFiles[$file->id] = $file;
                }
            }
            foreach ($successful as $remoteId => $id) {
                $target = $owned[$id];
                if ($read->isFailure()) {
                    $failed[$id] = 'The remote update succeeded, but its stored snapshot could not be refreshed.';
                    continue;
                }
                $fresh = $freshFiles[$remoteId] ?? null;
                if ($fresh === null || $fresh->id !== $remoteId) {
                    $failed[$id] = 'The remote update succeeded, but the refreshed file record is unavailable.';
                    continue;
                }
                $snapshot = $this->satellites->refreshReleaseSnapshot(
                    $id,
                    $target->context->getDbId() ?? 0,
                    $fresh->id,
                    ServarrFileReleaseMapper::map($fresh),
                )->log($this->resultHandler, __METHOD__);
                if ($snapshot->isFailure() || $snapshot->getValue() !== 1) {
                    $failed[$id] = 'The remote update succeeded, but its stored snapshot could not be refreshed.';
                    continue;
                }
                unset($failed[$id]);
                $updated[] = $id;
            }
        }
        return ['updated' => $updated, 'failed' => $failed];
    }
}
