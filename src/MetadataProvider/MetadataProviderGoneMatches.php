<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\Model\MediaKind;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;

/**
 * Which matches a person confirmed stand on a record the provider no longer holds, and the
 * sentence the pages show for one.
 *
 * A pass that fetches a confirmed match and gets the provider's answer that it holds nothing
 * under the id records that answer with the other ids it holds nothing under, keyed by
 * {@see MetadataProviderAnchors::conversionKey()}. The match is kept and nothing replaces it by
 * itself, so only the pages say it. A request that got no answer, such as an outage or a
 * refused key, records nothing, and a later fetch that finds the record again clears it.
 */
final readonly class MetadataProviderGoneMatches
{
    public function __construct(
        private MetadataProviderTitlesRegistry $titlesRegistry,
        private MetadataProviderConversionAbsenceRepository $absences,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The titles among the given whose confirmed id the provider answered it no longer holds.
     *
     * @param array<int, array{kind: MediaKind, id: string}> $confirmed The confirmed id and kind of each title, keyed by title id.
     * @return array<int, true> Keyed by title id.
     */
    public function gone(string $service, array $confirmed): array
    {
        $titles = $this->titlesRegistry->forType($service);
        if ($titles === null || $confirmed === []) {
            return [];
        }
        $keys = [];
        foreach ($confirmed as $titleId => $match) {
            if ($match['id'] !== '') {
                $keys[$titleId] = MetadataProviderAnchors::conversionKey($match['kind'], $titles->idScheme(), $match['id']);
            }
        }
        $misses = $this->absences->missesOfType($service, array_values($keys))->log($this->resultHandler, __METHOD__);
        if ($misses->isFailure()) {
            return [];
        }
        $out = [];
        foreach ($keys as $titleId => $key) {
            if (isset($misses->getValue()[$key])) {
                $out[$titleId] = true;
            }
        }

        return $out;
    }

    /** What to do about a confirmed match whose record the provider no longer holds. */
    public const string ADVICE = 'Use Search Match to choose another.';

    /**
     * The sentence a page shows for a confirmed match whose record the provider no longer holds,
     * which a warning line colors alone, with {@see self::ADVICE} after it in the text color.
     */
    public static function gist(string $label): string
    {
        return $label . ' no longer has this record.';
    }

    /** What happened and what to do about it, as one text for a page that colors neither. */
    public static function text(string $label): string
    {
        return self::gist($label) . ' ' . self::ADVICE;
    }
}
