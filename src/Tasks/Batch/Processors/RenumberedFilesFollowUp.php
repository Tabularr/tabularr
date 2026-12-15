<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\CompanionItemReclaimer;
use App\MetadataProvider\EpisodeMap\RenumberedFileAnswers;

/**
 * Finishes what a run's renames change once they took files to other episodes, as a library scan
 * finishes it for a rename it finds, because the next scan sees those files as unchanged.
 *
 * A person's choice of an episode goes with its file, a subtitle whose row was renamed before its
 * video's joins the video's new episode, and the series is matched again, so its Episode Matching
 * card is right as soon as the run ends. A run whose files all stayed on their episodes asks one
 * read and nothing more.
 */
final readonly class RenumberedFilesFollowUp
{
    public function __construct(
        private RenumberedFileAnswers $answers,
        private CompanionItemReclaimer $companions,
        private MediaIdentityRepository $identity,
        private MetadataMergeService $merge,
        private ResultHandler $resultHandler,
    ) {}

    /** @param array<int, int> $files The row each renamed file has now, by the row it had before. */
    public function after(array $files): void
    {
        $carried = $this->answers->carry($files)->log($this->resultHandler, __METHOD__);
        $titles = $carried->isSuccess() ? $carried->getValue() : [];
        if ($titles === []) {
            return;
        }
        $paths = [];
        foreach ($titles as $titleId) {
            $title = $this->identity->findTitleById($titleId)->log($this->resultHandler, __METHOD__);
            $paths[] = $title->isSuccess() ? RowCast::string($title->getValue()['title_path'] ?? null) : '';
        }
        $this->companions->reclaim(array_values(array_filter($paths, static fn(string $path): bool => $path !== '')))->log($this->resultHandler, __METHOD__);
        $this->merge->mergeTitles($titles)->log($this->resultHandler, __METHOD__);
    }
}
