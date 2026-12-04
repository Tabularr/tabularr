<?php

declare(strict_types=1);

namespace Tests\Support\Config;

/** A kind enum with spellings `MediaKind` lacks, for proving the kind rule reads its methods. */
enum FakeMediaKind: string
{
    case Audiobook = 'audiobook';

    /** A spelling a method adds, which the rule covers without an edit. */
    public function unitName(): string
    {
        return 'chapter';
    }

    /** Not a spelling: a method with a parameter. */
    public function labelFor(int $count): string
    {
        return $count === 1 ? 'book' : 'books';
    }
}
