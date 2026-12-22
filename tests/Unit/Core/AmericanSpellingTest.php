<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;

/**
 * The whole tree spells American, identifiers and prose.
 *
 * The rename has already been done twice. A sweep is cheap to do and impossible to
 * review: the second pass touched 636 files to make ~500 substitutions, and the reformat
 * and unrelated edits that rode along with it were invisible in a diff that size. The
 * result stays true only if a British spelling cannot reach `master`.
 *
 * {@see EXEMPT_TOKENS} is the vocabulary that is not ours to respell. Every entry looks
 * British and must stay, because something outside this repository chose it:
 *
 * - mediainfo / the `mediainfo_video_tracks` columns. `colour_range`, `colour_primaries`,
 *   `colour_description_present`, their `*_source` siblings, and the PHP properties and
 *   display labels that mirror them. mediainfo emits these keys; the columns are named
 *   after them so a reader can line the two up.
 * - SSA/ASS style fields. `PrimaryColour`, `SecondaryColour`, `OutlineColour`,
 *   `BackColour`. Subtitle files on disk carry these names.
 * - PHPStan. The `analyse` CLI verb, `PHPStan\Analyser\Scope`,
 *   `RuleTestCase::analyse()`, `RuleTestCase::gatherAnalyserErrors()`, and the parameter `analysedPaths`.
 * - `aria-labelledby`. The HTML attribute.
 * - `dialogue`. American English keeps the long form for spoken lines and reserves
 *   `dialog` for a UI box. Every use here is subtitle dialogue, including the ASS
 *   `Dialogue:` event keyword.
 * - `EndeavourOS`. The name of an Arch derivative, which the os-release tests name.
 * - `cache_embedded_subtitle_analyses`. A table name, where `analyses` is the plural of the noun
 *   `analysis`, which American English spells the same. The British verb stays refused elsewhere.
 * - `Neighbours`. An episode name as a provider or a media server spells it, which the tests of
 *   episode names compare with the American spelling, because both name one episode.
 *
 * Add to the list only when an outside authority owns the spelling. Never to quiet a
 * word this repository is free to rename.
 */
