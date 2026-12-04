<?php

declare(strict_types=1);

namespace App\Library\TitleTags\TagSets;

/**
 * One Auto Tagging rule of a tag set. It names its tags by their keys in the set, and it has no
 * switch, because every rule of a set arrives off. Its file extensions name the files it looks at,
 * and a set written before rules had them leaves them empty, so its rules look at every file.
 */
final readonly class TagSetRule
{
    /**
     * @param list<string> $tags the keys of the set's tags the rule gives
     * @param list<array<string, mixed>> $conditions in the stored shape of a rule's conditions
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $tags,
        public string $assignmentMode,
        public string $fileMatchMode,
        public array $conditions,
        public string $fileExtensions = '',
    ) {}

    /** @return array{name: string, description: string, tags: list<string>, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} */
    public function toArray(): array
    {
        return [
            'name'            => $this->name,
            'description'     => $this->description,
            'tags'            => $this->tags,
            'assignment_mode' => $this->assignmentMode,
            'file_match_mode' => $this->fileMatchMode,
            'file_extensions' => $this->fileExtensions,
            'conditions'      => $this->conditions,
        ];
    }
}
