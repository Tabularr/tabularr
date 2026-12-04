<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Core\Database\MainConnection;
use App\Core\Database\SqliteConnection;

/**
 * The invented library a preset is drawn over, as an open database of the app's schema.
 *
 * The preview reads it and writes nothing, so one library draws any number of presets.
 */
final readonly class PreviewLibrary implements MainConnection
{
    public function __construct(private SqliteConnection $db) {}

    public function getDb(): SqliteConnection
    {
        return $this->db;
    }
}
