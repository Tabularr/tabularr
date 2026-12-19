<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Core\Utils\NameMark;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Why a parser refuses a recipe, in the words of the Tracks Preset Builder.
 *
 * A parser names the value by its path, as `text.names.template`. A person reads the control
 * that path belongs to and what to do about it, and the path stays in the cause, which the log
 * shows.
 */
final class TrackRecipeRefusal
{
    /** @var array<string, string> The label of each track type. */
    public const array KINDS = ['audio' => 'Audio', 'text' => 'Subtitles', 'video' => 'Video'];

    /** @var array<string, string> The label of each setting. */
    public const array SETTINGS = [
        'keep' => 'Tracks to Keep', 'order' => 'Order', 'default' => 'Default Track', 'forced' => 'Forced Flag',
        'sdh' => 'SDH Flag', 'missing_language' => 'Missing Languages', 'names' => 'Track Names',
    ];

    /** @var array<string, string> The label of each field a condition of a custom rule tests. */
    public const array RULE_FIELDS = [
        'language' => 'Language', 'title' => 'Title', 'format' => 'Format', 'channels' => 'Channels',
        'default' => 'Default Flag', 'forced' => 'Forced Flag', 'commentary' => 'Commentary Flag',
        'file_original_language' => 'Original Language',
    ];

    private const string UNREADABLE = 'holds a value this version cannot read. Set it again in the ' . NameMark::OPEN . 'Tracks Preset Builder' . NameMark::CLOSE . '.';

    /** The leading path of a parser's message, as `audio.order.rules[0].by`. */
    private const string PATH = '/^[a-z_]+(?:\[\d+\]|\.[a-z_]+)*/';

    private function __construct() {}

    /**
     * The failure for a message that starts with the path it refuses.
     *
     * @param string $say what the control lacks and what to do, after the control's name
     * @param class-string $source the parser, whose log category it takes
     * @return Result<never>
     */
    public static function of(string $technical, string $say, string $source): Result
    {
        $category = LogCategory::forClass($source);
        $path = preg_match(self::PATH, $technical, $match) === 1 ? $match[0] : '';

        return Result::invalidArgumentFailure(self::place($path) . ' ' . ($say !== '' ? $say : self::UNREADABLE), LogLevel::Notice)
            ->withCause(Result::invalidArgumentFailure($technical, LogLevel::Notice)->withCategory($category))
            ->withCategory($category);
    }

    /** The control a path belongs to, as the builder names it. */
    public static function place(string $path): string
    {
        if (preg_match('/^custom_rules(?:\[(\d+)\](?:\.(match|edits))?)?/', $path, $rule) === 1) {
            $number = isset($rule[1]) ? 'custom rule ' . ((int) $rule[1] + 1) : '';

            return match ($rule[2] ?? '') {
                'match' => 'A condition of ' . $number,
                'edits' => 'An action of ' . $number,
                default => $number === '' ? 'Custom Rules' : ucfirst($number),
            };
        }
        $parts = explode('.', $path);
        $kind = self::KINDS[$parts[0]] ?? null;
        if ($kind === null) {
            return 'This preset';
        }
        $setting = self::SETTINGS[$parts[1] ?? ''] ?? null;
        if ($setting === null) {
            return $kind;
        }
        $of = "$setting under $kind";
        if (preg_match('/\.(rules|exceptions)\[(\d+)\]/', $path, $item) === 1) {
            return ($item[1] === 'rules' ? 'Sort rule ' : 'Exception ') . ((int) $item[2] + 1) . ' of ' . $of;
        }

        return $of;
    }
}
