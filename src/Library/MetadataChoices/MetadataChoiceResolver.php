<?php

declare(strict_types=1);

namespace App\Library\MetadataChoices;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * The one place a title's metadata choices are resolved. Each part takes the title's choice, else its
 * library path's, else the install's. See docs/METADATA_SOURCES.md "Choices for one title".
 */
class MetadataChoiceResolver
{
    public function __construct(
        private readonly TitleMetadataChoiceRepository $titles,
        private readonly Config $config,
        private readonly LibraryPathChoices $paths,
    ) {}

    /**
     * The choices of the given titles.
     *
     * @param list<int> $titleIds
     * @return Result<MetadataChoiceSet>
     */
    public function forTitles(array $titleIds): Result
    {
        return $this->set($this->titles->forTitles($titleIds), $this->pathsOf($titleIds), null);
    }

    /**
     * The choices of the given titles, with the parts each one chose.
     *
     * @param list<int> $titleIds
     * @return Result<MetadataChoiceSet>
     */
    public function withParts(array $titleIds): Result
    {
        return $this->set($this->titles->forTitles($titleIds), $this->pathsOf($titleIds), $this->titles->withEpisodeOrder($titleIds));
    }

    /**
     * The choices of every title.
     *
     * @return Result<MetadataChoiceSet>
     */
    public function forEveryTitle(): Result
    {
        $folders = $this->paths->folders();

        return $this->set($this->titles->all(), $folders === [] ? null : $this->titles->pathsUnder($folders), null);
    }

    /**
     * What the given choices resolve to, for a title that would have them.
     *
     * @param array<int, MetadataChoices> $chosen Keyed by title id.
     * @param array<int, string> $titlePaths Each title's path, keyed by title id.
     */
    public function of(array $chosen, array $titlePaths): MetadataChoiceSet
    {
        return $this->setOf($chosen, array_intersect_key($titlePaths, $chosen), []);
    }

    /** What a title's library path chose, which a part the title did not choose takes. */
    public function pathChoices(string $titlePath): MetadataChoices
    {
        return $this->paths->forTitlePath($titlePath);
    }

    /** What a title has where neither it nor its library path chose anything. */
    public function install(): ResolvedMetadataChoices
    {
        return $this->resolved(new MetadataChoices());
    }

    /** What one set of choices resolves to over the install's. */
    public function resolved(MetadataChoices $choices): ResolvedMetadataChoices
    {
        return new ResolvedMetadataChoices(
            $choices->firstSource,
            $choices->providerLanguage ?? $this->config->settingString('metadata.provider_language'),
            $choices->providerLanguage !== null,
            $choices->certificationCountry ?? $this->config->settingString('metadata.certification_country'),
            $choices->certificationCountry !== null,
            $choices->useOriginalTitle ?? $this->config->settingBool('metadata.use_original_title'),
        );
    }

    /**
     * The titles' paths, or null where no library path chose anything and none is read.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>|null
     */
    private function pathsOf(array $titleIds): ?Result
    {
        return $this->paths->folders() === [] ? null : $this->titles->paths($titleIds);
    }

    /**
     * @param Result<array<int, MetadataChoices>> $chosen
     * @param Result<array<int, string>>|null $paths Each title's path, or null where no library path chose anything.
     * @param Result<list<int>>|null $ordered The titles that have an episode order chosen, or null where the parts are not read.
     * @return Result<MetadataChoiceSet>
     */
    private function set(Result $chosen, ?Result $paths, ?Result $ordered): Result
    {
        if ($chosen->isFailure()) {
            return $chosen;
        }
        if ($paths !== null && $paths->isFailure()) {
            return $paths;
        }
        if ($ordered !== null && $ordered->isFailure()) {
            return $ordered;
        }
        $orders = array_fill_keys($ordered === null ? [] : $ordered->getValue(), true);
        $parts = [];
        foreach ($chosen->getValue() as $titleId => $choices) {
            $parts[$titleId] = MetadataChoicePart::of($choices, isset($orders[$titleId]));
        }
        foreach (array_keys(array_diff_key($orders, $parts)) as $titleId) {
            $parts[$titleId] = MetadataChoicePart::of(new MetadataChoices(), true);
        }

        return Result::successWithObject($this->setOf($chosen->getValue(), $paths === null ? [] : $paths->getValue(), $parts), 'Metadata choices resolved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param array<int, MetadataChoices> $chosen
     * @param array<int, string> $titlePaths
     * @param array<int, list<string>> $parts
     */
    private function setOf(array $chosen, array $titlePaths, array $parts): MetadataChoiceSet
    {
        $byTitle = [];
        $shared = [];
        foreach (array_keys($chosen + $titlePaths) as $titleId) {
            $own = $chosen[$titleId] ?? new MetadataChoices();
            $both = isset($titlePaths[$titleId]) ? $own->over($this->paths->forTitlePath($titlePaths[$titleId])) : $own;
            if (!$both->isEmpty()) {
                $byTitle[$titleId] = $shared[$both->key()] ??= $this->resolved($both);
            }
        }

        return new MetadataChoiceSet($this->install(), $byTitle, $parts);
    }
}
