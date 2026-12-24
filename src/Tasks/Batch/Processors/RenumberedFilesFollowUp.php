<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\ValueObjects\MovedEpisodes;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MetadataProvider\EpisodeMap\RenumberedFileAnswers;

/**
 * Finishes what a run's renames change once they took files to other episodes, as a library scan
 * finishes it for a rename it finds, because the next scan sees those files as unchanged.
 *
 * A person's choice of an episode goes with its file, a subtitle whose row was renamed before its
 * video's joins the video's new episode, and the series is matched again, so its Episode Matching
 * card is right as soon as the run ends. The media servers are read again for the files after the run,
 * and that read judges what they show, but a run that asks no connection to rescan has none read, so
 * its merge judges them. A run whose files all stayed on their episodes asks nothing.
 */
readonly class RenumberedFilesFollowUp
{
    public function __construct(
        private RenumberedFileAnswers $answers,
        private CompanionItemReclaimer $companions,
        private MediaIdentityRepository $identity,
        private MetadataMergeService $merge,
        private LibraryChangeBroadcaster $broadcaster,
        private ResultHandler $resultHandler,
    ) {}

    /** @param array<int, MovedEpisodes> $moved The episodes each file that went to others had and has, by the file's row now. */
    public function after(array $moved): void
    {
        if ($moved === []) {
            return;
        }
        $files = [];
        foreach ($moved as $fileId => $episodes) {
            $files[$episodes->titleId][$fileId] = ['before' => $episodes->before, 'after' => $episodes->after];
        }
        foreach ($files as $titleId => $ofTitle) {
            $this->answers->carryPlaced($titleId, $ofTitle)->log($this->resultHandler, __METHOD__);
        }
        $titles = array_keys($files);
        $paths = [];
        foreach ($titles as $titleId) {
            $title = $this->identity->findTitleById($titleId)->log($this->resultHandler, __METHOD__);
            $paths[] = $title->isSuccess() ? RowCast::string($title->getValue()['title_path'] ?? null) : '';
        }
        $this->companions->reclaim(array_values(array_filter($paths, static fn(string $path): bool => $path !== '')))->log($this->resultHandler, __METHOD__);
        $this->merge->mergeTitles($titles, judgeServers: !$this->broadcaster->asksConnections())->log($this->resultHandler, __METHOD__);
    }
}
