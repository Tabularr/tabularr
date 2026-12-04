<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\FolderIdParser;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitleSources;

/**
 * Builds a calibration's answer key: the provider id each title should match, from every id the
 * folder and the sources hold, and what the provider says of it today.
 *
 * 1. Every source and the folder name their ids.
 * 2. The provider's own id is the truth. Without one, the first other-scheme id the provider
 *    converts is.
 * 3. Two different ids in the scheme the truth rests on are a disagreement, which a grade sets
 *    aside: the provider's own scheme, or the scheme the truth was converted from. Two ids in
 *    another scheme leave the truth standing.
 * 4. The provider is asked for the truth. Nothing under it is Gone, another id is Moved.
 *
 * The provider is asked through the caller's title service, which in a calibration is the cache.
 */
final readonly class CalibrationAnswerKey
{
    public function __construct(private ResultHandler $resultHandler) {}

    /**
     * The truth of each title, keyed as the sources are.
     *
     * @param array<int, MetadataProviderTitleSources> $sources
     * @return array<int, CalibrationTruth>
     */
    public function truths(MetadataProviderTitles $titles, Connection $connection, MetadataProviderLocale $locale, MetadataProviderPass $pass, array $sources): array
    {
        $scheme = $titles->idScheme();
        $truths = [];
        $asks = [];
        foreach ($sources as $titleId => $title) {
            $named = self::named($title);
            $own = self::firstOwn($named, $scheme);
            $restsOn = $scheme;
            if ($own === '') {
                $converted = $this->converted($titles, $connection, $pass, $title, $named, $scheme);
                $own = $converted === null ? null : $converted['id'];
                $restsOn = $converted['scheme'] ?? null;
            }
            if ($restsOn !== null && self::disagrees($named, $restsOn)) {
                $truths[$titleId] = new CalibrationTruth(CalibrationTruthState::Disagree, self::firstOwn($named, $scheme), '', $named);
                continue;
            }
            if ($own === null || $own === '') {
                $state = $own === null ? CalibrationTruthState::Unknown : CalibrationTruthState::NoProviderId;
                $truths[$titleId] = new CalibrationTruth($state, '', '', $named);
                continue;
            }
            $asks[$titleId] = ['kind' => $title->kind, 'id' => $own, 'locale' => $locale];
            $truths[$titleId] = new CalibrationTruth(CalibrationTruthState::Unknown, $own, '', $named);
        }

        foreach ($titles->titles($connection, $asks, $pass) as $titleId => $answer) {
            $answer->log($this->resultHandler, __METHOD__);
            $truth = $truths[$titleId];
            if ($answer->isSuccess()) {
                $found = $answer->getValue();
                $truths[$titleId] = $found->providerId === $truth->providerId
                    ? new CalibrationTruth(CalibrationTruthState::Clear, $truth->providerId, '', $truth->named, $found->title, $found->year)
                    : new CalibrationTruth(CalibrationTruthState::Moved, $truth->providerId, $found->providerId, $truth->named, $found->title, $found->year);
            } elseif ($answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                $truths[$titleId] = new CalibrationTruth(CalibrationTruthState::Gone, $truth->providerId, '', $truth->named);
            }
        }

        return $truths;
    }

    /**
     * The ids each source holds, the folder's tokens under `folder` last.
     *
     * @return array<string, array<string, string>>
     */
    public static function named(MetadataProviderTitleSources $title): array
    {
        $named = $title->idsBySource;
        $folder = array_filter(
            array_map(static fn(int|string|null $id): string => $id === null ? '' : (string) $id, FolderIdParser::parse($title->titlePath)),
            static fn(string $id): bool => $id !== '',
        );
        if ($folder !== []) {
            $named[MetadataProviderAnchor::FOLDER_SOURCE] = $folder;
        }

        return $named;
    }

    /**
     * Whether the sources name two different ids in a scheme.
     *
     * @param array<string, array<string, string>> $named
     */
    private static function disagrees(array $named, ExternalIdScheme $scheme): bool
    {
        $ids = [];
        foreach ($named as $held) {
            if (isset($held[$scheme->value])) {
                $ids[$held[$scheme->value]] = true;
            }
        }

        return count($ids) > 1;
    }

    /** @param array<string, array<string, string>> $named */
    private static function firstOwn(array $named, ExternalIdScheme $scheme): string
    {
        foreach ($named as $ids) {
            if (isset($ids[$scheme->value])) {
                return $ids[$scheme->value];
            }
        }

        return '';
    }

    /**
     * The provider id the first convertible other-scheme id answers and that id's scheme, an
     * empty id and no scheme when none converts, or null when the provider could not be asked.
     *
     * @param array<string, array<string, string>> $named
     * @return array{id: string, scheme: ?ExternalIdScheme}|null
     */
    private function converted(MetadataProviderTitles $titles, Connection $connection, MetadataProviderPass $pass, MetadataProviderTitleSources $title, array $named, ExternalIdScheme $own): ?array
    {
        foreach ($named as $ids) {
            foreach (ExternalIdScheme::cases() as $scheme) {
                if ($scheme === $own || !isset($ids[$scheme->value])) {
                    continue;
                }
                $answer = $titles->convert($connection, $title->kind, $scheme, $ids[$scheme->value], $pass)->log($this->resultHandler, __METHOD__);
                if ($answer->isFailure()) {
                    return null;
                }
                if ($answer->getValue() !== '') {
                    return ['id' => $answer->getValue(), 'scheme' => $scheme];
                }
            }
        }

        return ['id' => '', 'scheme' => null];
    }
}
