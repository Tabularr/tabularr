<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Connections\Registry\Connection;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\Models\MetadataProviderLocale;

/**
 * Answers the matcher from a metadata provider's title service over one pass.
 *
 * A failed search or read is logged and left out, so the matcher treats it as unknown, and the
 * first such failure's reason is kept for a caller that tells a person why nothing was found. A read
 * the provider answers with {@see MetadataProviderFailure::NotFound} is a null detail. It counts
 * the searches and reads it asks for, so the pass's request count includes the matcher's.
 */
final class PortMatchLookup implements MatchLookup
{
    private int $requests = 0;

    private ?MetadataProviderFailure $failure = null;

    public function __construct(
        private readonly MetadataProviderTitles $titles,
        private readonly Connection $connection,
        private readonly MetadataProviderLocale $locale,
        private readonly MetadataProviderPass $pass,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The searches and detail reads this lookup asked the provider for. */
    public function requests(): int
    {
        return $this->requests;
    }

    /** Why the first search or read that got no answer got none, or null when every one was answered. */
    public function failure(): ?MetadataProviderFailure
    {
        return $this->failure;
    }

    public function retries(): array
    {
        return [...MatchQueryForm::retries(), ...$this->titles->searchRetries()];
    }

    public function search(array $requests): array
    {
        $this->requests += count($requests);
        $out = [];
        foreach ($this->titles->searches($this->connection, $requests, $this->locale, $this->pass) as $key => $answer) {
            $answer->log($this->resultHandler, __METHOD__);
            if ($answer->isSuccess()) {
                $out[$key] = $answer->getValue();
            } else {
                $this->noteFailure($answer->getFailureReason());
            }
        }

        return $out;
    }

    public function details(array $requests): array
    {
        $this->requests += count($requests);
        $out = [];
        $asks = array_map(fn(array $request): array => $request + ['locale' => $this->locale, 'episodeLengths' => true], $requests);
        foreach ($this->titles->titles($this->connection, $asks, $this->pass) as $key => $answer) {
            $answer->log($this->resultHandler, __METHOD__);
            if ($answer->isSuccess()) {
                $out[$key] = MatchDetail::fromTitle($answer->getValue());
            } elseif ($answer->getFailureReason() === MetadataProviderFailure::NotFound) {
                $out[$key] = null;
            } else {
                $this->noteFailure($answer->getFailureReason());
            }
        }

        return $out;
    }

    private function noteFailure(mixed $reason): void
    {
        $this->failure ??= $reason instanceof MetadataProviderFailure ? $reason : MetadataProviderFailure::BadAnswer;
    }
}
