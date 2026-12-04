<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\StreamKind;

/**
 * A parsed version 2 track recipe: the settings of each track type and the custom rules.
 *
 * `label` is the name of the preset the recipe was loaded from, attached through
 * {@see TrackRecipeV2Factory::labeled()} because the stored recipe carries no name. A
 * compiler warning uses it to name the preset. An unsaved recipe stays unlabeled.
 */
final readonly class TrackRecipeV2
{
    public const int VERSION = 2;

    /** The language list item that stands for the title's original language. */
    public const string ORIGINAL_LANGUAGE = 'original';

    /** The Order list item that stands for a track with no language, whose tag is blank or `und`. */
    public const string NO_LANGUAGE = 'und';

    /**
     * @param list<TrackCustomRule> $customRules
     */
    public function __construct(
        public TrackTypeSettings $video,
        public TrackTypeSettings $audio,
        public TrackTypeSettings $text,
        public array $customRules,
        public string $label = '',
    ) {}

    public function settingsFor(StreamKind $kind): TrackTypeSettings
    {
        return match ($kind) {
            StreamKind::Video => $this->video,
            StreamKind::Audio => $this->audio,
            StreamKind::Text => $this->text,
        };
    }

    /**
     * The stored shape, which {@see TrackRecipeV2Parser} reads back to an equal recipe.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'audio' => $this->audio->toArray(),
            'text' => $this->text->toArray(),
            'video' => $this->video->toArray(),
            'custom_rules' => array_map(static fn(TrackCustomRule $rule): array => $rule->toArray(), $this->customRules),
        ];
    }
}
