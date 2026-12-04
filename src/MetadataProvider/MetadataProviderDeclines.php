<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;

/**
 * The metadata providers a person marked a title as not on, keyed by the id scheme each stands on,
 * so a page that shows the title's ids can tell an id a source names from a match.
 *
 * A decision holds only while the title's folder keeps the name it was made under, by
 * {@see holds()}, which every pass reads too, so a renamed folder ends it on the pages when it
 * ends it for the pass.
 */
final readonly class MetadataProviderDeclines
{
    public function __construct(
        private MetadataProviderTitlesRegistry $titlesRegistry,
        private MetadataProviderTitleChoiceRepository $choices,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The label of each provider the title was marked as not on under the folder name of
     * `$titlePath`, keyed by the provider's id scheme, such as `tmdb` => `TMDB`. A failed read
     * answers none, so the page shows the ids as it would without a decision.
     *
     * @return array<string, string>
     */
    public function forTitle(int $titleId, string $titlePath): array
    {
        $out = [];
        foreach ($this->titlesRegistry->types() as $type) {
            $titles = $this->titlesRegistry->forType($type);
            if ($titles === null) {
                continue;
            }
            $declined = $this->choices->notOnProvider($type, [$titleId])->log($this->resultHandler, __METHOD__);
            if ($declined->isSuccess() && self::holds($declined->getValue()[$titleId] ?? null, $titlePath)) {
                $out[$titles->idScheme()->value] = MetadataProviderColumnGroups::typeLabel($type);
            }
        }

        return $out;
    }

    /**
     * Whether a decision made under the folder name `$declinedFolder`, or none when null, still
     * holds for the title at `$titlePath`: until the person decides again or the folder is
     * renamed.
     */
    public static function holds(?string $declinedFolder, string $titlePath): bool
    {
        return $declinedFolder !== null && $declinedFolder === basename(PathNormalizer::normalize($titlePath));
    }
}
