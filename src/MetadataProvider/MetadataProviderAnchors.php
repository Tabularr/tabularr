<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FolderIdParser;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderIdVerdict;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Models\MetadataProviderTitleSources;

/**
 * Resolves a title's metadata provider id from the sources that hold one, first answer wins.
 *
 * | Step | Answer | Match kind |
 * |---|---|---|
 * | 1 | A match a person confirmed | `user` |
 * | 2 | The provider's own id from a media manager, then the media servers in precedence order | `source_id` |
 * | 3 | Another scheme's id from those sources, converted by the provider | `converted_id` |
 * | 4 | The title folder's id token | `folder_id` |
 * | 5 | The provider's own id from the title's NFO file | `source_id` |
 * | 6 | Another scheme's id from the NFO file, converted by the provider | `converted_id` |
 *
 * A live id of the NFO file that differs from the folder's token raises the conflict flag of the
 * folder's anchor. A file's id never raises the flag of a source's.
 *
 * A `search` match stays only while no step answers, so a source that later names an id
 * replaces it. Two sources naming different provider ids keep the first and raise the conflict
 * flag. A conversion the stored row already made for the same id is reused without a request.
 * An own id the connection answered it holds nothing under is passed by, and so is an id whose
 * record was refused as another work for this title ({@see refusalKey()}). A stored record that
 * {@see MetadataProviderWitnesses::refuses()} refuses is refused here with no request. Where the
 * provider checks its records, a stored record whose links confirm the title is kept while a
 * source still names it, and the pass tries {@see alternatives()} after a fetch that confirms
 * nothing.
 */
