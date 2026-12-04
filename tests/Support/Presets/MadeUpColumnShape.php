<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use App\Core\Database\Migration\PresetShapeChange;

/** A change of shape no release has: version 1 named a column under `made_up`, and version 2 under `key`. */
final class MadeUpColumnShape implements PresetShapeChange
{
    public function kind(): string
    {
        return 'column';
    }

    public function version(): int
    {
        return 2;
    }

    public function convert(array $config): array
    {
        return array_map(static function (mixed $column): mixed {
            if (!is_array($column) || !array_key_exists('made_up', $column)) {
                return $column;
            }
            $column = ['key' => $column['made_up']] + $column;
            unset($column['made_up']);

            return $column;
        }, $config);
    }
}
