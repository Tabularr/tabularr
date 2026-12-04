<?php

declare(strict_types=1);

namespace PresetSite\Catalog;

use PresetSite\Submissions\License;
use stdClass;

/**
 * A preset's file as Copy and Download give it: with its author and its license in it, which an app keeps.
 *
 * They are added when the file is given and are stored in none, so the name follows the account. Tabularr's
 * own presets carry Tabularr.
 */
final class GivenFile
{
    /** Who made the presets that come with the app, and the license they have. */
    public const string OWN_AUTHOR = 'Tabularr';
    public const string OWN_LICENSE = 'AGPL-3.0-or-later';

    /** The author of a preset whose account is gone. */
    public const string FORMER = 'a former user';

    /** The key of the file that says where it comes from, in the shape the app reads. */
    public const string KEY = 'source';

    private function __construct() {}

    /** An author as lists and files name them, with where the name is from, because anyone can choose one that reads as the project's. */
    public static function author(string $login): string
    {
        return $login === '' ? self::FORMER : $login . ' on GitHub';
    }

    /** The file of a preset's public version. */
    public static function of(Preset $preset): string
    {
        $published = $preset->published;

        return $published === null
            ? self::with($preset->json, $preset->id, self::OWN_AUTHOR, self::OWN_LICENSE, 1)
            : self::version($preset->json, $preset->id, $published->login, $published->license, $published->number);
    }

    /** The file of one version of a preset that a person made. */
    public static function version(string $json, string $id, string $login, License $license, int $number): string
    {
        return self::with($json, $id, self::author($login), $license->label(), $number);
    }

    private static function with(string $json, string $id, string $author, string $license, int $number): string
    {
        $file = json_decode($json);
        if (!$file instanceof stdClass) {
            return $json;
        }
        $file->{self::KEY} = ['id' => $id, 'author' => $author, 'license' => $license, 'number' => $number, 'changed' => false];

        return json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }
}
