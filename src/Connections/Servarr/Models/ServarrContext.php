<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ScanRequests;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\PathNormalizer;

/**
 * A resolved Servarr connection scoped to a specific title path.
 *
 * Wire-format details (endpoint, idField, API paths, labels) are delegated to
 * {@see ServarrTypeMeta}, so adding a new *arr type is a one-line map entry. The
 * isRadarr() and isSonarr() checks remain for the few behavioral branches that need
 * them, such as whether to sync episodes.
 */
readonly class ServarrContext
{
    /**
     * @param list<array{remote: string, local: string}> $pathMappings The connection's
     *        remote to local prefix rules, carried here so the sync services translate
     *        without a second lookup. See {@see getPathMappings()}.
     */
    public function __construct(
        private ServarrTypeMeta $meta,
        private string          $titlePath,
        private string          $baseUrl,
        #[\SensitiveParameter]
        private string          $apiKey,
        private ?int            $dbId = null,
        private string          $connectionName = '',
        private array           $pathMappings = [],
        private ScanRequests    $scanRequests = ScanRequests::Off,
        private string          $connectionKey = '',
    ) {}

    // Type identity.

    public function getType(): string
    {
        return $this->meta->type;
    }

    public function isRadarr(): bool
    {
        return $this->meta->type === 'radarr';
    }

    public function isSonarr(): bool
    {
        return $this->meta->type === 'sonarr';
    }

    public function isLidarr(): bool
    {
        return $this->meta->type === 'lidarr';
    }

    public function getMeta(): ServarrTypeMeta
    {
        return $this->meta;
    }

    // Connection details.

    public function getTitlePath(): string
    {
        return $this->titlePath;
    }

    /** The same connection scoped to another title path. */
    public function withTitlePath(string $titlePath): self
    {
        return new self(
            $this->meta,
            $titlePath,
            $this->baseUrl,
            $this->apiKey,
            $this->dbId,
            $this->connectionName,
            $this->pathMappings,
            $this->scanRequests,
            $this->connectionKey,
        );
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getDbId(): ?int
    {
        return $this->dbId;
    }

    /** The connection's config key, or '' when the context was built without one. */
    public function getConnectionKey(): string
    {
        return $this->connectionKey;
    }

    /** Display name of the underlying connection, such as "My Sonarr", for UI labels. */
    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * The name a person knows the manager by in a sentence: the connection's name, or the type's
     * label, such as "Sonarr", for a context built without one.
     */
    public function label(): string
    {
        return $this->connectionName !== '' ? $this->connectionName : ConnectionTypeCatalog::label($this->getType());
    }

    /**
     * This connection's remote to local prefix rules, in the shape
     * {@see \App\Config\Model\PathMapper} takes.
     *
     * Carried on the context rather than fetched where it is used, because the context is
     * the one object that already knows which connection a title path belongs to. The
     * rules live in the connection's settings, which the registry holds, so this is a registry
     * read and not a query. An empty list is the ordinary case, where the app and the service see the
     * same paths, and it yields the identity mapper.
     *
     * @return list<array{remote: string, local: string}>
     */
    public function getPathMappings(): array
    {
        return $this->pathMappings;
    }

    /**
     * Whether the media manager runs on Windows, which the remote side of its path mappings says
     * by a drive or a share. A connection with no mapping names the paths Tabularr names, so the
     * media manager runs on a system like this host's.
     */
    public function usesWindowsPaths(): bool
    {
        foreach ($this->pathMappings as $mapping) {
            $remote = PathNormalizer::normalize($mapping['remote']);
            if ($remote !== '') {
                return PathNormalizer::isWindowsPath($remote);
            }
        }

        return HostPlatform::current()->isWindows();
    }

    /** Whether this connection accepts requests for this app's changes. */
    public function notifiesOnChanges(): bool
    {
        return $this->scanRequests->includesAppChanges();
    }

    public function getApiPrefix(): string
    {
        // Per-type API version. Radarr and Sonarr are v3, Lidarr is v1. See ServarrTypeMeta.
        return $this->baseUrl . '/api/' . $this->meta->apiVersion;
    }

    // API wire-format details, delegated to ServarrTypeMeta.

    public function getIdType(): string
    {
        return $this->meta->idType;
    }

    public function getEndpoint(): string
    {
        return $this->meta->endpoint;
    }

    public function getIdField(): string
    {
        return $this->meta->idField;
    }

    public function getRescanCommand(): string
    {
        return $this->meta->rescanCommand;
    }

    public function getFileRenameIdField(): string
    {
        return $this->meta->fileRenameIdField;
    }

    public function getFileEditorIdField(): string
    {
        return $this->meta->fileEditorIdField;
    }

    public function getFileEditorEndpoint(): string
    {
        return $this->meta->fileEditorEndpoint;
    }

    public function getFileApiPath(): string
    {
        return $this->meta->fileApiPath;
    }

    public function getFileApiSingular(): string
    {
        return $this->meta->fileApiSingular;
    }

    public function getFilePathField(): string
    {
        return $this->meta->filePathField;
    }

    public function getEntityLabel(): string
    {
        return $this->meta->entityLabel;
    }

    public function getFileLabel(): string
    {
        return $this->meta->fileLabel;
    }

    public function getReleaseDateField(): string
    {
        return $this->meta->releaseDateField;
    }

    public function getHomeReleaseDateField(): string
    {
        return $this->meta->homeReleaseDateField;
    }

    /** @return list<string> */
    public function getFileKeys(): array
    {
        return $this->meta->fileKeys;
    }

    /** @return list<string> */
    public function getQualityProfileKeys(): array
    {
        return $this->meta->qualityProfileKeys;
    }

    /** @return list<string> */
    public function getItemKeys(): array
    {
        return $this->meta->itemKeys;
    }

    /** @return array<string, list<string>> */
    public function getItemNestedKeys(): array
    {
        return $this->meta->itemNestedKeys;
    }

    /** @return array<string, string> */
    public function getItemFlattenKeys(): array
    {
        return $this->meta->itemFlattenKeys;
    }

    /** @return array<string, list<string>> */
    public function getItemJoinKeys(): array
    {
        return $this->meta->itemJoinKeys;
    }
}
