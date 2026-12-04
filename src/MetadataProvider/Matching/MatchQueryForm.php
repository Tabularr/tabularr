<?php

declare(strict_types=1);

namespace App\MetadataProvider\Matching;

use App\Config\SettingsRegistry;

/**
 * How the matcher wrote the name it searched for. The name as written comes first, and each
 * other form is a retry only when every form before it found nothing.
 *
 * | Form | Searches | Example |
 * |---|---|---|
 * | As written | The name the folder gives | Chosen (CN) |
 * | Release tags cut | The name without its bracketed tags at either end, a bracketed year kept | Angels Egg |
 * | Name before AKA | The part before the first ` AKA ` | Angels Egg |
 * | Name after AKA | The part after the first ` AKA ` | Tenshi no Tamago |
 * | Country tag cut | The name without a trailing two-letter country tag | Chosen |
 * | Punctuation as spaces | The name with punctuation other than an apostrophe read as a space | Healin' Good PreCure |
 * | Dash subtitle cut | The part before the first ` - ` | Area 88 |
 * | And as ampersand | ` and ` written ` & `, or ` & ` written ` and ` when the name holds no ` and ` | Shake Rattle & Roll |
 * | First words | The first words with punctuation read as spaces, each word with an apostrophe left out | Rascal Does Not Dream |
 *
 * A form that keeps every word of the title scores its candidates by the name it searched. The
 * dash subtitle's and the first words' cuts drop words, so their candidates are scored by the
 * name as written. The first words are a provider's own retry, asked for through
 * {@see MatchLookup::retries()}, because TheTVDB's search finds nothing for a long name or a word
 * with an apostrophe while TMDB's finds them. The release tags are a retry rather than a cut
 * before the search, because a bracket can be the title's own, as in `[C] The Money of Soul and
 * Possibility Control`. A name holding ` AKA ` names one title twice, so each part is searched
 * on its own and scores its candidates as a whole title. The word matches in any case.
 */
enum MatchQueryForm: string
{
    case AsWritten = '';
    case ReleaseTags = 'release_tags';
    case AkaBefore = 'aka_before';
    case AkaAfter = 'aka_after';
    case CountryTag = 'country_tag';
    case Punctuation = 'punctuation';
    case DashSubtitle = 'dash_subtitle';
    case Ampersand = 'ampersand';
    case FirstWords = 'first_words';

    public function label(): string
    {
        return match ($this) {
            self::AsWritten    => 'As written',
            self::ReleaseTags  => 'Release tags cut',
            self::AkaBefore    => 'Name before AKA',
            self::AkaAfter     => 'Name after AKA',
            self::CountryTag   => 'Country tag cut',
            self::Punctuation  => 'Punctuation as spaces',
            self::DashSubtitle => 'Dash subtitle cut',
            self::Ampersand    => 'And as ampersand',
            self::FirstWords   => 'First words',
        };
    }

    /**
     * The forms every provider tries after the name as written, in order.
     *
     * @return list<self>
     */
    public static function retries(): array
    {
        return [
            self::ReleaseTags,
            self::AkaBefore,
            self::AkaAfter,
            self::CountryTag,
            self::Punctuation,
            self::DashSubtitle,
            self::Ampersand,
        ];
    }

    /** The name in this form, or null when the form leaves it as it is or leaves nothing. */
    public function apply(string $name): ?string
    {
        $written = match ($this) {
            self::AsWritten    => $name,
            self::ReleaseTags  => preg_replace('/^(?:\s*\[(?!\d{4}\])[^\[\]]*\])+|(?:\[(?!\d{4}\])[^\[\]]*\]\s*)+$/u', '', $name) ?? $name,
            self::AkaBefore    => self::akaPart($name, 0),
            self::AkaAfter     => self::akaPart($name, 1),
            self::CountryTag   => preg_replace('/\s*\([A-Z]{2}\)$/', '', $name) ?? $name,
            self::Punctuation  => preg_replace("/[^\\p{L}\\p{N}\\s'\u{2019}]+/u", ' ', $name) ?? $name,
            self::DashSubtitle => explode(' - ', $name, 2)[0],
            self::Ampersand    => self::swapAnd($name),
            self::FirstWords   => self::firstWords($name),
        };
        $written = trim(preg_replace('/\s+/u', ' ', $written) ?? $written);
        if ($this === self::AsWritten) {
            return $written === '' ? null : $written;
        }

        return $written === '' || $written === trim($name) ? null : $written;
    }

    /** One side of the first ` AKA ` in a name, 0 before it and 1 after it, or the name when it holds none. */
    private static function akaPart(string $name, int $side): string
    {
        $parts = preg_split('/\s+aka\s+/iu', $name, 2) ?: [$name];

        return count($parts) === 2 ? $parts[$side] : $name;
    }

    /** The name with ` and ` written ` & `, or with ` & ` written ` and ` when it holds no ` and `. */
    private static function swapAnd(string $name): string
    {
        if (preg_match('/\sand\s/i', $name) === 1) {
            return preg_replace('/\s+and\s+/i', ' & ', $name) ?? $name;
        }

        return preg_replace('/\s*&\s*/', ' and ', $name) ?? $name;
    }

    /**
     * The registry's count of first words, punctuation read as spaces and apostrophe words left
     * out, or '' when that is the name the punctuation form already searched.
     */
    private static function firstWords(string $name): string
    {
        $spaced = trim(preg_replace('/\s+/u', ' ', self::Punctuation->apply($name) ?? $name) ?? $name);
        $words = preg_split('/\s+/u', $spaced) ?: [];
        $kept = array_filter($words, static fn(string $word): bool => preg_match("/['\u{2019}]/u", $word) !== 1);
        $first = implode(' ', array_slice($kept, 0, SettingsRegistry::METADATA_PROVIDER_MATCH_FIRST_WORDS));

        return $first === $spaced ? '' : $first;
    }

    /**
     * Whether a candidate this form found may be accepted with this title score. A name found
     * only once its country tag was cut, as `Chosen (CN)` searched as `Chosen`, may name another
     * title of the same words, such as The Chosen, so its candidate is accepted only when one of
     * its names is the cut name exactly, and goes to a person otherwise.
     */
    public function acceptsTitle(float $titleSignal): bool
    {
        return $this !== self::CountryTag || $titleSignal >= 1.0;
    }

    /** Whether candidates are scored by the name this form searched rather than the name as written. */
    public function scoresAsSearched(): bool
    {
        return $this !== self::DashSubtitle && $this !== self::FirstWords;
    }
}
