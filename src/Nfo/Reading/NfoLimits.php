<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * The bounds that keep one NFO file's cost finite, because the files come from downloads.
 *
 * The reader takes one pass over at most {@see FILE_BYTES}, so its time is bounded by the bytes
 * and its memory by the bytes and {@see ELEMENTS}. A file past a limit is refused whole, and a
 * list or a value past its own limit is cut short or left out.
 */
final class NfoLimits
{
    public const int FILE_BYTES = 1_048_576;

    /** Tags in one file, kept and skipped. A show with 500 actors and their images holds 2,500. */
    public const int ELEMENTS = 20_000;

    public const int DEPTH = 16;

    /** Episodes in one file. */
    public const int BLOCKS = 100;

    /** Attributes of one tag. */
    public const int ATTRIBUTES = 32;

    /** Characters of a plot, above which it is left out. */
    public const int LONG_TEXT = 16_384;

    /** Characters of any other value, above which it is left out. */
    public const int SHORT_TEXT = 512;

    /** Entries kept of one list, such as the genres. */
    public const int LIST_ENTRIES = 100;

    /** People kept of one kind. */
    public const int PEOPLE = 500;

    /** Distinct tag names counted as skipped in one file. */
    public const int SKIPPED_NAMES = 64;

    /** Characters kept of a skipped tag's name. */
    public const int NAME = 64;
}
