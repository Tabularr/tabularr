<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

/**
 * One change a service reported, with the paths it names as the service spells them.
 *
 * `$present` holds the files or folders the change left on disk, such as an imported or
 * renamed file, and `$gone` the ones it took away, such as a deleted file or a rename's old
 * name. A change naming neither, such as a grab, moves the cursor and reads nothing.
 *
 * `$titleItemId` is the server's id of the title the change belongs to, a movie's own id or an
 * episode's series id, when the service gives one. A scan reads a title whose stored id the
 * server no longer holds by that id, so a movie whose file was replaced needs no search by name.
 */
final readonly class ConnectionChange
{
    /**
     * @param string $key what tells this change from every other, so a repeat inside the overlap counts once
     * @param int|null $stamp Unix seconds in the service's clock, or null when the service gives none
     * @param list<string> $present
     * @param list<string> $gone
     */
    public function __construct(
        public string $key,
        public ?int $stamp,
        public array $present = [],
        public array $gone = [],
        public ?string $titleItemId = null,
    ) {}
}
