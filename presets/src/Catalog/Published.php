<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

use PresetSite\Releases\ReleaseResult;
use PresetSite\Submissions\License;

/**
 * What a page says of a preset a person made, beside what it says of any.
 */
final readonly class Published
{
    /**
     * @param string                                      $login     The author's GitHub login, or empty when the account is gone.
     * @param int                                         $number    The version that is public.
     * @param string                                      $drawnWith The release that drew the preview.
     * @param ReleaseResult|null                          $result    How the release the site shows takes it, when an earlier one took it.
     * @param list<string>                                $notes     What that release leaves out of it, or why it refuses it.
     * @param list<array{number: int, approvedAt: string}> $versions  Every approved version, the newest first.
     * @param string                                      $updated   When its public version was approved, where it is read.
     */
    public function __construct(
        public string $login,
        public License $license,
        public int $number,
        public string $drawnWith = '',
        public ?ReleaseResult $result = null,
        public array $notes = [],
        public array $versions = [],
        public string $updated = '',
    ) {}

    /** The author as the list names them, with where the name is from, because anyone can choose one that reads as the project's. */
    public function author(): string
    {
        return GivenFile::author($this->login);
    }
}