final readonly class MetadataProviderAnchors
{
    public function __construct(private ResultHandler $resultHandler) {}

    /**
     * The anchor of a title, null when nothing names it, or a failure reason when a conversion
     * could not be asked and the title has to wait for another pass. On a failure, `externalId`
     * and `scheme` name the id the conversion asked about, and `detail` is the provider's answer.
     *
     * @param array<string, string> $conversions The pass's conversions, keyed by {@see conversionKey()}.
     * @param string|null $language The install's language, the one a stored record's name is judged in. Null judges every name.
     * @param bool $convert Whether another scheme's id may be converted, which a scan's provider lane forbids until every source covering the title has answered, because one still to answer may name the provider's own id.
     * @return array{anchor: ?MetadataProviderAnchor, externalId: ?string, failure: ?MetadataProviderFailure, scheme?: ExternalIdScheme, detail?: string}
     */
    public function resolve(
        MetadataProviderTitles $titles,
        Connection $connection,
        MetadataProviderTitleSources $sources,
        ?string $confirmedId,
        ?MetadataProviderTitleRow $stored,
        array &$conversions,
        MetadataProviderPass $pass,
        ?string $language = null,
        bool $convert = true,
    ): array {
        $scheme = $titles->idScheme();
        if ($confirmedId !== null && $confirmedId !== '') {
            return self::found(new MetadataProviderAnchor($confirmedId, MetadataProviderMatchKind::User, null, $scheme), $confirmedId);
        }

        $kept = self::confirmedStored($sources, $scheme, $stored, $conversions, $language);
        if ($kept !== null) {
            return $kept;
        }

        $own = self::liveOwnIds($sources, $scheme, $conversions);
        foreach ($own as [$source, $providerId]) {
            $kind = $source === MetadataProviderAnchor::FOLDER_SOURCE ? MetadataProviderMatchKind::FolderId : MetadataProviderMatchKind::SourceId;
            $anchor = new MetadataProviderAnchor($providerId, $kind, $source, $scheme, self::disagree($own));
            if (!self::refusedStored($anchor, $providerId, $sources, $scheme, $stored, $conversions, $language)) {
                return self::checked($anchor, $providerId, $sources, $scheme, $stored);
            }
        }

        foreach (self::otherIds($sources, $scheme) as [$source, $otherScheme, $externalId, $matchKind]) {
            if ($otherScheme === $scheme && self::isDead($sources, $scheme, $externalId, $conversions)) {
                continue;
            }
            if (!$convert && $otherScheme !== $scheme) {
                continue;
            }
            $converted = $otherScheme === $scheme
                ? $externalId
                : $this->converted($titles, $connection, $sources, $otherScheme, $externalId, $source, $matchKind, $stored, $conversions, $pass);
            if ($converted instanceof Result) {
                $reason = $converted->getFailureReason();

                return [
                    'anchor'     => null,
                    'externalId' => $externalId,
                    'failure'    => $reason instanceof MetadataProviderFailure ? $reason : MetadataProviderFailure::BadAnswer,
                    'scheme'     => $otherScheme,
                    'detail'     => $converted->getMessage(),
                ];
            }
            $anchor = new MetadataProviderAnchor($converted, $matchKind, $source, $otherScheme, self::fileDiffers($sources, $source, $otherScheme, $externalId, $conversions));
            if ($converted !== '' && !self::refusedStored($anchor, $externalId, $sources, $scheme, $stored, $conversions, $language)) {
                return self::checked($anchor, $externalId, $sources, $scheme, $stored);
            }
        }

        if ($stored !== null && $stored->matchKind === MetadataProviderMatchKind::Search) {
            return self::found(new MetadataProviderAnchor($stored->providerId, MetadataProviderMatchKind::Search, null, null, $stored->idConflict, $stored->matchScore), null);
        }

        return ['anchor' => null, 'externalId' => null, 'failure' => null];
    }

    /**
     * The anchors a title could take after the ones already fetched, in the order
     * {@see resolve()} tries them: each source's own id, the folder's, then each other-scheme id
     * converted. An id the connection answered it holds nothing under is passed by, and a
     * conversion that got no answer ends the list. An NFO file's ids are tried only while no source
     * names a live id of the provider's own, which a file never replaces, and the folder's token is
     * tried before a file that agrees with it in no id.
     *
     * @param list<string> $tried The provider ids already fetched for the title.
     * @return \Generator<int, array{anchor: MetadataProviderAnchor, externalId: string}>
     */
    public function alternatives(MetadataProviderTitles $titles, MetadataProviderSyncContext $context, MetadataProviderTitleSources $sources, array $tried): \Generator
    {
        $scheme = $titles->idScheme();
        $seen = array_fill_keys($tried, true);
        $own = self::liveOwnIds($sources, $scheme, $context->conversions);
        $sourceNames = array_any($own, static fn(array $id): bool => $id[0] !== MetadataProviderAnchor::FOLDER_SOURCE);
        $folderBeforeFile = !$sourceNames && self::fileAgreesInNone($sources);
        foreach ($own as [$source, $providerId]) {
            if (!isset($seen[$providerId])) {
                $seen[$providerId] = true;
                $kind = $source === MetadataProviderAnchor::FOLDER_SOURCE ? MetadataProviderMatchKind::FolderId : MetadataProviderMatchKind::SourceId;
                yield ['anchor' => new MetadataProviderAnchor($providerId, $kind, $source, $scheme), 'externalId' => $providerId];
            }
        }
        foreach (self::otherIds($sources, $scheme) as [$source, $otherScheme, $externalId, $matchKind]) {
            $fromFile = $source === MetadataProviderAnchor::NFO_SOURCE;
            if ($fromFile && $sourceNames) {
                continue;
            }
            if ($otherScheme === $scheme) {
                if (($fromFile || $folderBeforeFile) && !isset($seen[$externalId]) && !self::isDead($sources, $scheme, $externalId, $context->conversions)) {
                    $seen[$externalId] = true;
                    yield ['anchor' => new MetadataProviderAnchor($externalId, $matchKind, $source, $scheme, self::fileDiffers($sources, $source, $scheme, $externalId, $context->conversions)), 'externalId' => $externalId];
                }
                continue;
            }
            $converted = $this->converted($titles, $context->connection, $sources, $otherScheme, $externalId, $source, $matchKind, null, $context->conversions, $context->pass);
            if ($converted instanceof Result) {
                return;
            }
            if ($converted !== '' && !isset($seen[$converted])) {
                $seen[$converted] = true;
                yield ['anchor' => new MetadataProviderAnchor($converted, $matchKind, $source, $otherScheme, self::fileDiffers($sources, $source, $otherScheme, $externalId, $context->conversions)), 'externalId' => $externalId];
            }
        }
    }

    /** The key a pass caches one conversion under. */
    public static function conversionKey(MediaKind $kind, ExternalIdScheme $scheme, string $externalId): string
    {
        return $kind->value . ':' . $scheme->value . ':' . $externalId;
    }

    /**
     * The key that records one title's refusal of the record an id leads to. It is kept with
     * the conversion absences, so the next pass passes the id by for that title alone, because
     * the same id may be right for another title.
     */
    public static function refusalKey(MediaKind $kind, ExternalIdScheme $scheme, string $externalId, int $mediaTitleId): string
    {
        return self::conversionKey($kind, $scheme, $externalId) . '#' . $mediaTitleId;
    }

    /**
     * Whether the pass refused the record a stored row stands on for its title, so the row is
     * another work's and goes once the title has its answer.
     *
     * @param array<string, string> $conversions
     */
    public static function refusedRow(MetadataProviderTitleRow $row, MediaKind $kind, array $conversions): bool
    {
        if ($row->matchScheme === null || !in_array($row->matchKind, [MetadataProviderMatchKind::SourceId, MetadataProviderMatchKind::ConvertedId, MetadataProviderMatchKind::FolderId], true)) {
            return false;
        }

        return ($conversions[self::refusalKey($kind, $row->matchScheme, self::anchorId($row), $row->mediaTitleId)] ?? null) === '';
    }

    /** The id a stored row's anchor stands on, in its match scheme, which a refusal is keyed by. */
    public static function anchorId(MetadataProviderTitleRow $row): string
    {
        return $row->matchExternalId ?? $row->providerId;
    }

    /**
     * The stored anchor, kept while its fetched record's links confirm the title, a source still
     * names the id it stands on and no pass refused it for the title, so a record a later step
     * found outlasts an unconfirmed first one. Only a provider that checks its records keeps one
     * this way.
     *
     * @param array<string, string> $conversions
     * @return array{anchor: MetadataProviderAnchor, externalId: ?string, failure: null}|null
     */
    private static function confirmedStored(MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, ?MetadataProviderTitleRow $stored, array &$conversions, ?string $language): ?array
    {
        if ($stored === null || !$stored->isFetched() || $stored->matchScheme === null || !MetadataProviderWitnesses::checks($sources->kind, $scheme)
            || !in_array($stored->matchKind, [MetadataProviderMatchKind::SourceId, MetadataProviderMatchKind::ConvertedId, MetadataProviderMatchKind::FolderId], true)
            || self::refusedRow($stored, $sources->kind, $conversions)
            || MetadataProviderWitnesses::verdict($stored->links, MetadataProviderWitnesses::of($sources, $scheme)) !== MetadataProviderIdVerdict::Confirmed) {
            return null;
        }
        $named = match (true) {
            $stored->matchKind === MetadataProviderMatchKind::FolderId       => FolderIdParser::parse($sources->titlePath)[$stored->matchScheme->value],
            $stored->matchSource === MetadataProviderAnchor::NFO_SOURCE      => $sources->fileIds[$stored->matchScheme->value] ?? null,
            default                                                          => $sources->idsBySource[$stored->matchSource ?? ''][$stored->matchScheme->value] ?? null,
        };
        if ($named === null || (string) $named !== $stored->matchExternalId) {
            return null;
        }
        $anchor = new MetadataProviderAnchor($stored->providerId, $stored->matchKind, $stored->matchSource, $stored->matchScheme);
        if (self::refusedStored($anchor, $stored->matchExternalId, $sources, $scheme, $stored, $conversions, $language)) {
            return null;
        }

        return self::found($anchor, $stored->matchExternalId);
    }

    /**
     * Whether the stored row stands on this anchor and its record is refused as another work for
     * the title. A refusal is recorded, so the pass passes the anchor by.
     *
     * @param array<string, string> $conversions
     */
    private static function refusedStored(MetadataProviderAnchor $anchor, ?string $externalId, MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, ?MetadataProviderTitleRow $stored, array &$conversions, ?string $language): bool
    {
        if ($stored === null || !$stored->isFetched() || !$stored->anchoredAs($anchor, $externalId) || $anchor->scheme === null
            || ($language !== null && $stored->askedLanguage !== null && $stored->askedLanguage !== $language)
            || !MetadataProviderWitnesses::refuses($sources, $scheme, $anchor, $stored->links, $stored->title, $stored->originalTitle, $stored->year)) {
            return false;
        }
        $conversions[self::refusalKey($sources->kind, $anchor->scheme, (string) $externalId, $sources->mediaTitleId)] = '';

        return true;
    }

    /**
     * The provider's own ids the sources name, without those the connection answered it holds
     * nothing under.
     *
     * @param array<string, string> $conversions
     * @return list<array{0: string, 1: string}>
     */
    private static function liveOwnIds(MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, array $conversions): array
    {
        return array_values(array_filter(
            self::ownIds($sources, $scheme),
            static fn(array $own): bool => !self::isDead($sources, $scheme, $own[1], $conversions),
        ));
    }

    /**
     * Whether the connection answered that it holds nothing under one of its own ids, or the
     * pass refused that id's record for this title.
     *
     * @param array<string, string> $conversions
     */
    private static function isDead(MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, string $providerId, array $conversions): bool
    {
        return ($conversions[self::conversionKey($sources->kind, $scheme, $providerId)] ?? null) === ''
            || ($conversions[self::refusalKey($sources->kind, $scheme, $providerId, $sources->mediaTitleId)] ?? null) === '';
    }

    /**
     * Whether the sources name more than one id, which raises the conflict flag until a record's
     * links confirm one.
     *
     * @param list<array{0: string, 1: string}> $own
     */
    private static function disagree(array $own): bool
    {
        return count(array_unique(array_column($own, 1))) > 1;
    }

    /**
     * The provider's own id from each source that holds one, in source order. A folder token
     * joins the list only to raise the conflict flag, because a source's id outranks it.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function ownIds(MetadataProviderTitleSources $sources, ExternalIdScheme $scheme): array
    {
        $own = [];
        foreach ($sources->idsBySource as $source => $ids) {
            if (isset($ids[$scheme->value])) {
                $own[] = [$source, $ids[$scheme->value]];
            }
        }
        $folder = FolderIdParser::parse($sources->titlePath)[$scheme->value];
        if ($own !== [] && $folder !== null) {
            $own[] = [MetadataProviderAnchor::FOLDER_SOURCE, (string) $folder];
        }

        return $own;
    }

    /**
     * The ids a provider converts, in the order they are tried: each source's other-scheme ids,
     * then the folder's tokens and the NFO file's, each with the provider's own first. The adapter
     * answers an empty id for a scheme it cannot convert for the kind, without a request.
     *
     * @return list<array{0: string, 1: ExternalIdScheme, 2: string, 3: MetadataProviderMatchKind}>
     */
    private static function otherIds(MetadataProviderTitleSources $sources, ExternalIdScheme $own): array
    {
        $others = array_values(array_filter(ExternalIdScheme::cases(), static fn(ExternalIdScheme $scheme): bool => $scheme !== $own));
        $out = [];
        foreach ($sources->idsBySource as $source => $ids) {
            foreach ($others as $scheme) {
                if (isset($ids[$scheme->value])) {
                    $out[] = [$source, $scheme, $ids[$scheme->value], MetadataProviderMatchKind::ConvertedId];
                }
            }
        }

        $folder = [];
        $file = [];
        $tokens = FolderIdParser::parse($sources->titlePath);
        foreach ([$own, ...$others] as $scheme) {
            $token = $tokens[$scheme->value];
            if ($token !== null) {
                $folder[] = [MetadataProviderAnchor::FOLDER_SOURCE, $scheme, (string) $token, MetadataProviderMatchKind::FolderId];
            }
            $named = $sources->fileIds[$scheme->value] ?? null;
            // The folder answers for an id both name.
            if ($named !== null && $named !== (string) $token) {
                $file[] = [MetadataProviderAnchor::NFO_SOURCE, $scheme, $named, $scheme === $own ? MetadataProviderMatchKind::SourceId : MetadataProviderMatchKind::ConvertedId];
            }
        }

        return [...$out, ...$folder, ...$file];
    }

    /** Whether the NFO file names ids, and the folder's tokens are none of them. */
    private static function fileAgreesInNone(MetadataProviderTitleSources $sources): bool
    {
        $tokens = FolderIdParser::parse($sources->titlePath);

        return $sources->fileIds !== [] && !array_any(
            $sources->fileIds,
            static fn(string $id, string $scheme): bool => strcasecmp((string) ($tokens[$scheme] ?? ''), $id) === 0,
        );
    }

    /**
     * Whether the NFO file names a live id of the kind the folder's token is, and another one, which
     * raises the conflict flag of the folder's anchor.
     *
     * @param array<string, string> $conversions
     */
    private static function fileDiffers(MetadataProviderTitleSources $sources, string $source, ExternalIdScheme $scheme, string $folderId, array $conversions): bool
    {
        $named = $sources->fileIds[$scheme->value] ?? null;

        return $source === MetadataProviderAnchor::FOLDER_SOURCE && $named !== null && strcasecmp($named, $folderId) !== 0
            && !self::isDead($sources, $scheme, $named, $conversions);
    }

    /**
     * The provider id another scheme's id converts to, '' when the provider knows none, or the
     * failed answer that kept the question from being answered. A recorded miss or a refusal for the
     * title outranks the stored row's conversion, so a record that did not link the id, or that
     * names another work, is not fetched again.
     *
     * @param array<string, string> $conversions
     * @return string|Result<string>
     */
    private function converted(
        MetadataProviderTitles $titles,
        Connection $connection,
        MetadataProviderTitleSources $sources,
        ExternalIdScheme $scheme,
        string $externalId,
        string $source,
        MetadataProviderMatchKind $matchKind,
        ?MetadataProviderTitleRow $stored,
        array &$conversions,
        MetadataProviderPass $pass,
    ): string|Result {
        $kind = $sources->kind;
        $key = self::conversionKey($kind, $scheme, $externalId);
        if (($conversions[$key] ?? null) === '' || ($conversions[self::refusalKey($kind, $scheme, $externalId, $sources->mediaTitleId)] ?? null) === '') {
            return '';
        }
        if ($stored !== null && $stored->matchKind === $matchKind && $stored->matchScheme === $scheme && $stored->matchExternalId === $externalId && $stored->matchSource === $source) {
            return $stored->providerId;
        }
        if (isset($conversions[$key])) {
            return $conversions[$key];
        }

        $answer = MetadataProviderFailure::quietForOneTitle($titles->convert($connection, $kind, $scheme, $externalId, $pass))->log($this->resultHandler, __METHOD__);
        if ($answer->isFailure()) {
            return $answer;
        }

        return $conversions[$key] = $answer->getValue();
    }

    /**
     * The anchor found, its conflict flag set from the stored record's links when the stored row
     * stands on the same anchor, so a title the last fetch checked is not fetched again for its
     * flag: confirmed clears it, and contradicted raises it.
     *
     * @return array{anchor: MetadataProviderAnchor, externalId: ?string, failure: null}
     */
    private static function checked(MetadataProviderAnchor $anchor, ?string $externalId, MetadataProviderTitleSources $sources, ExternalIdScheme $scheme, ?MetadataProviderTitleRow $stored): array
    {
        if ($stored === null || !$stored->isFetched() || !$stored->anchoredAs($anchor, $externalId) || !MetadataProviderWitnesses::checksAnchor($sources->kind, $scheme, $anchor)) {
            return self::found($anchor, $externalId);
        }
        $verdict = MetadataProviderWitnesses::verdict($stored->links, MetadataProviderWitnesses::of($sources, $scheme));
        $flag = match ($verdict) {
            MetadataProviderIdVerdict::Confirmed    => false,
            MetadataProviderIdVerdict::Contradicted => true,
            default                                 => $anchor->idConflict,
        };

        return self::found($anchor->withConflict($flag), $externalId);
    }

    /** @return array{anchor: MetadataProviderAnchor, externalId: ?string, failure: null} */
    private static function found(MetadataProviderAnchor $anchor, ?string $externalId): array
    {
        return ['anchor' => $anchor, 'externalId' => $externalId, 'failure' => null];
    }
}
