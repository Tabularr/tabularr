<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

/**
 * What Set Languages of Undetermined Audio Tracks found for one undetermined audio track: the
 * language it would take, or none, and what confirms it.
 *
 * `$language` is a lowercase ISO 639-1 code, the title's original language or the language the
 * speech language model heard, or null when nothing names one for this track. `$confirmed` says a
 * media manager lists the file in that language, or the model heard it, and nothing names another.
 * `$why` says, as a clause that follows "because", why the track is left: why there is no language
 * for it, why it is not confirmed, or what names another language. `$named` is the language a
 * source other than the title names for the track or the file, where it names one.
 *
 * `$heard` is the language the model heard, `$heardWhy` why it heard none, and `$listened` whether
 * the model listened at all, which it does only when a person installed it.
 */
final readonly class UndeterminedLanguage
{
    private function __construct(
        public TrackSnapshot $track,
        public ?string $language,
        public bool $confirmed,
        public string $why,
        public bool $contradicted,
        public ?string $named = null,
        public bool $listened = false,
        public ?string $heard = null,
        public string $heardWhy = '',
        public bool $managerConfirmed = false,
    ) {}

    /** A track that takes `$language`, which a media manager confirms. */
    public static function confirmed(TrackSnapshot $track, string $language): self
    {
        return new self($track, $language, true, '', false, managerConfirmed: true);
    }

    /** A track that would take `$language`, which nothing confirms, for the reason `$why`. */
    public static function unconfirmed(TrackSnapshot $track, string $language, string $why): self
    {
        return new self($track, $language, false, $why, false);
    }

    /**
     * A track whose language a source names as another one, for the reason `$why`. `$named` is the
     * language that source names, or null when it names a dub or several languages.
     */
    public static function contradicted(TrackSnapshot $track, string $language, string $why, ?string $named = null): self
    {
        return new self($track, $language, false, $why, true, $named);
    }

    /** A track nothing names a language for, for the reason `$why`. */
    public static function unknown(TrackSnapshot $track, string $why): self
    {
        return new self($track, null, false, $why, false);
    }

    /** This answer after the model heard no language in the track, for the reason `$why`. */
    public function heardNothing(string $why): self
    {
        return new self($this->track, $this->language, $this->confirmed, $this->why, $this->contradicted, $this->named, true, null, $why, $this->managerConfirmed);
    }

    /** The track takes `$heard`, which the model heard and nothing names otherwise. */
    public function heardAndConfirmed(string $heard): self
    {
        return new self($this->track, $heard, true, '', false, $this->named, true, $heard, '', $this->managerConfirmed && $this->language === $heard);
    }

    /** The model heard `$heard`, and a source names another language, for the reason `$why`, so the track is left. */
    public function heardAgainst(string $heard, string $why): self
    {
        return new self($this->track, $this->language, false, $why, true, $this->named, true, $heard, '', $this->managerConfirmed);
    }

    /** Whether the model heard a language and another source names a different one, so the track is left with both. */
    public function disagrees(): bool
    {
        return $this->heard !== null && $this->contradicted;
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
