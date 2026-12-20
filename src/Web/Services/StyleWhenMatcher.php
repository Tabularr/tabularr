<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Web\Query\StyleWhenQueryBuilder;
use App\Web\Repositories\MediaRowEnrichmentRepository;

/**
 * Asks the database which files of a page meet each style's Only When group, so the table
 * loads no column a style only reads.
 *
 * It runs one query per group whose style decorates a visible column. A group whose query
 * fails, or none of whose rules can be checked, matches nothing.
 */
class StyleWhenMatcher
{
    public function __construct(
        private readonly MediaFilterRuleResolver $mediaFilterRuleResolver,
        private readonly StyleWhenQueryBuilder $styleWhenQueryBuilder,
        private readonly MediaRowEnrichmentRepository $mediaRowEnrichmentRepository,
        private readonly LibraryRepository $libraryRepository,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly MonotonicClock $monotonicClock,
    ) {}

    /**
     * @param list<int> $mediaFileIds
     * @param string[] $visibleColumnKeys
     */
    public function resolve(StyleEvaluator $styleEvaluator, array $mediaFileIds, array $visibleColumnKeys): void
    {
        $groups = $styleEvaluator->whenGroupsFor($visibleColumnKeys);
        if ($groups === [] || $mediaFileIds === []) {
            return;
        }

        $listed = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        /** @var array<int, array<string, mixed>> $libraries */
        $libraries = $listed->isSuccess() ? $listed->getValue() : [];
        foreach ($groups as $key => $group) {
            $startedAt = $this->monotonicClock->now();
            $query = $this->styleWhenQueryBuilder->build(
                $this->mediaFilterRuleResolver->resolveStandaloneRules($group['rules'], $libraries),
                $group['cell_source'],
                $mediaFileIds,
            );
            if ($query === null) {
                continue;
            }
            $matches = $this->mediaRowEnrichmentRepository->fetchStyleWhenMatches($query)->log($this->resultHandler, __METHOD__);
            if ($matches->isFailure()) {
                continue;
            }
            $styleEvaluator->applyWhenMatches($key, $matches->getValue());

            $this->logger->debug(sprintf(
                NameMark::fromStars('*Only When* match for style %s in %.2fms (files=%d, matched=%s).'),
                $key,
                ($this->monotonicClock->now() - $startedAt) * 1000,
                count($mediaFileIds),
                CountFormatter::format(count($matches->getValue())),
            ), LogCategory::forClass(self::class));
        }
    }
}
