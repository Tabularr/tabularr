<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitle;

/**
 * A metadata provider's title service seen through the calibration's record of its answers.
 *
 * A request already recorded is answered from the record. Any other is sent to the provider and
 * its answer recorded. In a rescore a search or a conversion the record lacks is answered as a
 * failure without a request, but a title's record is still asked for, because the matcher reads
 * the details of a candidate that leads its list unread, which a run recorded before it did so
 * lacks, and a rescore without them would grade the title otherwise than a live match does. A
 * title the provider holds nothing under is recorded too, so it is not asked again. A failure of
 * any other kind is not recorded, and the next run asks again.
 *
 * A title is recorded with the fields the matcher and the answer key read, not the whole answer.
 */
final class CachedProviderTitles implements MetadataProviderTitles
{
    /**
     * The record key's prefix for a search. Searches ask for adult titles too, and a search
     * recorded under `search` did not, so its answer is not read.
     */
    private const string SEARCH_RECORD = 'search-adult';

    /** Requests answered from the record. */
    public int $recorded = 0;

    /** Requests sent to the provider. */
    public int $sent = 0;

    /** Requests a rescore could not answer, because the record lacks them. */
    public int $missing = 0;

    public function __construct(
        private readonly MetadataProviderTitles $inner,
        private readonly CalibrationAnswerRepository $answers,
        private readonly ResultHandler $resultHandler,
        private readonly string $provider,
        private readonly bool $recordOnly,
    ) {}

    public function types(): array
    {
        return $this->inner->types();
    }

    public function idScheme(): ExternalIdScheme
    {
        return $this->inner->idScheme();
    }

    public function titles(Connection $connection, array $requests, MetadataProviderPass $pass): array
    {
        $keys = array_map(static fn(array $request): string => 'title|' . $request['kind']->value . '|' . $request['locale']->language . '|' . trim($request['id']), $requests);
        $recorded = $this->recorded($keys);
        $out = [];
        $misses = [];
        foreach ($requests as $index => $request) {
            $json = $recorded[$keys[$index]] ?? null;
            $answer = $json === null ? null : self::decodedTitle($json, $request['kind']);
            if ($answer !== null) {
                $out[$index] = $answer;
                continue;
            }
            $misses[$index] = $request;
        }
        if ($misses !== []) {
            $this->sent += count($misses);
            $toRecord = [];
            foreach ($this->inner->titles($connection, $misses, $pass) as $index => $answer) {
                $out[$index] = $answer;
                $json = self::encodedTitle($answer);
                if ($json !== null) {
                    $toRecord[$keys[$index]] = $json;
                }
            }
            $this->record($toRecord);
        }
        ksort($out);

        return $out;
    }

    public function convert(Connection $connection, MediaKind $kind, ExternalIdScheme $scheme, string $externalId, MetadataProviderPass $pass): Result
    {
        $key = 'convert|' . $kind->value . '|' . $scheme->value . '|' . trim($externalId);
        $json = $this->recorded([$key])[$key] ?? null;
        if ($json !== null) {
            $id = Cast::toString(Json::decodeObjectOrEmpty($json)['id'] ?? null);

            return Result::successWithString($id, '', LogLevel::Debug);
        }
        if ($this->recordOnly) {
            $this->missing++;

            return self::notRecorded($key);
        }

        $this->sent++;
        $answer = $this->inner->convert($connection, $kind, $scheme, $externalId, $pass);
        if ($answer->isSuccess()) {
            $encoded = Json::encodeValue(['id' => $answer->getValue()]);
            if ($encoded !== null) {
                $this->record([$key => $encoded]);
            }
        }

        return $answer;
    }

    public function searchRetries(): array
    {
        return $this->inner->searchRetries();
    }

    public function searches(Connection $connection, array $requests, MetadataProviderLocale $locale, MetadataProviderPass $pass): array
    {
        $keys = array_map(
            static fn(array $request): string => self::SEARCH_RECORD . '|' . $request['kind']->value . '|' . $locale->language . '|' . ($request['year'] ?? '') . '|' . trim($request['name']),
            $requests,
        );
        $recorded = $this->recorded($keys);
        $out = [];
        $misses = [];
        foreach ($requests as $index => $request) {
            $json = $recorded[$keys[$index]] ?? null;
            if ($json !== null) {
                $out[$index] = Result::successWithArray(self::decodedCandidates($json, $request['kind']), '', LogLevel::Debug);
                continue;
            }
            $misses[$index] = $request;
        }
        if ($misses !== [] && !$this->recordOnly) {
            $this->sent += count($misses);
            $toRecord = [];
            foreach ($this->inner->searches($connection, $misses, $locale, $pass) as $index => $answer) {
                $out[$index] = $answer;
                if ($answer->isSuccess()) {
                    $json = self::encodedCandidates($answer->getValue());
                    if ($json !== null) {
                        $toRecord[$keys[$index]] = $json;
                    }
                }
            }
            $this->record($toRecord);
        } elseif ($misses !== []) {
            $this->missing += count($misses);
            foreach (array_keys($misses) as $index) {
                $out[$index] = self::notRecorded($keys[$index]);
            }
        }
        ksort($out);

        return $out;
    }

    /** A calibration reads no address, so this asks the provider without a record. */
    public function addressId(Connection $connection, MediaKind $kind, string $address, MetadataProviderPass $pass): Result
    {
        return $this->inner->addressId($connection, $kind, $address, $pass);
    }

