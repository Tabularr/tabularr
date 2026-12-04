<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/** What saving the Metadata Choices dialog as it stands would change. */
final readonly class MetadataChoicesChanges
{
    /**
     * @param list<string> $lines Sentences, as markup with every value escaped.
     * @param list<string> $warnings Sentences to heed, as text.
     * @param array<string, string> $fieldLines The line under each field, as markup, by part.
     */
    public function __construct(
        public array $lines,
        public array $warnings = [],
        public array $fieldLines = [],
    ) {}
}
