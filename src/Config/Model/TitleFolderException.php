<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * One folder directly under a library path whose title folders sit at a depth of their own.
 *
 * {@see \App\Config\Loading\ConfigNormalizer} validates both values before the object is
 * built. {@see TitleFolderLayout} is the one reader. See docs/LIBRARY_SCAN_CONTRACT.md "Title
 * folder exceptions".
 */
final readonly class TitleFolderException
{
    /** The deepest depth an exception may name, which matches the dialog's deepest Title Folders option. */
    public const int MAX_TITLE_DEPTH = 3;

    /** The name of each depth's option in the folder list, which the health warning names too. */
    public const array DEPTH_LABELS = [
        0 => 'This Folder',
        1 => 'Directly Under Folder',
        2 => 'One Folder Down',
        3 => 'Two Folders Down',
    ];

    /**
     * @param string $folder one folder name relative to its library path, holding no slash
     * @param int $titleDepth where the folder's titles sit, counted from the folder: 0 is the
     *        folder itself, 1 is directly under it and 2 is one folder down
     */
    public function __construct(
        public string $folder,
        public int    $titleDepth,
    ) {}

    /**
     * The config.json entry shape.
     *
     * @return array{folder: string, title_depth: int}
     */
    public function toConfigArray(): array
    {
        return ['folder' => $this->folder, 'title_depth' => $this->titleDepth];
    }
}
