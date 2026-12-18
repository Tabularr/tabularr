<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Database\Migration\Steps\V352TrackAndStarterCopiesFollowTheirTemplate;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\TitleCase;
use App\MediaTable\Presets\PresetLimits;
use App\Tasks\TrackEdit\Recipe\TrackRecipeCodec;
use App\Tasks\TrackEdit\Recipe\TrackRecipeRemoval;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Web\Services\StarterPresetSeeder;
use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use App\Web\Services\TrackEditor\TrackPresetWarnings;
use App\Web\Services\TrackEditor\TrackTemplateLanguage;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRecipes;

/**
 * Holds the track templates to the parser, the builder's warnings, and what their names say.
 *
 * Running one twice changes nothing the second time, and only the ones the badge marks remove a
 * track.
 *
 * @phpstan-type TrackTemplateFile array{id: string, name: string, category: string, description: string, keywords: list<string>, preset_type: string, config: array<string, mixed>}
 */
final class ShippedTrackTemplatesTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/tracks';

    /** The templates by category, and whether each removes tracks. */
    private const array SHIPPED = [
        'anime-dual-audio' => ['Anime', false],
        'anime-english-dub' => ['Anime', false],
        'anime-japanese-english-only' => ['Anime', true],
        'original-language-first' => ['Language', false],
        'english-first' => ['Language', false],
        'original-english-only' => ['Language', true],
        'fill-missing-languages' => ['Language', false],
        'best-audio-first' => ['Audio', false],
        'compatible-audio-first' => ['Audio', false],
        'stereo-first' => ['Audio', false],
        'remove-commentary' => ['Audio', true],
        'flags-from-titles' => ['Subtitles', false],
        'sdh-subtitles-first' => ['Subtitles', false],
        'english-subtitles-only' => ['Subtitles', true],
        'clean-track-names' => ['Names', false],
        'clear-video-titles' => ['Names', false],
    ];

    /** @return array<string, array{0: string}> */
    public static function ids(): array
    {
        return array_combine(array_keys(self::SHIPPED), array_map(static fn(string $id): array => [$id], array_keys(self::SHIPPED)));
    }

    public function testTheTemplatesAreTheOnesShipped(): void
    {
        $files = array_map(static fn(string $file): string => basename($file, '.json'), glob(self::DIR . '/*.json') ?: []);
        $expected = array_keys(self::SHIPPED);
        sort($files);
        sort($expected);

        self::assertSame($expected, $files);
    }

    #[DataProvider('ids')]
    public function testATemplateIsCompleteAndNamedForItsCategory(string $id): void
    {
        $template = self::template($id);

        self::assertSame('tracks', $template['preset_type']);
        self::assertSame(self::SHIPPED[$id][0], $template['category']);
        self::assertSame(TitleCase::apply($template['name']), $template['name']);
        self::assertStringNotContainsString('(', $template['name'], 'The badge says what is safe, not the name.');
        self::assertNotSame('', $template['description']);
        self::assertNotEmpty($template['keywords']);
        self::assertSame(self::SHIPPED[$id][1], TrackRecipeRemoval::removesTracks($template['config']));
    }

    /** The recipe is valid, warns about nothing, and is the one the form gives back. */
    #[DataProvider('ids')]
    public function testARecipeIsValidAndWarnsAboutNothing(string $id): void
    {
        $template = self::template($id);
        $parser = (new TrackRecipes())->parser();
        $parsed = $parser->parse($template['config']);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $stored = $parsed->getValue()->toArray();
        $state = TrackPresetFormMapper::state($stored);

        self::assertSame([], array_merge(...array_values(TrackPresetWarnings::of($state))));
        $again = $parser->parse(TrackPresetFormMapper::toRecipe($state));
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame($stored, $again->getValue()->toArray());
        self::assertTrue(TrackRecipeCodec::withinLimits($template['name'], $stored)->isSuccess());
        self::assertLessThanOrEqual(PresetLimits::NAME_LENGTH, mb_strlen($template['name']));
        self::assertNull(array_find($state['custom_rules'], static fn(array $rule): bool => $rule['kept'] !== null), 'The form shows every rule.');
    }

    /** A second run changes nothing. */
    #[DataProvider('ids')]
    public function testRunningATemplateTwiceChangesNothingTheSecondTime(string $id): void
    {
        $recipes = new TrackRecipes();
        $config = self::template($id)['config'];
        $changed = 0;
        foreach (self::files() as $label => $file) {
            $first = $recipes->compile($file, $config);
            self::assertSame([], $first->warnings, $label);
            $changed += TrackRecipes::changes($first) === [] ? 0 : 1;
            $second = $recipes->compile(TrackRecipes::written($file, $first), $config);
            self::assertFalse($second->skipped, $label);
            self::assertSame([], TrackRecipes::changes($second), $label);
        }
        self::assertGreaterThan(0, $changed, 'The template changes at least one of the files.');
    }

    /** A template with no badge removes no track, and the others keep what their names name. */
    #[DataProvider('ids')]
    public function testATemplateRemovesTracksOnlyWhereItsBadgeSaysSo(string $id): void
    {
        $recipes = new TrackRecipes();
        $removed = 0;
        foreach (self::files() as $label => $file) {
            $preview = $recipes->compile($file, self::template($id)['config']);
            foreach ([StreamKind::Video, StreamKind::Audio] as $kind) {
                self::assertNotEmpty(TrackRecipes::kept($preview, $kind), $label);
            }
            $removed += count($preview->tracks) - count($preview->keptTracks());
        }
        self::assertSame(self::SHIPPED[$id][1], $removed > 0);
    }

    /** Every template that orders subtitles sets a default one. */
    #[DataProvider('ids')]
    public function testATemplateThatOrdersSubtitlesSetsADefaultOne(string $id): void
    {
        $state = TrackPresetFormMapper::state(self::template($id)['config']);
        foreach (['audio', 'text'] as $kind) {
            if ($state[$kind]['order']['mode'] === 'sort') {
                self::assertSame(['position', '1'], [$state[$kind]['default']['mode'], $state[$kind]['default']['position']]);
            }
        }
        $namesForced = $state['text']['names']['mode'] !== 'leave';
        self::assertFalse($namesForced && $state['text']['keep']['one_per_language'], 'One name for every forced subtitle and the removal of extra tracks remove one on the second run.');
        if ($namesForced) {
            self::assertSame('from_title', $state['text']['forced']['mode']);
        }
    }

    /** A template names English in its text where its recipe does, and the Language swaps both. */
    #[DataProvider('ids')]
    public function testTheLanguageSwapsEnglishEverywhereOrNowhere(string $id): void
    {
        $template = self::template($id);
        $namesEnglish = in_array('en', TrackTemplateLanguage::languages($template['config']), true);
        self::assertSame($namesEnglish, str_contains($template['description'], 'English'));
        self::assertDoesNotMatchRegularExpression('/\ban? English\b/i', $template['name'] . ' ' . $template['description'], 'Another language may take another article.');

        $german = TrackTemplateLanguage::in($template, 'de', 'German');
        self::assertSame($namesEnglish, $german !== $template);
        $text = $german['name'] . ' ' . $german['description'] . ' ' . implode(' ', $german['keywords']);
        if ($namesEnglish) {
            self::assertStringNotContainsStringIgnoringCase('english', $text);
            self::assertStringContainsString('German', $german['description']);
            self::assertNotContains('en', TrackTemplateLanguage::languages(Cast::toStringKeyedArray($german['config'])));
        }
        $recipes = new TrackRecipes();
        foreach (array_keys((new LanguageUtils())->languages()) as $code) {
            $written = TrackTemplateLanguage::in($template, strtolower($code), 'X');
            $parsed = $recipes->parser()->parse(Cast::toStringKeyedArray($written['config']));
            self::assertTrue($parsed->isSuccess(), "$code: " . $parsed->getMessage());
            self::assertSame(self::SHIPPED[$id][1], TrackRecipeRemoval::removesTracks($written['config']));
        }
    }

    /**
     * A template written for any language Templates offers still fits a preset's name and
     * description, because the Tracks Preset Builder refuses to open or save a longer one, and a
     * language's name can be much longer than English.
     */
    #[DataProvider('ids')]
    public function testATemplateFitsAPresetInEveryLanguage(string $id): void
    {
        $template = self::template($id);
        foreach ((new LanguageCatalog(new LanguageUtils()))->baseLanguages() as $language) {
            $written = TrackTemplateLanguage::in($template, $language->value, $language->label);
            self::assertNull(PresetLimits::descriptionTooLong($written['description']), "{$language->label}: " . mb_strlen($written['description']) . ' characters.');
            self::assertLessThanOrEqual(PresetLimits::NAME_LENGTH, mb_strlen($written['name']), $language->label);
        }
    }

    /** The preinstalled presets remove nothing. */
    public function testTheStartersRemoveNoTracks(): void
    {
        self::assertCount(4, StarterPresetSeeder::STARTER_TRACK_TEMPLATES);
        foreach (StarterPresetSeeder::STARTER_TRACK_TEMPLATES as $id) {
            self::assertFalse(TrackRecipeRemoval::removesTracks(self::template($id)['config']), $id);
        }
    }

    /** @return array<string, array{0: string, 1: StreamKind, 2: list<string>}> */
    public static function results(): array
    {
        return [
            'dual audio' => ['anime-dual-audio', StreamKind::Audio, ['ja *', 'en', 'es', 'en Commentary']],
            'dual audio subtitles' => ['anime-dual-audio', StreamKind::Text, ['en Signs', 'es Forced', 'en Dialogue *', 'en SDH', 'es', 'und Full']],
            'dub' => ['anime-english-dub', StreamKind::Audio, ['en *', 'ja', 'es', 'en Commentary']],
            'dub subtitles' => ['anime-english-dub', StreamKind::Text, ['en Signs', 'es Forced', 'en Dialogue *', 'en SDH', 'es', 'und Full']],
            'japanese and english' => ['anime-japanese-english-only', StreamKind::Audio, ['ja *', 'en', 'en Commentary']],
            'japanese and english subtitles' => ['anime-japanese-english-only', StreamKind::Text, ['en Signs', 'en Dialogue *', 'en SDH', 'und Full']],
            'original first' => ['original-language-first', StreamKind::Audio, ['ja *', 'es', 'en', 'en Commentary']],
            'english first' => ['english-first', StreamKind::Audio, ['en *', 'es', 'ja', 'en Commentary']],
            'original and english' => ['original-english-only', StreamKind::Audio, ['ja *', 'en', 'en Commentary']],
            'best' => ['best-audio-first', StreamKind::Audio, ['ja *', 'en', 'es', 'en Commentary']],
            'commentary' => ['remove-commentary', StreamKind::Audio, ['es *', 'en', 'ja']],
            'sdh' => ['sdh-subtitles-first', StreamKind::Text, ['en Signs', 'es Forced', 'en SDH *', 'en Dialogue', 'es', 'und Full']],
            'english subtitles' => ['english-subtitles-only', StreamKind::Text, ['en Signs *', 'en SDH', 'en Dialogue', 'und Full']],
            'missing' => ['fill-missing-languages', StreamKind::Text, ['en Signs *', 'es', 'en SDH', 'en Dialogue', 'en Full', 'es Forced']],
            'names' => ['clean-track-names', StreamKind::Audio, ['es Spanish AAC 2.0 *', 'en English AC-3 5.1', 'en Commentary', 'ja Japanese FLAC 2.0']],
            'subtitle names' => ['clean-track-names', StreamKind::Text, ['en English Forced *', 'es Spanish', 'en English SDH', 'en English', 'und Full', 'es Spanish Forced']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('results')]
    public function testATemplateDoesWhatItsNameSays(string $id, StreamKind $kind, array $expected): void
    {
        $preview = (new TrackRecipes())->compile(self::mixedFile(), self::template($id)['config']);

        self::assertSame($expected, TrackRecipes::kept($preview, $kind));
    }

    public function testTheAudioOrdersDecideWithinTheOriginalLanguage(): void
    {
        $file = TrackRecipes::file([
            ['audio', 'en', 'A', ['default'], 8, 'DTS'],
            ['audio', 'ja', 'B', [], 6, 'AC-3'],
            ['audio', 'ja', 'C', [], 2, 'AAC'],
            ['audio', 'ja', 'D', [], 8, 'MLP FBA'],
        ]);
        $recipes = new TrackRecipes();
        $audio = static fn(string $id): array => TrackRecipes::kept($recipes->compile($file, self::template($id)['config']), StreamKind::Audio);

        self::assertSame(['ja D *', 'ja B', 'ja C', 'en A'], $audio('best-audio-first'));
        self::assertSame(['ja C *', 'ja B', 'ja D', 'en A'], $audio('stereo-first'));
        self::assertSame(['ja B *', 'ja C', 'ja D', 'en A'], $audio('compatible-audio-first'));
    }

    /** A file none of the names match keeps its tracks. */
    public function testAFileNothingMatchesKeepsItsTracks(): void
    {
        $file = TrackRecipes::file([['audio', 'ko', 'Korean', ['default']], ['audio', 'zh', ''], ['text', 'ko', ''], ['text', 'zh', '']], 'th');
        foreach (['anime-japanese-english-only', 'original-english-only', 'english-subtitles-only', 'remove-commentary'] as $id) {
            $preview = (new TrackRecipes())->compile($file, self::template($id)['config']);
            self::assertCount(count($preview->tracks), $preview->keptTracks(), $id);
        }
        $onlyCommentary = TrackRecipes::file([['audio', 'en', 'Commentary', ['default']]]);
        self::assertSame(['en Commentary *'], TrackRecipes::kept((new TrackRecipes())->compile($onlyCommentary, self::template('remove-commentary')['config']), StreamKind::Audio));
    }

    /** A list that would keep only commentary matches none, so the main audio stays. */
    public function testATemplateNeverKeepsCommentaryAlone(): void
    {
        $file = TrackRecipes::file([['audio', 'ko', 'Korean', ['default']], ['audio', 'en', 'Commentary'], ['text', 'ko', 'Korean'], ['text', 'en', 'Commentary']], 'th');
        foreach (['anime-japanese-english-only', 'original-english-only', 'english-subtitles-only'] as $id) {
            $preview = (new TrackRecipes())->compile($file, self::template($id)['config']);
            self::assertSame(['ko Korean *', 'en Commentary'], TrackRecipes::kept($preview, StreamKind::Audio), $id);
            self::assertCount(2, TrackRecipes::kept($preview, StreamKind::Text), $id);
        }
    }

    /** Forced audio stays the default, and commentary and audio description never take its place. */
    #[DataProvider('ids')]
    public function testATemplateThatOrdersTracksStartsWithAMainOne(string $id): void
    {
        $config = self::template($id)['config'];
        $state = TrackPresetFormMapper::state($config);
        $file = TrackRecipes::file([
            ['audio', 'en', 'Commentary', [], 1],
            ['audio', 'en', 'Audio Description', [], 2],
            ['audio', 'ja', 'Main', ['default', 'forced'], 6],
            ['text', 'en', 'Commentary'],
            ['text', 'en', 'SDH Commentary'],
            ['text', 'fr', 'Main'],
        ]);
        $preview = (new TrackRecipes())->compile($file, $config);
        if ($state['audio']['order']['mode'] === 'sort') {
            self::assertSame(['ja Main *', 'en Audio Description', 'en Commentary'], TrackRecipes::kept($preview, StreamKind::Audio));
            self::assertStringContainsString('ommentary and audio description come last', self::template($id)['description']);
        }
        if ($state['text']['order']['mode'] === 'sort') {
            $subtitles = TrackRecipes::kept($preview, StreamKind::Text);
            self::assertSame('fr Main *', $subtitles[0]);
            self::assertCount(3, $subtitles);
        }
        self::assertNotEmpty(TrackRecipes::kept($preview, StreamKind::Audio));
    }

    /**
     * The templates whose Order sorts subtitles.
     *
     * @return array<string, array{0: string}>
     */
    public static function subtitleOrders(): array
    {
        return array_filter(
            self::ids(),
            static fn(array $id): bool => TrackPresetFormMapper::state(self::template($id[0])['config'])['text']['order']['mode'] === 'sort',
        );
    }

    /**
     * A forced subtitle such as Signs comes before every other subtitle whatever its language,
     * the forced ones keep the template's language order among themselves, and the description
     * says that forced subtitles come first.
     */
    #[DataProvider('subtitleOrders')]
    public function testATemplateThatOrdersSubtitlesPutsEveryForcedOneFirst(string $id): void
    {
        $file = TrackRecipes::file([
            ['audio', 'ja', '', ['default']],
            ['text', 'es', '', ['default']],
            ['text', 'en', 'Dialogue'],
            ['text', 'ja', 'Signs'],
            ['text', 'en', 'SDH'],
            ['text', 'en', 'Songs'],
            ['text', 'und', 'Full'],
            ['text', 'es', 'Forced'],
            ['text', 'en', 'Commentary'],
        ]);
        $template = self::template($id);
        $subtitles = TrackRecipes::kept((new TrackRecipes())->compile($file, $template['config']), StreamKind::Text);
        $forced = array_values(array_filter($subtitles, static fn(string $track): bool => preg_match('/\b(Signs|Songs|Forced)\b/', $track) === 1));

        self::assertNotSame([], $forced);
        self::assertSame($forced, array_slice($subtitles, 0, count($forced)), 'Every forced subtitle comes before every other one.');
        self::assertSame('en Songs', $forced[0], 'The forced subtitles keep the language order of the template.');
        self::assertMatchesRegularExpression('/forced subtitles such as Signs (come )?first/i', $template['description']);
    }

    /**
     * Moving the forced subtitles first changes no default and no order of the other subtitles,
     * because Default Track passes a forced subtitle by and the other rules still decide the
     * rest. Each file of a seeded sample is compiled with the template and with the form it had
     * just before the move, the second of the six templates' three earlier forms, because the
     * first also differs in where commentary goes and the third differs from the present form
     * only by `enm` beside `en`, which no file of the sample carries.
     */
    public function testAnEarlierFormOfATemplateGivesTheSameDefaultSubtitle(): void
    {
        $recipes = new TrackRecipes();
        $pool = [
            ['en', ''], ['en', 'Signs'], ['en', 'Songs'], ['en', 'SDH'], ['en', 'Forced'], ['en', 'Commentary'],
            ['ja', ''], ['ja', 'Signs'], ['es', ''], ['es', 'Forced'], ['und', 'Full'], ['fr', 'SDH'],
        ];
        mt_srand(20261129);
        $compared = 0;
        // Step 352 keeps every form each template had, the present one first and the earlier ones oldest first.
        $templates = json_decode(Cast::toString((new \ReflectionClassConstant(V352TrackAndStarterCopiesFollowTheirTemplate::class, 'TRACKS'))->getValue()), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($templates);
        foreach ($templates as $id => $template) {
            $forms = array_slice(Cast::toList(Cast::toStringKeyedArray($template)['forms'] ?? []), 1);
            if (count($forms) < 3) {
                continue;
            }
            $current = self::template(Cast::toString($id))['config'];
            foreach ([Cast::toStringKeyedArray($forms[1])] as $form) {
                for ($sample = 0; $sample < 300; $sample++) {
                    $tracks = [['audio', 'ja', '', ['default']]];
                    for ($count = mt_rand(1, 6); $count > 0; $count--) {
                        [$language, $title] = $pool[mt_rand(0, count($pool) - 1)];
                        $tracks[] = ['text', $language, $title, array_keys(array_filter(['default' => mt_rand(0, 3) === 0, 'forced' => mt_rand(0, 4) === 0]))];
                    }
                    $file = TrackRecipes::file($tracks, mt_rand(0, 1) === 0 ? 'ja' : 'en');
                    $before = self::subtitleOutcome($recipes->compile($file, Cast::toStringKeyedArray($form['recipe'])));
                    $after = self::subtitleOutcome($recipes->compile($file, $current));
                    self::assertSame($before, $after, $id . ' on ' . Json::encodeValue($tracks));
                    $compared++;
                }
            }
        }
        self::assertSame(6 * 300, $compared);
    }

    /**
     * A template that keeps or orders English lists `enm`, Middle English, beside `en`, because some
     * release writers tag English tracks with it and `en` does not cover it. English Subtitles Only
     * keeps an `enm` subtitle and removes a German one, and the template written for German keeps the
     * German subtitle alone, as `en` and `enm` both take German.
     */
    public function testATemplateOnEnglishKeepsMiddleEnglishAndAnotherLanguageTakesBoth(): void
    {
        // Fill Missing Languages writes en into a track with no language, and keeps or orders nothing.
        foreach (glob(self::DIR . '/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            $languages = TrackTemplateLanguage::languages(self::template($id)['config']);
            self::assertSame(in_array('en', $languages, true) && $id !== 'fill-missing-languages', in_array('enm', $languages, true), $id);
        }
        $file = TrackRecipes::file([
            ['audio', 'en', '', ['default']],
            ['text', 'enm', 'Full'],
            ['text', 'de', 'Full'],
            ['text', 'eng', 'SDH'],
        ]);
        $recipes = new TrackRecipes();
        $template = self::template('english-subtitles-only');
        self::assertSame(['enm Full', 'eng SDH'], TrackRecipes::kept($recipes->compile($file, $template['config']), StreamKind::Text));

        $german = Cast::toStringKeyedArray(TrackTemplateLanguage::in($template, 'de', 'German')['config']);
        self::assertSame(['de'], TrackTemplateLanguage::languages($german));
        self::assertSame(['de Full'], TrackRecipes::kept($recipes->compile($file, $german), StreamKind::Text));
    }

    /**
     * The default subtitle and the order of the subtitles that are not forced, by stream order.
     *
     * @return array{default: int|null, others: list<int>}
     */
    private static function subtitleOutcome(\App\Tasks\TrackEdit\Compiler\TrackCompilationPreview $preview): array
    {
        $default = null;
        $others = [];
        foreach ($preview->keptTracks() as $track) {
            if ($track->source->streamKind !== StreamKind::Text) {
                continue;
            }
            if ($track->projectedFlag('default') === true) {
                $default = $track->source->streamOrder;
            }
            if ($track->projectedFlag('forced') !== true) {
                $others[] = $track->source->streamOrder;
            }
        }

        return ['default' => $default, 'others' => $others];
    }

    private static function mixedFile(): TrackFileSnapshot
    {
        return TrackRecipes::file([
            ['audio', 'es', '', ['default'], 2],
            ['audio', 'en', '', [], 6, 'AC-3'],
            ['audio', 'en', 'Commentary', [], 2],
            ['audio', 'ja', '', [], 2, 'FLAC'],
            ['text', 'en', 'Signs', ['default']],
            ['text', 'es', ''],
            ['text', 'en', 'SDH'],
            ['text', 'en', 'Dialogue'],
            ['text', 'und', 'Full'],
            ['text', 'es', 'Forced'],
        ]);
    }

    /** @return array<string, TrackFileSnapshot> */
    private static function files(): array
    {
        return [
            'mixed' => self::mixedFile(),
            'a video title' => self::withVideoTitle(),
            'signs and songs' => TrackRecipes::file([['audio', 'ja', '', ['default']], ['text', 'en', 'Signs'], ['text', 'en', 'Songs'], ['text', 'en', 'S&S'], ['text', 'en', 'Full [CC]'], ['text', 'en', 'Honorifics', ['default']]]),
            'audio description' => TrackRecipes::file([['audio', 'en', 'Audio Description', [], 2], ['audio', 'en', 'English', ['default'], 6], ['audio', 'fr', 'Commentaire', ['commentary'], 2], ['text', 'pt-BR', 'Brazilian'], ['text', 'pt-PT', 'European']], 'en'),
            'no language' => TrackRecipes::file([['audio', 'und', 'English 5.1', ['default'], 6], ['audio', 'und', 'Director Commentary'], ['text', 'und', 'Greek'], ['text', 'und', 'English SDH']], 'und'),
            'forced and default' => TrackRecipes::file([['audio', 'zh', 'Chinese', ['default', 'forced'], 2], ['text', 'en', 'English', ['default', 'forced']]], 'zh'),
        ];
    }

    private static function withVideoTitle(): TrackFileSnapshot
    {
        $file = TrackRecipes::file([['audio', 'ja', 'x', ['default']], ['text', 'en', '']]);
        $video = $file->tracks[0];
        $titled = new \App\Tasks\TrackEdit\TrackSnapshot($video->uid, $video->streamKind, 0, 0, 'und', 'und', 'Encoded by a group', 'HEVC', null, '', '', $video->flags);

        return \App\Tasks\TrackEdit\TrackFileSnapshotFactory::create(1, $file->path, $file->container, $file->originalLanguage, [$titled, ...array_slice($file->tracks, 1)], []);
    }

    /** @return TrackTemplateFile */
    private static function template(string $id): array
    {
        $raw = file_get_contents(self::DIR . '/' . $id . '.json');
        self::assertIsString($raw);
        $decoded = Cast::toStringKeyedArray(Json::decodeValue($raw, $error));
        self::assertNull($error);

        return [
            'id' => $id,
            'name' => Cast::toString($decoded['name'] ?? ''),
            'category' => Cast::toString($decoded['category'] ?? ''),
            'description' => Cast::toString($decoded['description'] ?? ''),
            'keywords' => array_map(Cast::toString(...), Cast::toList($decoded['keywords'] ?? null)),
            'preset_type' => Cast::toString($decoded['preset_type'] ?? ''),
            'config' => Cast::toStringKeyedArray($decoded['config'] ?? null),
        ];
    }
}
