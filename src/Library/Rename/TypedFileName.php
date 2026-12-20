<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Files\FileTypeService;
use App\Library\Extensions\ExtensionGroups;

/**
 * Gives a file name that a person typed in the List mode of Bulk Rename the extension the file has.
 *
 * The text after the last dot of a typed file name is an extension only where Tabularr knows it as one or the
 * file itself has it, so "Show S01E01.mp4" loses it and "Mr. Robot" and "Version 2.0" stay whole. The
 * preview in `bulk-rename.js` follows the same rule with the list that {@see extensions()} answers.
 */
final readonly class TypedFileName
{
    public function __construct(private ExtensionGroups $extensionGroups) {}

    /** @return list<string> Every extension Tabularr knows and every one a person added to a group, lowercase and without the dot. */
    public function extensions(): array
    {
        return array_values(array_unique([...FileTypeService::knownExtensions(), ...array_merge(...array_values($this->extensionGroups->getMergedGroups()))]));
    }

    public function withExtensionOf(string $typed, string $original): string
    {
        $extension = self::extensionOf($original);
        $typedExtension = self::extensionOf($typed);
        $isExtension = $typedExtension !== ''
            && in_array(strtolower(substr($typedExtension, 1)), [strtolower(substr($extension, 1)), ...$this->extensions()], true);

        return ($isExtension ? substr($typed, 0, -strlen($typedExtension)) : $typed) . $extension;
    }

    /** The text from the last dot on, or '' where the only dot is the first character. */
    private static function extensionOf(string $name): string
    {
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? '' : substr($name, $dot);
    }
}
