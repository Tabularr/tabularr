<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Plans;

use App\Tasks\Plans\TrackEditEntry;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagEdit;
use App\Tasks\TrackEdit\TrackSourceMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\PlanSource;

final class TrackEditPlanTest extends TestCase
{
    /**
 * @param list<array<string, mixed>> $tracks
 * @return array<string, mixed>
 */
    private function plan(array $tracks): array
    {
        return [
            'version' => 2,
            'entries' => [[
                'media_file_id' => 1,
                'path'          => 'D:/m/movie.mkv',
                'container'     => 'mkv',
                'tracks'        => $tracks,
                'source'        => PlanSource::ofTracks($tracks),
            ]],
        ];
    }

    /**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private function track(string $kind, int $order, array $overrides = []): array
    {
        return array_merge([
            'source_stream_order' => $order,
            'uid'                 => (string) ($order + 100),
            'stream_kind'         => $kind,
            'language_edit'       => 'en',
            'title_edit'          => ['operation' => 'leave'],
            'flags'               => [],
        ], $overrides);
    }

    public function testReadsEveryTrackThePlanWasMadeFrom(): void
    {
        $withSource = fn(mixed $source): array => ['version' => 2, 'entries' => [[
            'media_file_id' => 1, 'path' => 'D:/m/movie.mkv', 'container' => 'mkv', 'tracks' => [$this->track('video', 0)], 'source' => $source,
        ]]];

        $source = TrackEditPlan::fromArray($withSource([
            ['source_stream_order' => 0, 'uid' => '100', 'stream_kind' => 'video', 'language' => 'und', 'title' => '', 'format' => 'AVC', 'channels' => null],
            ['source_stream_order' => 1, 'uid' => null, 'stream_kind' => 'text', 'language' => 'en', 'title' => 'Signs', 'format' => 'UTF-8', 'channels' => null],
        ]))->getValue()->entries()[0]->source;

        self::assertSame([
            ['source_stream_order' => 0, 'uid' => '100', 'stream_kind' => 'video', 'language' => 'und', 'title' => '', 'format' => 'AVC', 'channels' => null],
            ['source_stream_order' => 1, 'uid' => '', 'stream_kind' => 'text', 'language' => 'en', 'title' => 'Signs', 'format' => 'UTF-8', 'channels' => null],
        ], array_map(static fn(TrackSourceRef $track): array => $track->toArray(), $source));

        foreach (['junk', [['source_stream_order' => -1, 'stream_kind' => 'text']], [['source_stream_order' => 1, 'stream_kind' => 'menu']]] as $bad) {
            self::assertTrue(TrackEditPlan::fromArray($withSource($bad))->isInvalidArgumentFailure());
        }
    }

    public function testAcceptsValidPlan(): void
    {
        $result = TrackEditPlan::fromArray($this->plan([
            $this->track('video', 0),
            $this->track('audio', 1, [
                'title_edit' => ['operation' => 'set', 'value' => 'English 5.1'],
                'flags' => ['default' => 'on'],
            ]),
            $this->track('text', 2, ['flags' => ['forced' => 'on']]),
        ]));

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(TrackEditPlan::class, $plan);
        $entry = $plan->entries()[0];
        self::assertInstanceOf(TrackEditEntry::class, $entry);
        self::assertCount(3, $entry->tracks);
        self::assertSame(StreamKind::Video, $entry->tracks[0]->streamKind);
        self::assertSame('English 5.1', $entry->tracks[1]->titleEdit->value);
        self::assertSame(TrackFlagEdit::On, $entry->tracks[1]->flags['default']);
        self::assertSame(TrackFlagEdit::On, $entry->tracks[2]->flags['forced']);
        self::assertSame(['D:/m/movie.mkv'], $plan->targetPaths());
    }

    /** A repeat check the launch left on an entry reads back as it was written, and a broken one is refused. */
    public function testReadsTheRepeatCheckOfAnEntry(): void
    {
        $withCheck = function (mixed $check): array {
            $plan = $this->plan([$this->track('video', 0)]);
            $entries = $plan['entries'];
            self::assertIsArray($entries);
            self::assertIsArray($entries[0]);
            $entries[0]['repeat_check'] = $check;
            $plan['entries'] = $entries;

            return $plan;
        };

        $check = TrackEditPlan::fromArray($withCheck(['preset_key' => 'k', 'presets' => ['Flip default'], 'original_language' => 'ja']))->getValue()->entries()[0]->repeatCheck;

        self::assertSame(['preset_key' => 'k', 'presets' => ['Flip default'], 'original_language' => 'ja'], $check?->toArray());
        self::assertNull(TrackEditPlan::fromArray($this->plan([$this->track('video', 0)]))->getValue()->entries()[0]->repeatCheck);
        foreach (['junk', ['preset_key' => '', 'presets' => ['A']], ['preset_key' => 'k', 'presets' => []], ['preset_key' => 'k', 'presets' => ['A'], 'original_language' => 3]] as $bad) {
            self::assertTrue(TrackEditPlan::fromArray($withCheck($bad))->isInvalidArgumentFailure());
        }
    }

