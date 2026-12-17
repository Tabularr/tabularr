<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * What Set Languages of Undetermined Audio Tracks found for one undetermined audio track: the
 * language it would take, or none, and whether a source confirms it.
 *
 * `$language` is the title's original language as a lowercase ISO 639-1 code, or null when
 * nothing names one for this track. `$confirmed` says a media manager lists the file in that
 * language and nothing names another. `$why` says, as a clause that follows "because", why the
 * track is left: why there is no language for it, why it is not confirmed, or what names
 * another language.
 */
final readonly class UndeterminedLanguage
{
    private function __construct(
        public TrackSnapshot $track,
        public ?string $language,
        public bool $confirmed,
        public string $why,
        public bool $contradicted,
    ) {}

    /** A track that takes `$language`, which a media manager confirms. */
    public static function confirmed(TrackSnapshot $track, string $language): self
    {
        return new self($track, $language, true, '', false);
    }

    /** A track that would take `$language`, which nothing confirms, for the reason `$why`. */
    public static function unconfirmed(TrackSnapshot $track, string $language, string $why): self
    {
        return new self($track, $language, false, $why, false);
    }

    /** A track whose language a source names as another one, for the reason `$why`. */
    public static function contradicted(TrackSnapshot $track, string $language, string $why): self
    {
        return new self($track, $language, false, $why, true);
    }

    /** A track nothing names a language for, for the reason `$why`. */
    public static function unknown(TrackSnapshot $track, string $why): self
    {
        return new self($track, null, false, $why, false);
    }

    /**
     * Whether a run sets the language: a confirmed one always, and one nothing confirms only when
     * the person turned on setting such languages and nothing names another.
     */
    public function isSet(bool $setUnconfirmed): bool
    {
        return $this->language !== null && ($this->confirmed || ($setUnconfirmed && !$this->contradicted));
    }
}
