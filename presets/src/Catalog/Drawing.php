<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

/**
 * The drawings the build makes of a preset, each an HTML file of its own.
 */
enum Drawing: string
{
    /** The table with every file of the preview's library. */
    case Table = 'table';

    /** The first rows alone, for the list of presets. */
    case Card = 'card';

    /** What each style of a style preset marks. */
    case Marks = 'marks';

    /** The file a drawing is kept in, under the tree's preview folder. */
    public function fileName(string $id): string
    {
        return $id . '-' . $this->value . '.html';
    }
}
