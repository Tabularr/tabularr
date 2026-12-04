<?php

declare(strict_types=1);

namespace App\MetadataProvider\NfoIds;

use App\Config\Model\MetadataSource;
use App\Library\Scanner\FolderIdParser;
use App\MetadataProvider\MetadataProviderWitnesses;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;

/**
 * What the media managers, the media servers, and the title's folder say of the ids an NFO file names.
 *
 * | The file | What it may anchor |
 * |---|---|
 * | Differs from the manager, and agrees with it in no kind | Nothing, because it names another work |
 * | Differs from a server, and neither the manager nor any server agrees with it | Nothing |
 * | Agrees in one kind and differs in another | The kinds that do not differ |
 * | Differs in none | Every kind it names |
 *
 * The folder's token sets nothing aside, because it is asked before the file and the file after it.
 */
final readonly class NfoIdJudgment
{
    /**
     * @param array<string, string> $usable The ids that may anchor, by scheme.
     * @param list<NfoIdConflict> $conflicts With a media manager or a media server.
     */
    private function __construct(
        public array $usable,
        public array $conflicts,
    ) {}

    /**
     * The usable ids that differ from the folder's token of their kind, where no source names that kind.
     *
     * @param array<string, array<string, string>> $idsBySource
     * @param array<string, string> $fileIds The ids that may anchor.
     * @return list<NfoIdConflict>
     */
    public static function withFolder(array $idsBySource, array $fileIds, string $titlePath): array
    {
        $conflicts = [];
        $tokens = FolderIdParser::parse($titlePath);
        foreach (ExternalIdScheme::cases() as $scheme) {
            $token = (string) $tokens[$scheme->value];
            $fileId = $fileIds[$scheme->value] ?? '';
            if ($token !== '' && $fileId !== '' && strcasecmp($token, $fileId) !== 0 && array_column($idsBySource, $scheme->value) === []) {
                $conflicts[] = new NfoIdConflict($scheme, $fileId, MetadataProviderAnchor::FOLDER_SOURCE, $token);
            }
        }

        return $conflicts;
    }

    /**
     * The usable ids that differ from the record a provider stands on, where no source names that kind. A
     * record on the folder's token is left out, because the folder's conflict says the same.
     *
     * @param array<string, array<string, string>> $idsBySource
     * @param array<string, string> $fileIds The ids that may anchor.
     * @param array<string, array{scheme: ExternalIdScheme, id: string, confirmed: bool}> $records By provider type.
     * @param list<NfoIdConflict> $folder {@see withFolder()}
     * @return list<NfoIdConflict>
     */
    public static function withRecords(array $idsBySource, array $fileIds, array $records, array $folder): array
    {
        $conflicts = [];
        foreach ($records as $type => ['scheme' => $scheme, 'id' => $id, 'confirmed' => $confirmed]) {
            $fileId = $fileIds[$scheme->value] ?? '';
            $said = array_any($folder, static fn(NfoIdConflict $conflict): bool => $conflict->scheme === $scheme && strcasecmp($conflict->sourceId, $id) === 0);
            if ($fileId !== '' && strcasecmp($id, $fileId) !== 0 && !$said && array_column($idsBySource, $scheme->value) === []) {
                $conflicts[] = new NfoIdConflict($scheme, $fileId, $type, $id, $confirmed);
            }
        }

        return $conflicts;
    }

    /**
     * @param array<string, array<string, string>> $idsBySource Each source's ids by scheme, in the order they are asked.
     * @param array<string, string> $fileIds
     */
    public static function of(array $idsBySource, array $fileIds): self
    {
        $conflicts = [];
        $usable = $fileIds;
        foreach (ExternalIdScheme::cases() as $scheme) {
            $conflict = isset($fileIds[$scheme->value]) ? self::conflict($scheme, $idsBySource, $fileIds[$scheme->value]) : null;
            if ($conflict !== null) {
                $conflicts[] = $conflict;
                unset($usable[$scheme->value]);
            }
        }
        if ($conflicts === []) {
            return new self($usable, []);
        }

        $sameWork = match (MetadataProviderWitnesses::verdict($fileIds, $idsBySource[MetadataSource::SERVARR] ?? [])) {
            MetadataProviderIdVerdict::Confirmed    => true,
            MetadataProviderIdVerdict::Contradicted => false,
            default                                 => array_any(
                $idsBySource,
                static fn(array $ids): bool => MetadataProviderWitnesses::verdict($fileIds, $ids) === MetadataProviderIdVerdict::Confirmed,
            ),
        };

        return new self($sameWork ? $usable : [], $conflicts);
    }

    /**
     * The first source that names another id, while none before it names the file's. A server that
     * agrees does not outweigh the manager or an earlier server that differs.
     *
     * @param array<string, array<string, string>> $idsBySource
     */
    private static function conflict(ExternalIdScheme $scheme, array $idsBySource, string $fileId): ?NfoIdConflict
    {
        foreach ($idsBySource as $source => $ids) {
            $sourceId = $ids[$scheme->value] ?? null;
            if ($sourceId !== null) {
                return strcasecmp($sourceId, $fileId) === 0 ? null : new NfoIdConflict($scheme, $fileId, $source, $sourceId);
            }
        }

        return null;
    }
}
