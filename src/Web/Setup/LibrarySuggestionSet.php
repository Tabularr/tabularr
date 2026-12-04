<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Model\Library;

/**
 * What the Libraries step shows: the configured libraries, the suggested ones, and a sentence
 * for each connection that sent no folders.
 */
final readonly class LibrarySuggestionSet
{
    /**
     * @param list<Library> $configured
     * @param list<SuggestedLibrary> $suggested
     * @param list<string> $notes
     * @param int $asked how many connections were asked for their folders
     * @param list<string> $answered the names of the kinds of app that answered, such as Plex and Sonarr
     * @param string $groupedBy the media server whose libraries lead, or '' when none answered
     * @param bool $reportedFolders whether any app that answered named a folder
     */
    public function __construct(
        public array  $configured,
        public array  $suggested,
        public array  $notes,
        public int    $asked,
        public array  $answered = [],
        public string $groupedBy = '',
        public bool   $reportedFolders = false,
    ) {}
}
