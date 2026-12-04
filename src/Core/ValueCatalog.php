<?php

declare(strict_types=1);

namespace App\Core;

/**
 * A supplied list of values that a field offers as suggestions, named by its id.
 *
 * A task option, a builder field or a picker names a case, and `GET /ui/value-catalogs`
 * serves the list. The enum imports nothing, so any layer may name it. Each case has one
 * provider in `App\Web\ValueCatalogs`.
 */
#[ScriptTaskApi('An option\'s suggest names a vocabulary with it.')]
enum ValueCatalog: string
{
    case Language = 'language';
    case AudioLanguage = 'audio-language';
    case SubtitleLanguage = 'subtitle-language';
    case SubtitleFormat = 'subtitle-format';
    case TrackRole = 'track-role';
    case AudioCodec = 'audio-codec';
    case ChannelLayout = 'channel-layout';
    case VideoFormatLevel = 'video-format-level';
    case StreamingService = 'streaming-service';
    case Extension = 'extension';
    case FileType = 'file-type';
    case Connection = 'connection';
    case Library = 'library';
    case TitleTag = 'title-tag';
    case ReleaseGroup = 'release-group';

    /**
     * Whether the values are codes a person never reads, so a menu row and a token show the
     * name alone. A row id and a track role's lowercase key are such codes, while a title tag's
     * key is a word.
     */
    public function hidesValues(): bool
    {
        return $this->holdsRowIds() || $this === self::TrackRole;
    }

    /** Whether the values are row ids, so what a person types in the field is always a name. */
    public function holdsRowIds(): bool
    {
        return $this === self::Connection || $this === self::Library;
    }
}
