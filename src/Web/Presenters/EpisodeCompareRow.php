<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFit;

/** One file on the side by side list: its episode on the left and the order's on the right. */
final readonly class EpisodeCompareRow
{
    /**
     * @param list<string> $proofs
     * @param list<array{value: string, label: string, group?: string}> $options What the file's first list offers, the two
     *                                                                       episodes a file named otherwise can be each under its heading.
     * @param string $chosen What the first list has chosen: `auto`, `none`, or the first episode of a person's answer.
     * @param list<array{value: string, label: string}> $further The further episodes of a person's answer, for a file that holds more than one, each with a list of its own.
     * @param bool $named Whether the file is named for another episode than the one Sonarr has it under and no person
     *                    decided yet which it holds, so its list offers those two first and the file can be played.
     * @param array{fileId: int, extension: string, fileName: string}|null $play The file a Play button opens, for a file
     *                                                                       named otherwise, or null for no button.
     * @param bool $managed Whether Sonarr manages the file, so it is on the episode Sonarr has it on and Choose
     *                      Episodes does not list it.
     * @param bool $namedOtherwise Whether the file's own name gives another episode title than Sonarr gives the
     *                             episode, which Compare Episodes' Named Otherwise filter lists: for a file
     *                             Sonarr manages an out-of-date name, which Rename in Sonarr puts right, and
     *                             for any other file one that is {@see $named}, and a copy named for another episode.
     * @param bool $copy Whether the row is a further copy of the episode's file, such as another version,
     *                   listed under the episode's own row with the title its file name gives and the episode's match.
     * @param string $fileName The whole file name of a copy, which its cell's tooltip holds, '' for any other row.
     */
    public function __construct(
        public int $entryId,
        public string $number,
        public string $name,
        public string $date,
        public string $orderNumber,
        public string $orderName,
        public string $orderDate,
        public EpisodeMatchState $state,
        public array $proofs,
        public ?EpisodeOrderFit $fit,
        public array $options,
        public string $chosen,
        public array $further = [],
        public bool $named = false,
        public ?array $play = null,
        public bool $managed = false,
        public bool $namedOtherwise = false,
        public bool $copy = false,
        public string $fileName = '',
    ) {}

    /**
     * The row of a further copy of this row's file: the title the copy's file name gives, as a file
     * Sonarr does not manage goes by, else this row's title, with its whole file name for the cell's
     * tooltip, the episode's match, and nothing to choose, play, or add, because an answer is the
     * episode's and the episode's own row gives it. Two good copies read alike, and a copy named for
     * another episode shows that episode's title.
     */
    public function asCopy(string $fileName, bool $namedOtherwise): self
    {
        $title = EpisodeMatchRun::titleText($fileName);

        return new self(
            $this->entryId,
            $this->number,
            $title !== '' ? $title : $this->name,
            $this->date,
            $this->orderNumber,
            $this->orderName,
            $this->orderDate,
            $this->state,
            $this->proofs,
            $this->fit,
            [],
            $this->chosen,
            $this->further,
            managed: $this->managed,
            namedOtherwise: $namedOtherwise,
            copy: true,
            fileName: $fileName,
        );
    }

    /** Whether a person may add another episode to the file's answer, which holds one already, on the episode's own row. */
    public function canAdd(): bool
    {
        return !$this->copy && $this->state === EpisodeMatchState::Person && $this->chosen !== 'none';
    }

    public function stateLabel(): string
    {
        return match ($this->state) {
            EpisodeMatchState::Sure   => 'Sure',
            EpisodeMatchState::Review => 'Review',
            EpisodeMatchState::None   => 'No Match',
            EpisodeMatchState::Person => 'Yours',
        };
    }

    public function stateTone(): BadgeTone
    {
        return match ($this->state) {
            EpisodeMatchState::Sure   => BadgeTone::Success,
            EpisodeMatchState::Review => BadgeTone::Warning,
            EpisodeMatchState::None   => BadgeTone::Danger,
            EpisodeMatchState::Person => BadgeTone::Accent,
        };
    }

    /**
     * The filter the row is under: how it fits the order, except that a review at its own number
     * is under Review, as its state says.
     */
    public function filter(): ?EpisodeOrderFit
    {
        return $this->fit === EpisodeOrderFit::Same && $this->state === EpisodeMatchState::Review ? EpisodeOrderFit::Review : $this->fit;
    }

    /** What the last column says, empty for a file at its own number. */
    public function note(): string
    {
        return $this->fit === null || $this->fit === EpisodeOrderFit::Same ? '' : $this->fit->label();
    }
}
