<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MetadataSource;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\MetadataChoices\MetadataChoicePart;
use App\Library\MetadataChoices\MetadataChoicePatch;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Realtime\Mercure\Events\TitleTagsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/** Puts the provider of an episode order first for its series, for the places that choose an order alone. */
readonly class EpisodeOrderFirstSource
{
    public function __construct(
        private TitleMetadataChoiceRepository $choices,
        private MetadataChoiceResolver $resolver,
        private MetadataChoiceEditor $editor,
        private MercurePublisher $mercure,
        private ResultHandler $resultHandler,
    ) {}

    /** @return Result<array{before: string|null}> The first source before, '' for the default, or null where the provider was it. */
    public function follow(int $titleId, string $service): Result
    {
        $read = $this->choices->forTitles([$titleId]);
        if ($read->isFailure()) {
            return $read;
        }
        $resolved = $this->resolver->forTitles([$titleId]);
        if ($resolved->isFailure()) {
            return $resolved;
        }
        $before = ($read->getValue()[$titleId] ?? null)?->firstSource;
        $source = MetadataSource::tryFrom($service);
        if ($source === null || $resolved->getValue()->for($titleId)->firstSource === $source) {
            return Result::successWithArray(['before' => null], 'The first source stays.', LogLevel::Debug);
        }
        $saved = $this->editor->save([$titleId], new MetadataChoicePatch([MetadataChoicePart::FirstSource], $source));
        if ($saved->isFailure()) {
            return $saved;
        }
        $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles([$titleId]))->log($this->resultHandler, __METHOD__);

        return Result::successWithArray(['before' => $before->value ?? ''], 'First source saved.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Saves again the first source {@see follow()} moved, which the Undo of Use does.
     *
     * @param string $before The first source before, '' for the default.
     * @return Result<null>
     */
    public function putBack(int $titleId, string $before): Result
    {
        $saved = $this->editor->save([$titleId], new MetadataChoicePatch([MetadataChoicePart::FirstSource], MetadataSource::tryFrom($before)));
        if ($saved->isFailure()) {
            return $saved;
        }
        $this->mercure->publishEvent(MercureTopics::titleTags(), TitleTagsChangedEvent::forTitles([$titleId]))->log($this->resultHandler, __METHOD__);

        return Result::success('First source put back.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }
}
