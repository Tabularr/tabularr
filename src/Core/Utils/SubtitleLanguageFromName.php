<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The language a subtitle's own file name claims, or null when the name does not say.
 *
 * Two shapes reach the cleaning path. An extracted track is written to a temp file whose
 * name carries the track id and the track language, `<stem>_track4_[eng].srt`. A sidecar
 * carries its language as a dot segment before the extension, `Show - S01E01.en.srt`,
 * and the segment may sit behind a sub-label of {@see SubtitleNameLabels},
 * `Show - S01E01.en.forced.srt`.
 *
 * A segment counts only when it names a language {@see LanguageUtils} knows.
 * `normalizeToIso2()` answers any two-letter token by uppercasing it, so `Part.II.srt`
 * would otherwise read as a language and a film would be judged by its volume number.
 *
 * The answer is a claim the file name makes rather than a fact about the text. Nothing
 * here reads the subtitle, and a mislabeled sidecar stays mislabeled.
 */
final readonly class SubtitleLanguageFromName
{
    /** The extracted-track temp name, which is the same shape `SubtitleCleaner` labels. */
    private const string TRACK_PATTERN = '/_track\d+_\[([^\]]*)]\.[a-z0-9]+$/i';

    /** How far left of the extension a language may sit, behind sub-labels. */
    private const int SEGMENTS_SEARCHED = 3;

    public function __construct(
        private LanguageUtils $languageUtils,
        private LanguageMatcher $languageMatcher,
    ) {}

    /** The ISO2 code the name claims, uppercase, or null when it claims none. */
    public function resolve(string $baseName): ?string
    {
        $tag = $this->resolveTag($baseName);

        return $tag === null ? null : $this->languageUtils->normalizeToIso2($tag);
    }

    /**
     * The language tag the name claims as written, such as `eng` or `pt-BR`, or null when
     * it claims none. A region survives here, where {@see resolve()} drops it.
     */
    private function resolveTag(string $baseName): ?string
    {
        if (preg_match(self::TRACK_PATTERN, $baseName, $matches) === 1) {
            return $this->knownLanguage($matches[1]);
        }

        $segments = explode('.', pathinfo($baseName, PATHINFO_FILENAME));

        // The first segment is the title, never a language tag. A file named `en.srt` is
        // a title spelled `en`, not an English subtitle.
        $candidates = array_slice($segments, 1);

        for ($searched = 0; $searched < self::SEGMENTS_SEARCHED; $searched++) {
            $segment = array_pop($candidates);
            if ($segment === null) {
                return null;
            }

            if (SubtitleNameLabels::isLabel($segment)) {
                continue;
            }

            // The first segment that is not a sub-label is the one that decides. Anything
            // further left is a release tag or part of the title.
            return LanguageUtils::isFileNameWord($segment) ? null : $this->knownLanguage($segment);
        }

        return null;
    }

    /**
     * The name of the language the file name claims, for a message a person reads, such as
     * Croatian for `.hr.srt` and Middle English for `.enm.srt`, or null when it claims none.
     * {@see resolve()} answers null for `enm`, which has no two-letter code, so a message built
     * on it would call a Middle English subtitle undetermined.
     */
    public function languageName(string $baseName): ?string
    {
        $tag = $this->resolveTag($baseName);
        if ($tag === null) {
            return null;
        }
        $iso2 = $this->languageUtils->normalizeToIso2($tag);

        return $iso2 !== null ? $this->languageUtils->displayName($iso2) : $this->languageUtils->unmappedLanguageName($tag);
    }

    /**
     * Whether the filename's language is one of the selected codes, as
     * {@see LanguageMatcher} reads them. A name that claims no language reads as `und`, and
     * a blank selection allows every language.
     *
     * @param list<string> $languages
     */
    public function matchesLanguages(string $baseName, array $languages): bool
    {
        if ($languages === []) {
            return true;
        }

        return $this->languageMatcher->matches($this->resolveTag($baseName), $languages);
    }

    /**
     * The candidate trimmed, when it names a language the map knows or a language with no ISO
     * 639-1 code such as `enm`, else null. An `enm` name claims Middle English, which a list on
     * English does not take and a list that names `enm` does.
     */
    private function knownLanguage(string $candidate): ?string
    {
        $unmapped = $this->languageUtils->unmappedLanguageCode($candidate);
        if ($unmapped !== null) {
            return $unmapped;
        }
        $code = $this->languageUtils->normalizeToIso2($candidate);
        if ($code === null || $this->languageUtils->getNameFromIso2($code) === null) {
            return null;
        }

        return trim($candidate);
    }
}
