<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Naming;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * What Label changes on one subtitle: its language, its role, its four independent flags,
 * an embedded track's title, where an external file takes its name from, and what a taken
 * name does.
 *
 * `language` is a two-letter code in lower case, or empty to keep the language. `title` is
 * null to keep the title. Step 2 sends one change per subtitle, because a row's controls
 * set that row and the bulk bar sets the selected rows.
 *
 * ```jsonc
 * { "language": "en", "role": "forced", "sdh": "on", "ad": "keep", "commentary": "keep",
 *   "original": "keep", "title": null, "file_name": "video", "on_conflict": "skip" }
 * ```
 */
final readonly class SubtitleNameChange
{
    private const array KEYS = ['language', 'role', 'sdh', 'ad', 'commentary', 'original', 'title', 'file_name', 'on_conflict'];

    /** The flag keys, in the order the row shows them. */
    public const array FLAGS = ['sdh', 'ad', 'commentary', 'original'];

    public function __construct(
        public string                 $language = '',
        public SubtitleRoleChoice     $role = SubtitleRoleChoice::Keep,
        public SubtitleFlagChoice     $sdh = SubtitleFlagChoice::Keep,
        public SubtitleFlagChoice     $ad = SubtitleFlagChoice::Keep,
        public SubtitleFlagChoice     $commentary = SubtitleFlagChoice::Keep,
        public SubtitleFlagChoice     $original = SubtitleFlagChoice::Keep,
        public ?string                $title = null,
        public SubtitleFileNameChoice $fileName = SubtitleFileNameChoice::MatchVideo,
        public SubtitleNameConflict   $onConflict = SubtitleNameConflict::Skip,
    ) {}

    /**
     * @param array<array-key, mixed> $raw
     * @return Result<SubtitleNameChange>
     */
    public static function fromArray(array $raw): Result
    {
        foreach (array_keys($raw) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                return self::refuse('The name change has an unknown value: ' . $key . '.');
            }
        }

        $language = strtolower(trim(Cast::toString($raw['language'] ?? '')));
        if ($language !== '' && preg_match('/^[a-z]{2}$/', $language) !== 1) {
            return self::refuse('The language must be a two-letter code.');
        }
        $title = ($raw['title'] ?? null) === null ? null : trim(Cast::toString($raw['title']));
        $role = SubtitleRoleChoice::tryFrom(Cast::toString($raw['role'] ?? SubtitleRoleChoice::Keep->value));
        $flags = [];
        foreach (self::FLAGS as $flag) {
            $flags[$flag] = SubtitleFlagChoice::tryFrom(Cast::toString($raw[$flag] ?? SubtitleFlagChoice::Keep->value));
        }
        $fileName = SubtitleFileNameChoice::tryFrom(Cast::toString($raw['file_name'] ?? SubtitleFileNameChoice::MatchVideo->value));
        $conflict = SubtitleNameConflict::tryFrom(Cast::toString($raw['on_conflict'] ?? SubtitleNameConflict::Skip->value));
        if ($role === null || in_array(null, $flags, true) || $fileName === null || $conflict === null) {
            return self::refuse('The name change has a value it does not know.');
        }

        return Result::successWithObject(
            new self($language, $role, $flags['sdh'], $flags['ad'], $flags['commentary'], $flags['original'], $title, $fileName, $conflict),
            'Name change parsed.',
            LogLevel::Debug,
        )->withCategory(LogChannel::SUBTITLE_NAMING);
    }

    /** @return array{language: string, role: string, sdh: string, ad: string, commentary: string, original: string, title: string|null, file_name: string, on_conflict: string} */
    public function toArray(): array
    {
        return [
            'language' => $this->language,
            'role' => $this->role->value,
            'sdh' => $this->sdh->value,
            'ad' => $this->ad->value,
            'commentary' => $this->commentary->value,
            'original' => $this->original->value,
            'title' => $this->title,
            'file_name' => $this->fileName->value,
            'on_conflict' => $this->onConflict->value,
        ];
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogChannel::SUBTITLE_NAMING);
    }
}
