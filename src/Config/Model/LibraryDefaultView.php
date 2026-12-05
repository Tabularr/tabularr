<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * The view the Media page switches to when a person picks a library, the Default View of the
 * Add Library and Edit Library dialogs. config.json stores it as the library's `default_view`.
 *
 * Last Used names no view, so the page shows the person's own view. Each other case is a view
 * of the Media page, the keys of `App\MediaTable\Presets\MediaControlRegistry::VIEWS`, which a
 * test keeps in step.
 */
enum LibraryDefaultView: string
{
    case LastUsed = 'last_used';
    case Flat = 'flat';
    case Folder = 'folder';
    case Tree = 'tree';
    case Posters = 'posters';

    /** The option's name in the dialog. */
    public function label(): string
    {
        return match ($this) {
            self::LastUsed => 'Last Used',
            self::Flat     => 'Flat',
            self::Folder   => 'Folder',
            self::Tree     => 'Tree',
            self::Posters  => 'Posters',
        };
    }

    /** The view of the Media page this names, or null for Last Used, which names none. */
    public function view(): ?string
    {
        return $this === self::LastUsed ? null : $this->value;
    }

    /**
     * The view a library of one media type reads best in. A movie library holds one file in
     * each folder, so Folder view only adds a row for each title and Flat suits it, while a TV
     * library reads best in Folder view. Any other type follows the person's own view.
     */
    public static function forMediaKind(?MediaKind $kind): self
    {
        return match ($kind) {
            MediaKind::Movie  => self::Flat,
            MediaKind::Series => self::Folder,
            default           => self::LastUsed,
        };
    }

    /** The value config.json holds, where a missing or unknown one reads as Last Used. */
    public static function fromConfig(mixed $value): self
    {
        return is_string($value) ? self::tryFrom(strtolower(trim($value))) ?? self::LastUsed : self::LastUsed;
    }
}