final class AmericanSpellingTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * The places the rule must find files in, with the least number of tracked text files each must
     * yield, so a moved folder or a failed listing cannot empty the scan, as CheckNotTickTest holds
     * them. Every other tracked text file is read as well, and CHANGELOG.md is left out, so an entry
     * can name the British spelling it replaced.
     */
    private const array AREAS = [
        'src/' => 500,
        'bin/' => 5,
        'web/' => 100,
        'docs/' => 60,
        'tests/' => 500,
        'tools/' => 3,
        'deploy/' => 10,
        'site/content/' => 5,
        'site/templates/' => 3,
        'site/src/' => 20,
        'site/data/' => 1,
        'presets/' => 50,
        'feedback/' => 10,
        'desktop/src/' => 10,
        'api/' => 1,
        '.github/' => 3,
        'README.md' => 1,
    ];

    /** @var list<string>|null Every tracked text file, read once per run. */
    private static ?array $trackedTextFiles = null;

    /**
     * - The license texts and the third-party notices are not ours to word, and neither is the
     *   common password list or Font Awesome's alias list and search terms, which the solid
     *   catalog carries as Font Awesome publishes them.
     * - The `jassub*` scripts are vendored JASSUB, which `tools/build-jassub.mjs` writes.
     * - This file has to spell every banned word out in order to ban it.
     */
    private const array EXEMPT_FILES = [
        'LICENSE',
        'NOTICE',
        'THIRD-PARTY-NOTICES.txt',
        'src/Web/Security/CommonPasswords/Top304Thousand-probable-v2.txt',
        'tools/font-awesome-free-6.5.1-aliases.json',
        'tools/font-awesome-free-6.5.1-search-terms.json',
        'web/assets/js/app/font-awesome-solid-catalog.js',
        // The symbols PHP's own builds declare, and a third-party block list, both copied as published.
        'tests/Fixtures/ExtensionSymbols/linux-upstream.json',
        'tests/Fixtures/adblock-request-rules.txt',
        'web/assets/js/jassub.js',
        'web/assets/js/jassub-worker-bundle.js',
        'web/assets/js/jassub-worker.js',
        'web/assets/js/jassub-worker-modern.js',
        // Vendored htmx, carried byte for byte. Respelling it is not an option even in
        // principle: layout.php declares a subresource-integrity hash of these exact bytes,
        // so a single edited character makes the browser refuse the script and every hx-*
        // attribute in the application stops working. See HtmxVendoringTest.
        'web/assets/htmx/htmx.min.js',
        'tests/Unit/Core/AmericanSpellingTest.php',
    ];

    /**
     * Directory prefixes exempt for the same reason as {@see EXEMPT_FILES}.
     *
     * `shaka/` and `libbitsub/` are vendored upstream builds, `desktop/crates/` holds upstream Rust
     * crates the desktop window takes in place of the published ones, the fonts carry their own licenses, and
     * `deploy/notices/` holds the license texts of the programs a package bundles, as each wrote it, carried so that an upgrade is
     * a file copy. `PlayerVendoringTest` holds them to what they are, and respelling a
     * minified bundle would be an unreviewable diff against a file nobody here wrote.
     */
    private const array EXEMPT_DIRS = [
        'brand/logo/fonts/',
        'deploy/notices/',
        'desktop/crates/',
        'web/assets/fontawesome/',
        'web/assets/shaka/',
        'web/assets/js/libbitsub/',
    ];

    /**
     * Whole identifiers that keep a British spelling. See the class docblock for why
     * each one is here.
     *
     * Compared case-sensitively. `Colour` is the mediainfo display label ("Colour
     * Range"), while a bare `colour` anywhere is ours and must be `color`.
     */
    private const array EXEMPT_TOKENS = [
        // mediainfo columns + the models and labels that mirror them
        'colour_range', 'colour_range_source', 'colour_range_Source',
        'colour_primaries', 'colour_primaries_source', 'colour_primaries_Source',
        'colour_description_present', 'colour_description_present_source',
        'colour_description_present_Source',
        'colourRange', 'colourRangeSource', 'colourPrimaries', 'colourPrimariesSource',
        'colourDescriptionPresent', 'colourDescriptionPresentSource', 'Colour',
        // SSA/ASS style fields
        'PrimaryColour', 'SecondaryColour', 'TertiaryColour', 'OutlineColour', 'BackColour',
        // GitHub Actions' status function, which a job's `if:` calls as `cancelled()`
        'cancelled',
        // PHPStan's CLI verb, namespace and RuleTestCase methods
        'analyse', 'Analyser', 'gatherAnalyserErrors', 'analysedPaths',
        // the HTML attribute, and a .NET event-args type
        'labelledby', 'LinkLabelLinkClickedEventArgs',
        // a Linux distribution's own name
        'EndeavourOS',
        // mediainfo's keys of a stream's original color range, which site/data lists as mediainfo writes them
        'colour_range_Original', 'colour_range_Original_Source',
        // the Windows error a declined prompt gives, named in a comment, and GTK's DragResult variant
        'ERROR_CANCELLED', 'UserCancelled',
        // the plural of the noun analysis, in a table name
        'cache_embedded_subtitle_analyses',
        // an episode name as a provider spells it, which the episode name tests compare with Neighbors
        'Neighbours',
    ];

    /**
     * Per-file exemptions for a word the file needs in both spellings.
     *
     * `utf-symbols.js` lists search keywords: "favourite" sits beside "favorite" so the
     * glyph is findable by either. Respelling it would delete the British search term.
     * `ServarrCommandStatus.php` matches the `cancelled` status Sonarr and Radarr send.
     * `css-named-colors.js` holds the CSS named colors, which spell `grey` and `gray` alike.
     * `checks.yml` calls GitHub Actions' `cancelled()`, and the API's files show `colour` as the
     * example of a field a request may not send. The speech sync fixture of Grey's Anatomy and the
     * test that reads it name the show by its title.
     */
    private const array EXEMPT_FILE_TOKENS = [
        'web/assets/js/app/utf-symbols.js' => ['favourite'],
        'web/assets/js/app/css-named-colors.js' => ['grey'],
        'src/Connections/Servarr/Models/ServarrCommandStatus.php' => ['cancelled'],
        // GitHub Actions' own status function.
        '.github/workflows/checks.yml' => ['cancelled'],
        // The example of a field the API refuses, where a British spelling is the mistake a client makes.
        'api/openapi.json' => ['colour'],
        'api/openapi.yaml' => ['colour'],
        // A show's title.
        'tests/Fixtures/SpeechSync/README.md' => ['Greys'],
        'tests/Unit/MediaProcessing/Subtitles/Timing/SpeechAlignerTest.php' => ['Greys'],
    ];

    /**
     * British sub-words, lowercased. Matched against the pieces an identifier splits
     * into, so `recentResult` yields `recent`/`Result` and never trips `centre`.
     *
     * @var list<string>
     */
    private const array BRITISH = [
        'colour', 'colours', 'coloured', 'colouring', 'colourful', 'recolour', 'recolours',
        'uncoloured', 'behaviour', 'behaviours', 'behavioural',
        'catalogue', 'catalogues', 'catalogued', 'cataloguing',
        'recognise', 'recognised', 'recognises', 'recognising', 'recognisable',
        'recognisably', 'recognisability', 'unrecognised', 'unrecognisable',
        'normalise', 'normalised', 'normalises', 'normalising', 'normalisation',
        'normaliser', 'renormalise',
        'serialise', 'serialised', 'serialises', 'serialising', 'serialisation',
        'serialisable', 'unserialised',
        'sanitise', 'sanitised', 'sanitises', 'sanitising', 'sanitisation', 'sanitiser',
        'initialise', 'initialised', 'initialises', 'initialising', 'initialisation',
        'initialiser', 'initialisers', 'uninitialised',
        'optimise', 'optimised', 'optimises', 'optimising', 'optimisation', 'optimisations',
        'customise', 'customised', 'customises', 'customising', 'customisable',
        'categorise', 'categorised', 'categorises', 'categorising',
        'summarise', 'summarised', 'summarises', 'summarising', 'unsummarisable',
        'standardise', 'standardised', 'specialise', 'specialised',
        'neutralise', 'neutralised', 'neutralises', 'neutralisation',
        'organise', 'organised', 'organises', 'organising', 'organisation',
        'organisational', 'organiser', 'reorganising',
        'apologise', 'apologised', 'apologising', 'utilise', 'utilised', 'utilising',
        'synchronise', 'synchronised', 'desynchronise',
        'minimise', 'minimised', 'maximise', 'maximised', 'prioritise', 'prioritised',
        'emphasise', 'emphasised', 'emphasises', 'emphasising',
        'realise', 'realised', 'realises', 'paralyse', 'paralysed',
        'analyse', 'analysed', 'analyses', 'analyser', 'analysers', 'analysing',
        'cancelled', 'cancelling', 'uncancelled',
        'labelled', 'labelling', 'mislabelled', 'mislabelling', 'unlabelled', 'relabelled',
        'modelled', 'modelling', 'travelled', 'travelling', 'signalled', 'signalling',
        'totalled', 'totalling',
        'centre', 'centres', 'centred', 'centring',
        'grey', 'greys', 'greyed', 'greying',
        'honour', 'honours', 'honoured', 'honouring',
        'neighbour', 'neighbours', 'neighbouring', 'neighbourhood',
        'favour', 'favours', 'favoured', 'favourite', 'favourites',
        'flavour', 'flavours', 'flavoured', 'humour', 'labour', 'rumour', 'savour',
        'vapour', 'endeavour', 'armour',
        'licence', 'defence', 'offence', 'offences', 'pretence', 'practise',
        'theatre', 'judgement', 'acknowledgement', 'artefact', 'artefacts', 'analogue',
        'programme', 'whilst', 'amongst', 'fulfil', 'enrol', 'instil',
        'skilful', 'wilful', 'marvellous', 'traveller', 'counsellor', 'jeweller',
        'metre', 'metres', 'litre', 'storey', 'mould', 'sceptic', 'aluminium',
    ];

    public function testTheSourceTreeSpellsAmerican(): void
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root, 'repo root not resolvable');

        $british = array_flip(self::BRITISH);
        $exemptTokens = array_flip(self::EXEMPT_TOKENS);
        $offenders = [];

        $files = self::trackedTextFiles();
        self::assertGreaterThan(5000, count($files), 'git ls-files returned only ' . count($files) . ' text files.');
        foreach (self::AREAS as $area => $floor) {
            $found = count(array_filter($files, static fn(string $file): bool => $file === $area || str_starts_with($file, $area)));
            self::assertGreaterThanOrEqual(
                $floor,
                $found,
                "Only {$found} files were found in {$area}, so the scan has collapsed and this gate is no longer reading the tree it claims to police.",
            );
        }

        foreach ($files as $relative) {
            if (in_array($relative, self::EXEMPT_FILES, true) || $this->inExemptDir($relative)) {
                continue;
            }

            $source = file_get_contents($root . '/' . $relative);
            if ($source === false) {
                continue;
            }

            $fileExempt = self::EXEMPT_FILE_TOKENS[$relative] ?? [];

            foreach ($this->britishTokens($source, $british, $exemptTokens, $fileExempt) as $hit) {
                $offenders[] = $relative . ': ' . $hit;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "British spellings must not reach master — identifiers and prose alike.\n"
            . "If an outside authority owns one of these spellings (a mediainfo column, an\n"
            . "SSA field, a third-party API), add the whole identifier to EXEMPT_TOKENS with\n"
            . "a reason; otherwise respell it.\n  "
            . implode("\n  ", array_slice($offenders, 0, 40)),
        );
    }

    private function inExemptDir(string $relative): bool
    {
        foreach (self::EXEMPT_DIRS as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every British sub-word in `$source`, reported as `identifier (sub-word)`.
     *
     * Identifiers are split on case and underscore boundaries first: a British word is
     * only a British word when it is a whole piece of a name, never a substring of one
     * (`recentResult` is not `centre`, `optimistic` is not `optimise`).
     *
     * @param array<string, int> $british
     * @param array<string, int> $exemptTokens
     * @param list<string>       $fileExempt
     * @return list<string>
     */
    private function britishTokens(
        string $source,
        array $british,
        array $exemptTokens,
        array $fileExempt,
    ): array {
        if (preg_match_all('/[A-Za-z][A-Za-z0-9_]*/', $source, $m, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $hits = [];
        foreach ($m[0] as $match) {
            [$token, $offset] = $match;
            if (isset($exemptTokens[$token]) || in_array($token, $fileExempt, true)) {
                continue;
            }

            foreach ($this->subWords($token) as $word) {
                if (!isset($british[strtolower($word)])) {
                    continue;
                }
                if ($this->exemptInPlace($source, $token, $offset)) {
                    continue;
                }
                $hits[$token . ' (' . $word . ')'] = true;
            }
        }

        return array_keys($hits);
    }

    /**
     * Exemptions that depend on the characters around the identifier rather than on the
     * identifier itself.
     *
     * Only one left: `Grey's Anatomy` is a title, not a color. (The palette token needed
     * one too. A bare `grey` preceded by `style-`. Until the token itself was renamed
     * to `style-gray` and its stored values migrated.)
     */
    private function exemptInPlace(string $source, string $token, int $offset): bool
    {
        if (strtolower($token) !== 'grey') {
            return false;
        }

        $after = substr($source, $offset + strlen($token), 3);

        return str_starts_with($after, "'s") || str_starts_with($after, "\\'s");
    }

    /**
     * `fetchLineageNeighbors` → `fetch`, `Lineage`, `Neighbors`; `MAX_GAIN` → `MAX`, `GAIN`.
     *
     * @return list<string>
     */
    private function subWords(string $token): array
    {
        if (preg_match_all('/[A-Z]+(?![a-z])|[A-Z][a-z]+|[a-z]+/', $token, $m) === false) {
            return [];
        }

        return $m[0];
    }

    /**
     * Every file git tracks that holds text, read by its first 8,000 bytes, with CHANGELOG.md left out,
     * so the website's code, the presets and feedback sites, the desktop shell, the API's files, the
     * issue templates, and the repository's own README are held to the rule as the app is.
     *
     * @return list<string>
     */
    private static function trackedTextFiles(): array
    {
        if (self::$trackedTextFiles !== null) {
            return self::$trackedTextFiles;
        }
        $output = [];
        $status = 0;
        exec('git -C ' . escapeshellarg((string) realpath(self::REPO_ROOT)) . ' ls-files 2>&1', $output, $status);
        if ($status !== 0 || $output === []) {
            self::markTestSkipped('git ls-files is not available here: ' . implode(' ', $output));
        }
        $text = [];
        foreach ($output as $relative) {
            $head = @file_get_contents(self::REPO_ROOT . '/' . $relative, false, null, 0, 8000);
            if ($head !== false && !str_contains($head, "\0") && $relative !== 'CHANGELOG.md') {
                $text[] = $relative;
            }
        }

        self::$trackedTextFiles = $text;

        return $text;
    }
}