    public function testRejectsUnknownStreamKind(): void
    {
        self::assertTrue(TrackEditPlan::fromArray($this->plan([$this->track('holographic', 0)]))->isFailure());
    }

    public function testRejectsUnknownTitleOperation(): void
    {
        self::assertTrue(TrackEditPlan::fromArray($this->plan([
            $this->track('audio', 0, ['title_edit' => ['operation' => 'shout']]),
        ]))->isFailure());
    }

    public function testRejectsEmptyTracks(): void
    {
        self::assertTrue(TrackEditPlan::fromArray($this->plan([]))->isFailure());
    }

    public function testRejectsDuplicateSourceStreamOrders(): void
    {
        self::assertTrue(TrackEditPlan::fromArray($this->plan([
            $this->track('audio', 1),
            $this->track('text', 1),
        ]))->isFailure());
    }

    public function testRejectsVideoDemotion(): void
    {
        self::assertTrue(TrackEditPlan::fromArray($this->plan([
            $this->track('audio', 1),
            $this->track('video', 0),
        ]))->isFailure());
    }

    // -------------------------------------------------------------------------
    // The plan gates EXECUTION, and its input is untrusted JSON - a launch body
    // or a persisted plan_json. Everything below is one arm of one guard: the
    // six tests above proved the happy path and four representative rejections,
    // which left every allowlist loop, every `||` arm, both `??` defaults and
    // both anchors of the language pattern individually deletable, suite green.
    // -------------------------------------------------------------------------

    /**
 * @param array<string, mixed> $plan
 */
    #[DataProvider('rejectedPlans')]
    public function testAMalformedPlanIsRefused(string $why, array $plan): void
    {
        self::assertTrue(TrackEditPlan::fromArray($plan)->isFailure(), $why);
    }

