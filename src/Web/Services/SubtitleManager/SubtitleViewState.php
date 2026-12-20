<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;

/**
 * What Edit Subtitles remembers between openings, read from and written to `app_settings`,
 * so it follows the user across browsers.
 *
 * A write names one field by the name the page uses and carries its value as the page sends
 * it. A field or a value outside what the modal can show is refused, so a stored value
 * always renders.
 */
final readonly class SubtitleViewState
{
    /** The tree columns a user can hide. The name column always shows. */
    public const array COLUMNS = ['language', 'flags', 'format', 'cues', 'status'];

    /** The sizes step 2's video takes. An empty size is the action's own. */
    public const array VIDEO_SIZES = ['hidden', 'small', 'large'];

    /** Page field to settings key, for the size the actions share and Cover's own. */
    private const array SIZES = [
        'video_size' => 'subtitle_manager.video_size',
        'cover_video_size' => 'subtitle_manager.cover_video_size',
    ];

    /** Page field to settings key, for the fields that are on or off. */
    private const array SWITCHES = [
        'external' => 'subtitle_manager.show_external',
        'embedded' => 'subtitle_manager.show_embedded',
        'image_based' => 'subtitle_manager.show_image_based',
        'preview_collapsed' => 'subtitle_manager.preview_collapsed',
        'auto_scroll' => 'subtitle_manager.auto_scroll',
    ];

    private const string COLUMNS_KEY = 'subtitle_manager.columns';

    private const string LANGUAGE_KEY = 'subtitle_manager.language';

    public function __construct(
        private Config $config,
        private AppSettingsRepository $settings,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Every remembered field.
     *
     * @return array{external: bool, embedded: bool, image_based: bool, preview_collapsed: bool, auto_scroll: bool, language: string, columns: list<string>, video_size: string, cover_video_size: string}
     */
    public function read(): array
    {
        return [
            'external' => $this->config->settingBool(self::SWITCHES['external']),
            'embedded' => $this->config->settingBool(self::SWITCHES['embedded']),
            'image_based' => $this->config->settingBool(self::SWITCHES['image_based']),
            'preview_collapsed' => $this->config->settingBool(self::SWITCHES['preview_collapsed']),
            'auto_scroll' => $this->config->settingBool(self::SWITCHES['auto_scroll']),
            'language' => self::language($this->config->settingString(self::LANGUAGE_KEY)),
            'columns' => self::columns($this->config->settingString(self::COLUMNS_KEY)),
            'video_size' => self::size($this->config->settingString(self::SIZES['video_size'])),
            'cover_video_size' => self::size($this->config->settingString(self::SIZES['cover_video_size'])),
        ];
    }

    /**
     * Remembers one field. A switch takes `1` or `0`, the language a code or empty for every
     * language, the columns a comma list of {@see COLUMNS}, and a video size one of
     * {@see VIDEO_SIZES}.
     *
     * @return Result<bool>
     */
    public function write(string $field, string $value): Result
    {
        if (isset(self::SWITCHES[$field])) {
            if ($value !== '1' && $value !== '0') {
                return Result::invalidArgumentFailure('A switch is 1 or 0.')->withCategory(LogCategory::forClass(self::class));
            }

            return $this->settings->upsertRaw(self::SWITCHES[$field], $value)->log($this->resultHandler, __METHOD__);
        }

        if (isset(self::SIZES[$field])) {
            if (!in_array($value, self::VIDEO_SIZES, true)) {
                return Result::invalidArgumentFailure('A video size is hidden, small, or large.')->withCategory(LogCategory::forClass(self::class));
            }

            return $this->settings->upsertRaw(self::SIZES[$field], $value)->log($this->resultHandler, __METHOD__);
        }

        return match ($field) {
            'language' => $this->settings->upsertRaw(self::LANGUAGE_KEY, self::language($value))->log($this->resultHandler, __METHOD__),
            'columns' => $this->settings->upsertRaw(self::COLUMNS_KEY, implode(',', self::columns($value)))->log($this->resultHandler, __METHOD__),
            default => Result::invalidArgumentFailure(NameMark::fromStars('*Edit Subtitles* remembers no field named ') . $field . '.')->withCategory(LogCategory::forClass(self::class)),
        };
    }

    /** A stored size the page can show, or empty for the action's own. */
    private static function size(string $value): string
    {
        return in_array($value, self::VIDEO_SIZES, true) ? $value : '';
    }

    /** A language filter is a lower-case code, or empty for every language. */
    private static function language(string $value): string
    {
        $code = strtolower(trim($value));

        return preg_match('/^(?:[a-z]{2,3}(?:-[a-z0-9]{2,4})?|\?\?)$/', $code) === 1 ? $code : '';
    }

    /**
     * The known columns a comma list names, in display order.
     *
     * @return list<string>
     */
    private static function columns(string $value): array
    {
        $named = array_map('trim', explode(',', strtolower($value)));

        return array_values(array_filter(self::COLUMNS, static fn(string $column): bool => in_array($column, $named, true)));
    }
}
