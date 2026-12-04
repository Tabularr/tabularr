<?php

declare(strict_types=1);

namespace App\MetadataProvider\Models;

/**
 * What a scan's metadata provider phase covers, from the narrowest pass to the widest.
 *
 * | Case | Scope | Fetches |
 * |---|---|---|
 * | `Owed` | The owed list | A title of it whose stored answer is not current, which saving a library path's choices runs |
 * | `Changed` | The scan's changed titles and the owed list | A title with no row, a failed last fetch, a moved id, or a row asked in another order, language, or country |
 * | `Missing` | Every title in scope and the owed list | The same, which Scan & Update runs |
 * | `Every` | Every title in scope and the owed list | Every title in scope, which Get Latest from a provider runs, and Deep Scan & Update runs as a recheck that writes only what differs |
 * | `Refresh` | The titles the provider's change feed names or that were asked in another language or country, and the owed list | Every title of its scope |
 *
 * Every pass but `Owed` and `Refresh` also searches by name for titles no source names an id for,
 * because the scan that finds a title fills it in. `Refresh` reads the feed's titles, which hold ids,
 * and `Owed` asks for nothing but what it was given.
 */
enum MetadataProviderPassKind: string
{
    case Owed = 'owed';
    case Changed = 'changed';
    case Missing = 'missing';
    case Every = 'every';
    case Refresh = 'refresh';

    /** Whether the pass searches by name for titles no source names an id for. */
    public function searches(): bool
    {
        return $this !== self::Owed && $this !== self::Refresh;
    }

    /**
     * Whether a scan whose enrichment runs in lanes runs this pass as a lane beside its sources.
     * The searching passes do. `Refresh` reads the change feed and `Owed` the owed list alone, so
     * neither reads what the scan's sources write.
     */
    public function runsAsLane(): bool
    {
        return $this->searches();
    }

    /** Whether this pass does all `$other` does, so a scan running it covers one running `$other`. */
    public function covers(self $other): bool
    {
        return $this === $other
            || $other === self::Owed
            || $this === self::Every
            || ($this === self::Missing && $other === self::Changed);
    }
}
