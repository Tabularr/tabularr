<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * A parsed filename template.
 *
 * Parsing is done once so skip checks and rendering share the same token list.
 */
final readonly class FilenameTemplate
{
    /**
     * @param list<FilenameTemplatePart> $parts
     */
    private function __construct(
        public string $source,
        public array $parts,
    ) {}

    public static function parse(string $source): self
    {
        return new self($source, FilenameTemplateEngine::parseParts($source));
    }

    /**
     * The library fields the template's `{group.field}` tokens name, once each in the order they
     * first appear, which are the only catalog fields a rename by it reads.
     *
     * @return list<string>
     */
    public function fieldKeys(): array
    {
        $keys = [];
        foreach ($this->parts as $part) {
            if ($part->kind === 'field') {
                $keys[$part->group . '.' . $part->field] = true;
            }
        }

        return array_keys($keys);
    }
}
