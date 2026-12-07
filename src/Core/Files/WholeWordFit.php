<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * What {@see WholeWordShortener} made of one name: the name that fits, or none, with the
 * counts a report needs to say what was kept and, for a name that cannot fit, how much
 * shorter its folders would have to be.
 *
 * Lengths are UTF-16 units of the client path, which is what Windows counts, and the reserve
 * is the room kept for the longest sidecar suffix beyond the name's own extension, such as
 * the `.en.forced` of `.en.forced.srt`.
 */
final readonly class WholeWordFit
{
    /**
     * @param string|null $fittedName the name that fits, the current name when it already
     *        fits, or null when no cut the rules allow fits
     * @param bool $neverCut the name is never cut, because it is a sidecar that must keep
     *        pairing with its video or it is not UTF-8 text
     * @param int $titleCharacters the characters of the title, a character being what a reader
     *        sees as one
     * @param int $titleCharactersKept the characters the title keeps in the fitted name, without
     *        the three dots of a cut, or at its fewest when nothing fits
     * @param int $fewestPathUnits the client path of the name with each title the rules let
     *        be cut at its fewest characters
     * @param int $fewestNameLength that name with the room for its longest sidecar, in the
     *        unit `$unit` names
     * @param bool $titleInCharacters the title has no word ends, so it is cut after a character
     * @param bool $fewestWouldNotBeShorter the title is longer than its floor, but a cut to the
     *        fewest would not make the name shorter, so it keeps every word
     * @param NameLengthUnit $unit the unit the folder the name is written to counts a name in
     * @param string $currentShowTitle the show's title in the current name, or '' when it has none
     * @param string $showTitle the show's title in the fitted name, or at its fewest when nothing
     *        fits, or '' when the name has none
     * @param bool $showTitleMatchesSeries the fitted name has the show's title every episode of
     *        its folder gets, which the rules carried, in place of its own longer one
     */
    public function __construct(
        public string $currentName,
        public ?string $fittedName,
        public bool $neverCut,
        public bool $notUtf8,
        public FileNameTitleKind $titleKind,
        public int $titleCharacters,
        public int $titleCharactersKept,
        public int $showCharacters,
        public int $showCharactersKept,
        public int $pathLimit,
        public int $reserveUnits,
        public string $reserveSuffix,
        public int $folderUnits,
        public int $pathUnits,
        public int $fittedPathUnits,
        public int $fewestPathUnits,
        public int $fewestNameLength,
        public bool $titleInCharacters = false,
        public bool $showInCharacters = false,
        public bool $fewestWouldNotBeShorter = false,
        public NameLengthUnit $unit = NameLengthUnit::Bytes,
        public string $currentShowTitle = '',
        public string $showTitle = '',
        public bool $showTitleMatchesSeries = false,
    ) {}

    public function fits(): bool
    {
        return $this->fittedName !== null;
    }

    /** Whether the fitted name differs from the current one. */
    public function shortened(): bool
    {
        return $this->fittedName !== null && $this->fittedName !== $this->currentName;
    }

    /** The longest client path the name may have, with room kept for its longest sidecar. */
    public function allowedPathUnits(): int
    {
        return $this->pathLimit - $this->reserveUnits;
    }

    /** How many characters the folders must lose for the current name to fit whole. */
    public function lossForWholeName(): int
    {
        return $this->pathUnits - $this->allowedPathUnits();
    }

    /** How many characters the folders must lose for the name at its fewest characters to fit. */
    public function lossAtFloors(): int
    {
        return $this->fewestPathUnits - $this->allowedPathUnits();
    }

    /** Whether the name at its fewest characters is still longer than a file name can hold, which no folder fixes. */
    public function pastNameLimit(): bool
    {
        return $this->fewestNameLength > FittedFileName::MAX_LENGTH;
    }

    /** Whether the rules let the title lose any word, which a title no longer than its floor never does. */
    public function titleCanBeCut(): bool
    {
        return !$this->neverCut && $this->titleCharactersKept < $this->titleCharacters;
    }

    /** Whether the show's title loses any word in the fitted name, or at its fewest when nothing fits. */
    public function showTitleCut(): bool
    {
        return $this->showCharactersKept < $this->showCharacters;
    }
}