    /**
 * @return iterable<string, array{string, array<string, mixed>}>
 */
    public static function rejectedPlans(): iterable
    {

        // Envelope
        yield 'version 1' => ['v1 is a different plan shape', self::wrap(self::validEntry(), 1)];
        yield 'version 3' => ['v3 does not exist yet', self::wrap(self::validEntry(), 3)];
        yield 'no version' => ['a plan without a version is not a v2 plan', ['entries' => [self::validEntry()]]];
        yield 'no entries key' => ['nothing to execute', ['version' => 2]];
        yield 'entries not a list' => ['a keyed map is not an entry list', ['version' => 2, 'entries' => ['a' => self::validEntry()]]];
        yield 'entries empty' => ['nothing to execute', ['version' => 2, 'entries' => []]];
        yield 'entry not an object' => ['a scalar is not an entry', ['version' => 2, 'entries' => ['nope']]];

        // Entry identity - each arm of the compound guard on its own
        yield 'unknown entry key' => ['an unrecognized key is a malformed plan', self::wrap(self::validEntry(['color' => 'red']))];
        yield 'numeric entry key' => ['a list-shaped entry is not an entry', self::wrap(self::validEntry() + [0 => 'x'])];
        yield 'no media_file_id' => ['identity is required, never defaulted', self::wrap(self::without(self::validEntry(), 'media_file_id'))];
        yield 'media_file_id 0' => ['0 is not a row id', self::wrap(self::validEntry(['media_file_id' => 0]))];
        yield 'no path' => ['a plan entry names its file', self::wrap(self::without(self::validEntry(), 'path'))];
        yield 'empty path' => ['a plan entry names its file', self::wrap(self::validEntry(['path' => '']))];
        yield 'tracks not an array' => ['tracks is a list', self::wrap(self::validEntry(['tracks' => 'all of them']))];
        yield 'tracks not a list' => ['a keyed map is not a track list', self::wrap(self::validEntry(['tracks' => ['a' => self::validTrack()]]))];
        yield 'track not an object' => ['a scalar is not a track', self::wrap(self::validEntry(['tracks' => ['nope']]))];

        // Track identity
        yield 'unknown track key' => ['an unrecognized key is a malformed plan', self::withTrack(['bitrate' => 1])];
        yield 'no source_stream_order' => [
            'the source stream is never defaulted',
            self::wrap(self::validEntry(['tracks' => [self::without(self::validTrack(), 'source_stream_order')]])),
        ];
        yield 'negative source_stream_order' => ['a stream order is an index', self::withTrack(['source_stream_order' => -1])];

        // language_edit - anchored, and only checked when present
        yield 'language with a prefix' => ['the pattern is anchored at the start', self::withTrack(['language_edit' => '!!en'])];
        yield 'language with a suffix' => ['the pattern is anchored at the end', self::withTrack(['language_edit' => 'en!!'])];
        yield 'language not a code' => ['four letters is not an ISO code', self::withTrack(['language_edit' => 'zzzz'])];
        yield 'language not a string' => ['a number is not a language', self::withTrack(['language_edit' => 42])];

        // title_edit
        yield 'title_edit not an object' => ['title_edit is an object', self::withTrack(['title_edit' => 'set it'])];
        yield 'unknown title_edit key' => [
            'an unrecognized key is a malformed plan',
            self::withTrack(['title_edit' => ['operation' => 'leave', 'case' => 'upper']]),
        ];
        yield 'set without value' => ['set states what to set', self::withTrack(['title_edit' => ['operation' => 'set']])];
        yield 'append without value' => ['append states what to append', self::withTrack(['title_edit' => ['operation' => 'append_if_missing']])];
        yield 'prepend without value' => ['prepend states what to prepend', self::withTrack(['title_edit' => ['operation' => 'prepend_if_missing']])];
        yield 'regex without pattern' => [
            'a replace states its pattern',
            self::withTrack(['title_edit' => ['operation' => 'regex_replace', 'replacement' => 'x']]),
        ];
        yield 'regex without replacement' => [
            'a replace states its replacement',
            self::withTrack(['title_edit' => ['operation' => 'regex_replace', 'pattern' => 'a']]),
        ];
        yield 'regex with unknown flags' => [
            'only i and u are allowed',
            self::withTrack(['title_edit' => ['operation' => 'regex_replace', 'pattern' => 'a', 'replacement' => 'b', 'flags' => 'x']]),
        ];
        yield 'unparseable pattern' => [
            'an invalid regex would fatal at execution',
            self::withTrack(['title_edit' => ['operation' => 'regex_replace', 'pattern' => '(unclosed', 'replacement' => 'b']]),
        ];

        // flags
        yield 'flags not an object' => ['flags is an object', self::withTrack(['flags' => 'default'])];
        yield 'unknown flag' => ['an unrecognized flag is a malformed plan', self::withTrack(['flags' => ['glorious' => 'on']])];
        yield 'unknown flag edit' => ['a flag is leave/on/off', self::withTrack(['flags' => ['default' => 'maybe']])];

        // preset_skip
        yield 'preset skip not an object' => ['a skip names its reason and its kind', self::wrap(self::validEntry(['preset_skip' => 'file_skipped']))];
        yield 'preset skip of a note that skips nothing' => ['only two notes skip a file', self::wrap(self::validEntry(['preset_skip' => ['code' => 'minimum_kept', 'kind' => 'audio']]))];
        yield 'preset skip with no kind' => ['a skip names its kind', self::wrap(self::validEntry(['preset_skip' => ['code' => 'file_skipped']]))];
        yield 'preset skip of an unknown kind' => ['a kind is video, audio, or text', self::wrap(self::validEntry(['preset_skip' => ['code' => 'mp4_without_default', 'kind' => 'menu']]))];
    }

    /** A file a preset skips is in the plan with the reason the preset gave, which the run reads back. */
    public function testAPlanEntryCarriesTheReasonAPresetSkippedTheFile(): void
    {
        $entries = TrackEditPlan::fromArray(self::wrap(self::validEntry(['preset_skip' => ['code' => 'mp4_without_default', 'kind' => 'text']])))->getValue()->entries();

        self::assertSame(['code' => 'mp4_without_default', 'kind' => 'text'], $entries[0]->presetSkip?->toArray());
        self::assertNull(TrackEditPlan::fromArray(self::wrap(self::validEntry()))->getValue()->entries()[0]->presetSkip, 'a file the presets edit has none');
    }

