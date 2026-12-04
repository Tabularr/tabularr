<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * One change of the shape that a column, filter, or style preset's config has.
 *
 * The migration step that stores the new shape, every import of a preset file, and the preset
 * website call the same class, so an old file reads as a stored preset of its age does. The class
 * lives in `PresetShapes/` beside the steps, is listed in {@see PresetShapes}, and never changes
 * once a release has carried it.
 */
interface PresetShapeChange
{
    /** The kind of preset it changes: `column`, `filter`, or `style`. */
    public function kind(): string;

    /** The version of the shape it makes. It reads the version below. */
    public function version(): int;

    /**
     * The config in the new shape. It reads nothing but its argument, which can be a stranger's
     * file and hold anything. A config already in the new shape comes back as it is, because a
     * step that was cut off after its write runs again.
     *
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    public function convert(array $config): array;
}
