<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Core\Utils\CountFormatter;
use App\Web\Presenters\OptionName;

/**
 * What the first scan covers, as the First Scan step shows it: the libraries whose first scan
 * has not finished, their folders, and the files the media servers count in them. With no
 * media server to ask, the files are counted in the folders, as the Libraries step counts them.
 *
 * It names no time. A first scan runs on a computer that has scanned nothing yet, and the
 * scan's cost model holds another install's disks and worker count.
 */
final readonly class FirstScanEstimate
{
    /**
     * @param list<string> $sources the media servers that counted, by connection name, in the order asked
     * @param list<string> $asked every media server asked, by connection name, in the order asked
     * @param bool $anyLibrary whether a library exists at all
     * @param bool $readable whether the new libraries could be read
     * @param bool $countedOnDisk whether the files were counted in the folders, because no media server was asked
     * @param bool $countComplete whether every count finished before its time limit
     */
    public function __construct(
        public int   $libraries,
        public int   $folders,
        public int   $countedFolders,
        public int   $files,
        public array  $sources,
        public array  $asked = [],
        public bool  $anyLibrary = true,
        public bool  $readable = true,
        public bool  $countedOnDisk = false,
        public bool  $countComplete = true,
    ) {}

    /** What the step says in place of its figures, as plain words, or '' when it has some. */
    public function emptyLine(): string
    {
        return OptionName::plain($this->emptyLineHtml());
    }

    /** What the step says in place of its figures, with the step it names marked, or '' when it has some. */
    public function emptyLineHtml(): string
    {
        return match (true) {
            $this->libraries > 0 => '',
            !$this->readable => 'The libraries could not be read. Open this step again.',
            !$this->anyLibrary => 'No library exists yet. Add one in the ' . OptionName::html('Libraries') . ' step, and its first scan starts here.',
            default => 'Every library has had its first scan. Later scans read only what changed.',
        };
    }

    /** The caption under the library count, such as "5 folders". */
    public function foldersCaption(): string
    {
        return CountFormatter::withNoun($this->folders, 'folder', 'folders');
    }

    /** The file count as the Files tile shows it, such as "about 9,300", or "Not counted". */
    public function filesValue(): string
    {
        if ($this->countedFolders === 0) {
            return 'Not counted';
        }
        if (!$this->countComplete) {
            return 'more than ' . CountFormatter::format($this->files);
        }

        return $this->files < 1000 ? CountFormatter::format($this->files) : 'about ' . CountFormatter::format(self::twoFigures($this->files));
    }

    /**
     * Who counted the files, or how many folders were not counted. A caption holds one line, so a
     * partial count names only what it left out.
     */
    public function filesCaption(): string
    {
        $missed = $this->folders - $this->countedFolders;

        return match (true) {
            $this->countedFolders === 0 => $this->countedOnDisk ? 'The folders could not be counted' : 'No media server counted them',
            $this->countedOnDisk && $missed === 0 => 'Counted in the folders',
            $missed > 0 => CountFormatter::withNoun($missed, 'folder', 'folders') . ' not counted',
            default => 'Counted by ' . SetupChecklist::listPhrase($this->sources),
        };
    }

    /** Which media servers were asked, and whose totals the counts are. */
    public function askedLine(): string
    {
        $asked = SetupChecklist::listPhrase($this->asked) . (count($this->asked) === 1 ? ' was asked' : ' were asked');
        $counts = 'he counts are the library totals of ' . SetupChecklist::listPhrase($this->sources);

        return match (true) {
            $this->sources === [] => $asked . ' and sent no total for these folders',
            $this->sources === $this->asked => 'T' . $counts,
            default => $asked . ', and t' . $counts,
        } . '. No folder was opened.';
    }

    /** A count of at least 1,000 rounded to two significant figures, as 9,312 reads 9,300. */
    private static function twoFigures(int $count): int
    {
        $scale = 10 ** max(0, (int) floor(log10($count)) - 1);

        return (int) (round($count / $scale) * $scale);
    }
}
