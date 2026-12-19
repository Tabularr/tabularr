<?php

declare(strict_types=1);

namespace App\Backup;

/**
 * One file Tabularr set aside under a `.set-aside-` name, as Settings > Backups lists it.
 */
final readonly class SetAsideFile
{
    /**
     * @param string $name The file's name in its folder, such as `tabularr.db.set-aside-20261219-000021`.
     * @param string $base The name of the file it was, such as `tabularr.db`.
     * @param string $setAsideAt When it was set aside, in UTC as `Y-m-d H:i:s`, from the date in its name.
     * @param int $bytes Its size with its `-wal`, `-shm`, and `-journal` files.
     */
    public function __construct(
        public SetAsideFolder $folder,
        public string $name,
        public string $base,
        public string $setAsideAt,
        public int $bytes,
    ) {}

    /** What the file was, as the words a person reads. */
    public function description(): string
    {
        return match ($this->base) {
            'tabularr.db' => 'the library database',
            'runtime.db'  => 'the runtime database',
            'config.json' => 'the settings file',
            default       => 'a file',
        };
    }
}
