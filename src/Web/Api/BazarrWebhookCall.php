<?php

declare(strict_types=1);

namespace App\Web\Api;

use App\Config\Model\MediaKind;
use App\Core\Utils\LanguageUtils;
use App\Web\Http\Request;

/**
 * One call of Bazarr's external webhook, read from its query.
 *
 * Bazarr 1.5.4 to 1.6.1 send `path` alone, the folder of the video. Bazarr 1.6.2 and later
 * also send `action_type`, which is `add` after a download, an upgrade, or the extraction of an
 * embedded track and `delete` after a deletion, with `language`, `media_type`, and the
 * subtitle's and the video's paths. Bazarr names the media type `series` after a download and
 * a deletion but `episode` after an extraction, which is a series' entry, and the language as a name such as `English`
 * after a download but as a code such as `en:forced` otherwise, so both forms are read here.
 * Every path is as Bazarr sent it, before the token's path mappings.
 */
final readonly class BazarrWebhookCall
{
    public const string ADD = 'add';
    public const string DELETE = 'delete';

    /** The longest language name kept, because a name longer than this is no language's. */
    private const int LANGUAGE_NAME_LIMIT = 48;

    /**
     * @param string $folder the folder of the video, or '' for Bazarr's connection test
     * @param string $action `add`, `delete`, '' from a release that sends no action, or another word a later release may send
     * @param MediaKind|null $kind a movie's or a series' kind, or null when the call does not say
     */
    public function __construct(
        public string $folder,
        public string $action,
        public string $language,
        public ?MediaKind $kind,
        public string $subtitlePath,
        public string $mediaPath,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $mediaType = strtolower(trim($request->getStringQuery('media_type')));

        return new self(
            CallerPathTranslator::sentPath($request->getStringQuery('path')),
            strtolower(trim($request->getStringQuery('action_type'))),
            trim($request->getStringQuery('language')),
            self::kindOf($mediaType),
            CallerPathTranslator::sentPath($request->getStringQuery('subtitle_path')),
            CallerPathTranslator::sentPath($request->getStringQuery('media_path')),
        );
    }

    /** Whether this is Bazarr's connection test of a release older than 1.6.2, which names no folder. */
    public function isTest(): bool
    {
        return $this->folder === '';
    }

    public function isDeletion(): bool
    {
        return $this->action === self::DELETE;
    }

    /**
     * Whether the call names the subtitle Bazarr wrote and its video, which only 1.6.2 and later
     * do. A call that says nothing of what happened is read as an addition, because before
     * 1.6.2 every call followed one.
     */
    public function namesAnAddedSubtitle(): bool
    {
        return in_array($this->action, [self::ADD, ''], true) && $this->subtitlePath !== '' && $this->mediaPath !== '';
    }

    /**
     * The language as a person reads it, such as `English`, without Bazarr's `:hi` or `:forced`.
     * A name Tabularr does not know stays as Bazarr wrote it, because Bazarr wrote it for a
     * person, but a code Tabularr does not know answers '', as does a call that names none.
     */
    public function languageName(LanguageUtils $languages): string
    {
        $code = trim(preg_replace('/:(hi|forced)$/i', '', $this->language) ?? $this->language);
        if ($code === '' || mb_strlen($code) > self::LANGUAGE_NAME_LIMIT || preg_match('/[\x00-\x1F\x7F]/', $code) === 1) {
            return '';
        }
        $name = $languages->normalizeToIso2($code) !== null ? $languages->displayName($code) : $code;

        // Bazarr writes a code in lower case and a name capitalized, and a code Tabularr does
        // not know comes back from displayName() as it was sent, which is no name.
        return preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $name) === 1 ? '' : $name;
    }

    /**
     * The kind Bazarr's `media_type` names: `movie` and `series` are kinds, and `episode` is the
     * entry of a series. Music is never Bazarr's.
     */
    private static function kindOf(string $mediaType): ?MediaKind
    {
        $kind = MediaKind::fromPathType($mediaType) ?? MediaKind::fromEntrySearchType($mediaType);

        return $kind === MediaKind::Music ? null : $kind;
    }
}
