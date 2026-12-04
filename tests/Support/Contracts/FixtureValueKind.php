<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

/**
 * What a value in a recorded payload is, and therefore what anonymization it gets.
 *
 * Three pieces of code have to agree about it. {@see FixtureNameAnonymizer} decides what to mint
 * a pseudonym for, {@see FixtureRedactor} decides what to substitute, and
 * `ContractFixtureInventoryTest` decides what to check was substituted. Three separate
 * `in_array()` checks drift, and neither direction of the drift announces itself. A key the
 * anonymizer harvested but the redactor did not substitute leaks, and a key the check knew about
 * but the anonymizer did not is a test that fails on a value nobody intended to touch. The
 * classification therefore lives in {@see ContractFixtureLibrary::classify()} and returns one of
 * these cases.
 *
 *  - Name is the user's own words, a title, a person, an overview or a tag. It is replaced by a
 *    same-shape pseudonym.
 *  - Path is a filesystem path. The root is rewritten to the fixture root and each segment below
 *    it is a name.
 *  - Id is an external identifier such as `tvdbId`, a MusicBrainz GUID or `imdb://tt…`. It is
 *    replaced digit-for-digit and hex-for-hex, so a parser that splits, prefixes or validates one
 *    still sees the shape it validates.
 *  - Url is an absolute URL out to somebody else's service. Host and path are replaced wholesale,
 *    because the path is where a real title turns up spelled a way no substitution map would
 *    recognize (`lyricsite.example/albums/Quarry-lights/Harbour-lanterns`).
 *  - Vocabulary is the product's own words, such as `"Type": "Movie"`, `Container`, `Codec` and
 *    `Language`. It is left as recorded. Rewriting it turns the files that exist to record what
 *    an API says into gibberish.
 */
enum FixtureValueKind
{
    case Name;
    case Path;
    case Id;
    case Url;
    case Vocabulary;

    /**
     * Whether values of this kind carry something of the user's that has to be replaced.
     *
     * The inventory test asks this as it walks the committed values for pseudonyms, so a kind
     * added here is checked without that test being edited.
     */
    public function isAnonymized(): bool
    {
        return $this !== self::Vocabulary;
    }
}
