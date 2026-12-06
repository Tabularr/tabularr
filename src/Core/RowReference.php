<?php

declare(strict_types=1);

namespace App\Core;

/**
 * What the row ids of a field are ids of.
 *
 * A row id is local to one installation. A task option that holds one declares its kind under
 * {@see KEY}, and a settings file or a preset file then carries what the ids name. See
 * docs/SETTINGS.md "What a file names".
 */
#[ScriptTaskApi('An option that holds row IDs names their kind with it.')]
enum RowReference: string
{
    case Library = 'library';
    case Connection = 'connection';
    case RenamePreset = 'rename_preset';
    /** A folder of a library, a `library_paths` row, which a Library Folder condition names. */
    case LibraryFolder = 'library_folder';

    /** A row only this installation has, such as a file or a finished run. It never travels. */
    case Record = 'record';

    /** The key of an option's declaration that holds the kind. */
    public const string KEY = 'reference';

    /** What a person calls one of these. */
    public function noun(): string
    {
        return match ($this) {
            self::RenamePreset  => 'rename preset',
            self::LibraryFolder => 'library folder',
            default             => $this->value,
        };
    }

    /** What a field shows for a row that is gone. */
    public function goneLabel(): string
    {
        return match ($this) {
            self::Library      => 'Removed Library',
            self::Connection   => 'Removed Connection',
            self::RenamePreset => 'Removed Rename Preset',
            self::LibraryFolder => 'Removed Folder',
            self::Record       => 'Removed Record',
        };
    }

    /**
     * The kind an option declares, or null for one that holds no row ids. An option that suggests
     * the libraries or the connections holds their ids.
     *
     * @param array<mixed> $field
     */
    public static function ofField(array $field): ?self
    {
        $declared = $field[self::KEY] ?? null;
        if ($declared instanceof self) {
            return $declared;
        }

        $suggested = $field['suggest'] ?? null;

        return $suggested instanceof ValueCatalog && $suggested->holdsRowIds() ? self::tryFrom($suggested->value) : null;
    }
}