    public function changedIds(Connection $connection, MediaKind $kind, string $day, MetadataProviderPass $pass): Result
    {
        return self::notRecorded('changes|' . $kind->value . '|' . $day);
    }

    /** A calibration reads no change list, so it asks no title. */
    public function titleChangeWindowDays(MediaKind $kind): ?int
    {
        return null;
    }

    /** A calibration reads no change list, so every title's answer is one it holds no record of. */
    public function changedBetween(Connection $connection, MediaKind $kind, array $providerIds, string $firstDay, string $lastDay, MetadataProviderPass $pass): array
    {
        return array_map(static fn(string $id): Result => self::notRecorded('title-changes|' . $kind->value . '|' . $id . '|' . $firstDay . '|' . $lastDay), $providerIds);
    }

    /**
     * @param list<string>|array<int, string> $keys
     * @return array<string, string>
     */
    private function recorded(array $keys): array
    {
        $found = $this->answers->answers($this->provider, array_values($keys))->log($this->resultHandler, __METHOD__);
        $hits = $found->isSuccess() ? $found->getValue() : [];
        $this->recorded += count(array_intersect_key(array_flip(array_values($keys)), $hits));

        return $hits;
    }

    /** @param array<string, string> $answers */
    private function record(array $answers): void
    {
        if ($answers !== []) {
            $this->answers->record($this->provider, $answers)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * The recorded form of a title answer: its fields when found, a not-found marker, or null for
     * a failure that is not recorded.
     *
     * @param Result<MetadataProviderTitle> $answer
     */
    private static function encodedTitle(Result $answer): ?string
    {
        if ($answer->isFailure()) {
            return $answer->getFailureReason() === MetadataProviderFailure::NotFound ? Json::encodeValue(['found' => false]) : null;
        }
        $title = $answer->getValue();
        $seasons = [];
        foreach ($title->seasonEpisodeCounts as $season => $episodes) {
            $seasons[] = [$season, $episodes];
        }

        return Json::encodeValue([
            'found'     => true,
            'id'        => $title->providerId,
            'title'     => $title->title,
            'original'  => $title->originalTitle,
            'year'      => $title->year,
            'language'  => $title->originalLanguageCode,
            'alternate' => $title->alternateTitles,
            'ids'       => $title->externalIds,
            'runtime'   => $title->durationSeconds,
            'seasons'   => $seasons,
        ]);
    }

    /** @return Result<MetadataProviderTitle>|null Null for a record that cannot be read. */
    private static function decodedTitle(string $json, MediaKind $kind): ?Result
    {
        $row = Json::decodeObjectOrEmpty($json);
        if (!isset($row['found'])) {
            return null;
        }
        if ($row['found'] !== true) {
            return Result::invalidArgumentFailure('The provider holds no such title, as recorded.', LogLevel::Debug, MetadataProviderFailure::NotFound)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $seasons = [];
        foreach (Cast::toList($row['seasons'] ?? null) as $pair) {
            $pair = Cast::toList($pair);
            $seasons[Cast::toInt($pair[0] ?? null)] = Cast::toInt($pair[1] ?? null);
        }
        $ids = [];
        $held = Cast::toStringKeyedArray($row['ids'] ?? null);
        foreach (ExternalIdScheme::cases() as $scheme) {
            if (isset($held[$scheme->value])) {
                $ids[$scheme->value] = Cast::toString($held[$scheme->value]);
            }
        }
        $runtime = $row['runtime'] ?? null;

        return Result::successWithObject(new MetadataProviderTitle(
            Cast::toString($row['id'] ?? null),
            $kind,
            Cast::toString($row['title'] ?? null),
            Cast::toString($row['original'] ?? null),
            Cast::toIntOrNull($row['year'] ?? null),
            Cast::toString($row['language'] ?? null),
            alternateTitles: array_values(array_map(Cast::toString(...), Cast::toList($row['alternate'] ?? null))),
            externalIds: $ids,
            durationSeconds: $runtime === null ? null : Cast::toFloat($runtime),
            seasonEpisodeCounts: $seasons,
        ), '', LogLevel::Debug);
    }

    /** @param list<MetadataProviderCandidate> $candidates */
    private static function encodedCandidates(array $candidates): ?string
    {
        return Json::encodeValue(array_map(static fn(MetadataProviderCandidate $candidate): array => [
            $candidate->providerId,
            $candidate->title,
            $candidate->originalTitle,
            $candidate->year,
            $candidate->originalLanguageCode,
        ], $candidates));
    }

    /** @return list<MetadataProviderCandidate> */
    private static function decodedCandidates(string $json, MediaKind $kind): array
    {
        $candidates = [];
        foreach (Json::decodeArrayOrEmpty($json) as $row) {
            $row = Cast::toList($row);
            $candidates[] = new MetadataProviderCandidate(
                Cast::toString($row[0] ?? null),
                $kind,
                Cast::toString($row[1] ?? null),
                Cast::toString($row[2] ?? null),
                Cast::toIntOrNull($row[3] ?? null),
                Cast::toString($row[4] ?? null),
            );
        }

        return $candidates;
    }

    /** @return Result<never> */
    private static function notRecorded(string $key): Result
    {
        return Result::invalidArgumentFailure('The calibration has no recorded answer for ' . $key . '.', LogLevel::Debug, MetadataProviderFailure::PassEnded)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