    /**
 * The other half of every guard above: the fields that are OPTIONAL must stay
 * optional, or the table would pass just as well against a validator that
 * refused everything.
 */
    public function testTheOptionalTrackFieldsStayOptional(): void
    {
        $result = TrackEditPlan::fromArray($this->plan([
            $this->track('video', 0, ['language_edit' => null]),
            self::without($this->track('audio', 1), 'language_edit'),
            self::without($this->track('text', 2), 'uid'),
        ]));

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
        $plan = $result->getValue();
        self::assertInstanceOf(TrackEditPlan::class, $plan);
        $entry = $plan->entries()[0];
        self::assertInstanceOf(TrackEditEntry::class, $entry);
        self::assertNull($entry->tracks[0]->languageEdit, 'an explicit null language is "leave it alone"');
        self::assertNull($entry->tracks[1]->languageEdit, 'an absent language is "leave it alone"');
        self::assertNull($entry->tracks[2]->uid, 'an absent uid is null, not the string ""');
        self::assertSame('101', $entry->tracks[1]->uid, 'a stated uid is carried through verbatim');
    }

    /**
 * The container is lowercased on the way in - it selects the muxer
 * downstream, and 'MKV' out of a hand-written plan must not read as some
 * other container.
 */
    public function testTheContainerIsNormalizedToLowerCase(): void
    {
        $result = TrackEditPlan::fromArray(self::wrap(self::validEntry(['container' => 'MKV'])));

        self::assertTrue($result->isSuccess());
        $plan = $result->getValue();
        self::assertInstanceOf(TrackEditPlan::class, $plan);
        $entry = $plan->entries()[0];
        self::assertInstanceOf(TrackEditEntry::class, $entry);
        self::assertSame('mkv', $entry->container);
    }

    /**
 * The validity probe wraps the pattern in `~`, so a pattern containing one is
 * escaped first. Drop that escaping and this legal plan reads as an invalid
 * regex and is refused at launch.
 */
    public function testATitlePatternMayContainTheRegexDelimiter(): void
    {
        $result = TrackEditPlan::fromArray($this->plan([
            $this->track('audio', 0, [
                'title_edit' => ['operation' => 'regex_replace', 'pattern' => 'a~b', 'replacement' => 'c', 'flags' => 'iu'],
            ]),
        ]));

        self::assertTrue($result->isSuccess(), (string) $result->getMessage());
    }

    /**
 * One well-formed entry, with any field replaced.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private static function validEntry(array $overrides = []): array
    {
        return array_merge([
            'media_file_id' => 1,
            'path'          => 'D:/m/movie.mkv',
            'container'     => 'mkv',
            'tracks'        => [self::validTrack()],
            'source'        => PlanSource::ofTracks([self::validTrack()]),
        ], $overrides);
    }

    /**
 * The entry key type is deliberately wide: one of the rejection cases is an
 * entry that carries an integer key, which the validator must refuse.
 *
 * @param array<array-key, mixed> $entry
 * @return array<string, mixed>
 */
    private static function wrap(array $entry, int $version = 2): array
    {
        return ['version' => $version, 'entries' => [$entry]];
    }

    /**
 * A whole plan whose single entry carries a single track with $overrides.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private static function withTrack(array $overrides): array
    {
        return self::wrap(self::validEntry(['tracks' => [self::validTrack($overrides)]]));
    }

    /**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
    private static function validTrack(array $overrides = []): array
    {
        return array_merge([
            'source_stream_order' => 0,
            'uid'                 => '100',
            'stream_kind'         => 'video',
            'language_edit'       => 'en',
            'title_edit'          => ['operation' => 'leave'],
            'flags'               => [],
        ], $overrides);
    }

    /**
 * @param array<string, mixed> $array
 * @return array<string, mixed>
 */
    private static function without(array $array, string $key): array
    {
        unset($array[$key]);
        return $array;
    }

    /** A plan of before the source tracks, queued or retried, is refused whole. */
    public function testAPlanThatDoesNotListItsSourceTracksIsRefused(): void
    {
        $plan = $this->plan([$this->track('video', 0)]);
        $listed = $plan['entries'];
        self::assertIsArray($listed);
        $without = $listed[0];
        self::assertIsArray($without);
        unset($without['source']);

        $refused = TrackEditPlan::fromArray(['version' => 2, 'entries' => [...$listed, $without]]);

        self::assertSame([false, TrackSourceMatcher::NO_SOURCE], [$refused->isSuccess(), $refused->getMessage()]);
        self::assertTrue(TrackEditPlan::fromArray($plan)->isSuccess());
        self::assertTrue(TrackEditPlan::forDiagnosis(['version' => 2, 'entries' => [$without]])->isSuccess(), 'A diagnosis writes nothing.');
    }
}
