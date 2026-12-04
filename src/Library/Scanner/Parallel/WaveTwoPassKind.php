<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

/**
 * Which of wave 2's passes a {@see WaveTwoPass} is. A media manager's wave 2 lane makes the
 * scoped sync, and a media server's lane makes the music pass, the growth pass, or both, in that
 * order. See docs/LIBRARY_SCAN_CONTRACT.md "Wave 2 reads its sources side by side".
 */
enum WaveTwoPassKind: string
{
    /** A media manager's sync of its held albums and the titles media info added. */
    case ManagerScoped = 'manager';

    /** A media server's walk of the music sections wave 1 held back. */
    case ServerMusic = 'music';

    /** A media server's pass over the titles read during the scan, with its owed reads and its change feed's titles. */
    case ServerGrowth = 'growth';
}
