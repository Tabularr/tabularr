<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\TitleFormat;

/**
 * The single authority for the Edit Tracks title-format token vocabulary.
 *
 * It is one data-driven catalog, consumed by every layer that has to agree on what a
 * `{token}` means. {@see \App\Web\Services\TrackEditor\TrackEditorPresenter} emits the
 * pickable subset as the modal's token-picker JSON.
 * {@see \App\Tasks\TrackEdit\Compiler\TrackTitleTransformer} resolves tokens for the recipe
 * and compiler path. {@see \App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser} and
 * {@see \App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser} check template tokens against
 * {@see ids()}, so the parsers and the resolver cannot drift.
 *
 * Adding or removing a token is a single edit here, and everything else derives from it. A
 * `legacy` token stays a valid template token, so an old saved recipe keeps parsing, but it
 * is not offered as a chip in the picker.
 */
final class TrackTitleTokens
{
    /** Stream kinds a token can meaningfully resolve against. */
    public const string KIND_VIDEO = 'video';
    public const string KIND_AUDIO = 'audio';
    public const string KIND_TEXT = 'text';

    /**
     * Maps an id to its label, description, kinds and optional legacy flag. The order here
     * is the picker order.
     *
     * @var array<string, array{label: string, description: string, kinds: list<string>, legacy?: bool}>
     */
    private const array TOKENS = [
        'language_name' => [
            'label' => 'Language name',
            'description' => 'The track title includes the display name of the track language, such as English.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'language_code' => [
            'label' => 'Language code',
            'description' => 'The track title includes the raw language code as edited on the row, such as en or es-419.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'language_code_upper' => [
            'label' => 'Uppercase language code',
            'description' => 'The track title includes the raw language code in uppercase, such as EN.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'properties' => [
            'label' => 'Flags',
            'description' => 'The track title includes merged flag words in this order: Forced SDH AD Commentary Original.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'codec' => [
            'label' => 'Codec',
            'description' => 'The track title includes the codec name from the display map, such as SRT or AC-3.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'codec_full' => [
            'label' => 'Commercial codec',
            'description' => 'The track title includes the commercial codec name, such as DTS-HD MA or DD+. It falls back to the codec.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'channels' => [
            'label' => 'Channels',
            'description' => 'The track title includes the channel summary, such as 5.1.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'channel_mode' => [
            'label' => 'Channel mode',
            'description' => 'The track title includes Mono, Stereo, or Surround.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'channel_layout' => [
            'label' => 'Channel layout',
            'description' => 'The track title includes the raw channel layout, such as L R C LFE Ls Rs.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'bitrate' => [
            'label' => 'Bit rate',
            'description' => 'The track title includes the audio bit rate, such as 640 kbps.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'sample_rate' => [
            'label' => 'Sample rate',
            'description' => 'The track title includes the audio sampling rate, such as 48 kHz.',
            'kinds' => [self::KIND_AUDIO],
        ],
        'bit_depth' => [
            'label' => 'Bit depth',
            'description' => 'The track title includes the bit depth, such as 24-bit.',
            'kinds' => [self::KIND_AUDIO, self::KIND_VIDEO],
        ],
        'resolution' => [
            'label' => 'Resolution',
            'description' => 'The track title includes the video resolution, such as 1080p or 4K.',
            'kinds' => [self::KIND_VIDEO],
        ],
        'hdr' => [
            'label' => 'HDR',
            'description' => 'The track title includes the HDR format, such as Dolby Vision.',
            'kinds' => [self::KIND_VIDEO],
        ],
        'position' => [
            'label' => 'Position',
            'description' => 'The track title includes the track position within its kind, starting at 1.',
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        'source_title' => [
            'label' => 'Original title',
            'description' => "The track title includes the track's original title.",
            'kinds' => [self::KIND_VIDEO, self::KIND_AUDIO, self::KIND_TEXT],
        ],
        // This is parseable but not offered as a picker chip. It is `channel_layout` with a
        // fallback, which no other token expresses, and the seeded recipes use it. Hiding it
        // rather than retiring it keeps the menu at one token
        // per idea while the recipes that use it keep working.
        'channel_summary' => [
            'label' => 'Channel summary',
            'description' => 'Channel layout, or the channel summary when the layout is blank.',
            'kinds' => [self::KIND_AUDIO],
            'legacy' => true,
        ],
    ];

    /**
     * Every valid template token id, legacy aliases included. This is the parser whitelist,
     * so anything not here is an unknown token.
     *
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::TOKENS);
    }

    /**
     * The picker catalog, holding pickable tokens alone, as a JSON-ready list the modal
     * renders into the token menu. Legacy aliases are excluded.
     *
     * @return list<array{id: string, label: string, description: string, kinds: list<string>}>
     */
    public static function catalog(): array
    {
        $catalog = [];
        foreach (self::TOKENS as $id => $token) {
            if ($token['legacy'] ?? false) {
                continue;
            }
            $catalog[] = [
                'id' => $id,
                'label' => $token['label'],
                'description' => $token['description'],
                'kinds' => $token['kinds'],
            ];
        }
        return $catalog;
    }
}
