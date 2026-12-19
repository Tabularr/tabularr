<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\SettingsPath;

/**
 * The one gate that every change Tabularr makes to the bytes of an NFO file passes, which the setting
 * Allow Tabularr to Write NFO Files opens and closes. See docs/NFO_FILES.md "The write switch".
 *
 * {@see FileTransfer} asks it before it writes, fills, replaces, or deletes a file whose name ends in
 * `.nfo`, and {@see \App\Nfo\Writing\NfoDisk} asks it before it copies the old file to the trash, so a
 * feature added later that writes an NFO file is stopped by the same switch without knowing of it. A
 * move, a rename, or a copy that carries an NFO file along keeps its bytes, so it passes while the
 * switch is off, but one that would overwrite another NFO file does not. `NfoWriteGateGuardTest`
 * fails when code under `src/` changes such a file another way.
 *
 * It reads the setting through the Config each caller already holds, so asking it builds nothing.
 */
final class NfoWriteGate
{
    /** The setting, on by default so nothing changes for a person who uses Write NFO Files. */
    public const string SETTING = 'library.allow_nfo_writing';

    /** The setting's name, as the Settings page shows it. */
    public const string NAME = 'Allow Tabularr to Write NFO Files';

    /** The id of the section of the Scanning settings page that holds the setting. */
    public const string SECTION = 'nfo-writing';

    /** The section's title. */
    public const string SECTION_TITLE = 'NFO Files';

    /** Why a change was refused, which ends every refusal so a person knows where to turn the switch on. */
    public const string BECAUSE = 'because ' . NameMark::OPEN . self::NAME . NameMark::CLOSE . ' is off in the ' . NameMark::OPEN . self::SECTION_TITLE . NameMark::CLOSE . ' section of the ' . NameMark::OPEN . SettingsPath::Scanning->value . NameMark::CLOSE . ' page';

    public static function isOpen(Config $config): bool
    {
        return $config->settingBool(self::SETTING);
    }

    /**
     * Whether the path names an NFO file, by its name in any case. Windows drops the dots and spaces
     * at the end of a name and writes `movie.nfo:stream` into `movie.nfo` itself, so both count.
     */
    public static function names(string $path): bool
    {
        $name = PathNormalizer::baseName(rtrim($path, '/\\'));
        $stream = strpos($name, ':');
        if ($stream !== false) {
            $name = substr($name, 0, $stream);
        }

        return str_ends_with(strtolower(rtrim($name, '. ')), '.nfo');
    }

    /**
     * Whether a change at the path reaches an NFO file: the path names one, or it is a link whose
     * target does, because a write through the link changes the target's bytes.
     */
    public static function reaches(string $path): bool
    {
        if (self::names($path)) {
            return true;
        }
        $native = WindowsLongPath::forPhp($path);
        if (!is_link($native)) {
            return false;
        }
        $target = realpath($native);

        return $target !== false && self::names($target);
    }

    /**
     * The refusal of a change to the bytes of the file at the path while the switch is off, or null
     * when the change may go ahead, because the switch is on or the path reaches no NFO file.
     *
     * @return Result<never>|null
     */
    public static function refusal(Config $config, string $path): ?Result
    {
        if (!self::reaches($path) || self::isOpen($config)) {
            return null;
        }

        return Result::invalidArgumentFailure(self::fileRefusal($path), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** The sentence that refuses a change to the NFO file at the path. */
    public static function fileRefusal(string $path): string
    {
        return 'Tabularr did not change the NFO file, ' . self::BECAUSE . ".\n" . $path;
    }

    /** The sentence that refuses a run of the task with this label. */
    public static function taskRefusal(string $label): string
    {
        return NameMark::of($label) . ' cannot run, ' . self::BECAUSE . '.';
    }
}
