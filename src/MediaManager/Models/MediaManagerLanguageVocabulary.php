<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** The languages a media manager can name for a title's files, read once for the title. */
final readonly class MediaManagerLanguageVocabulary
{
    /**
     * @param array<string, string> $recordedAs Each uppercase ISO 639-1 code it can name, with the code its record reads back as.
     * @param array<int, string> $languageNames Its own language names by its id, which an edit sends from.
     */
    public function __construct(
        public array $recordedAs,
        public array $languageNames,
    ) {}

    /**
     * The codes these are recorded as, for the ones the media manager can name, each once,
     * in the order given.
     *
     * @param list<string> $languages ISO 639-1 codes.
     * @return list<string>
     */
    public function nameable(array $languages): array
    {
        $named = [];
        foreach ($languages as $language) {
            $code = $this->recordedAs[strtoupper(trim($language))] ?? null;
            if ($code !== null && !in_array($code, $named, true)) {
                $named[] = $code;
            }
        }

        return $named;
    }

    /**
     * The codes of these the media manager cannot name, uppercase and each once, in the
     * order given.
     *
     * @param list<string> $languages ISO 639-1 codes.
     * @return list<string>
     */
    public function unnameable(array $languages): array
    {
        $unnamed = [];
        foreach ($languages as $language) {
            $code = strtoupper(trim($language));
            if ($code !== '' && !isset($this->recordedAs[$code]) && !in_array($code, $unnamed, true)) {
                $unnamed[] = $code;
            }
        }

        return $unnamed;
    }
}
