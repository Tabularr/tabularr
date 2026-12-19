<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ReleaseFile;
use App\Updates\Release;
use App\Updates\UpdateManifest;
use App\Updates\UpdateManifestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The parser is the trust boundary for the whole update feature.
 *
 * Everything downstream of it. The card, the "update available" dot, and ultimately an
 * elevated unattended installer. Acts on what this returns. So the cases that matter most
 * here are the *refusals*: a feed that is malformed, hostile, or simply newer than this
 * build must produce nothing rather than something plausible.
 */
final class UpdateManifestParserTest extends TestCase
{
    private UpdateManifestParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new UpdateManifestParser();
    }

    /**
 * One channel entry, as a well-behaved publisher writes it. Every case below takes
 * this and breaks exactly one thing in it.
 *
 * @param array<string, mixed>|null $windows Replaces the artifact block; null omits it.
 * @return array<string, mixed>
 */
    private function betaChannel(?array $windows = null, string $notesUrl = 'https://example.test/releases/v0.2.0-beta'): array
    {
        return [
            'version'   => '0.2.0-beta',
            'released'  => '2026-09-01',
            'notes_url' => $notesUrl,
            'files'     => ['windows' => $windows ?? [
                'url'    => 'https://example.test/Tabularr-setup.exe',
                'sha256' => self::VALID_SHA256,
                'size'   => 47_185_920,
            ]],
        ];
    }

    private const string VALID_SHA256 = 'abababababababababababababababababababababababababababababababab';

    /**
 * @param array<string, array<string, mixed>> $channels
 * @return Result<UpdateManifest|null>
 */
    private function parse(array $channels, int $schema = 1): Result
    {
        return $this->parser->parse((string) json_encode(['schema' => $schema, 'channels' => $channels]));
    }

    /**
 * Parse and unwrap, asserting success on the way. So a case about what a manifest
 * *says* can never silently become a case about a manifest that failed to parse.
 *
 * @param array<string, array<string, mixed>> $channels
 */
    private function parsedManifest(array $channels): UpdateManifest
    {
        $result = $this->parse($channels);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $manifest = $result->getValue();
        self::assertInstanceOf(UpdateManifest::class, $manifest);

        return $manifest;
    }

    /** @param array<string, array<string, mixed>> $channels */
    private function betaRelease(array $channels): Release
    {
        $release = $this->parsedManifest($channels)->forChannel('beta');
        self::assertInstanceOf(Release::class, $release);

        return $release;
    }

    public function testAWellFormedFeedParses(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel()]);

        self::assertSame('0.2.0-beta', $release->version);
        self::assertSame('2026-09-01', $release->releasedOn);
        self::assertNotNull($release->file(ReleaseFile::Windows));
        self::assertSame(47_185_920, $release->file(ReleaseFile::Windows)->bytes);
        self::assertSame(self::VALID_SHA256, $release->file(ReleaseFile::Windows)->sha256);
    }

    public function testAnUnknownChannelIsNullRatherThanAnError(): void
    {
        $manifest = $this->parsedManifest(['beta' => $this->betaChannel()]);

        // A real question with a real answer: someone pinned to `stable` before 1.0 exists.
        self::assertNull($manifest->forChannel('stable'));
        self::assertSame(['beta'], $manifest->channels());
    }

    /**
 * A newer schema is refused by name.
 *
 * This is the escape hatch that makes the format changeable at all: installs in the
 * field run whatever parser shipped with them, so guessing at an unknown document
 * shape would break every existing install on the day the format moves.
 */
    public function testAFutureSchemaIsRefused(): void
    {
        $result = $this->parse(['beta' => $this->betaChannel()], 2);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The update feed is in format 2, which is newer than the format 1 that this version of Tabularr reads, '
            . 'so no update is offered. Update Tabularr the way it was installed, and the newer version reads this feed.',
            $result->getMessage(),
        );
    }

    /**
     * An older format is the feed's fault, so the message does not send the reader to update
     * Tabularr, which would not help.
     */
    public function testAnOlderSchemaIsRefusedWithoutAskingForAnUpdate(): void
    {
        $result = $this->parse(['beta' => $this->betaChannel()], -1);

        self::assertTrue($result->isFailure());
        self::assertSame(
            'The update feed is in format -1, which is older than the format 1 that this version of Tabularr reads, so no update is offered.',
            $result->getMessage(),
        );
    }

    public function testAMissingSchemaIsRefused(): void
    {
        $result = $this->parser->parse('{"channels":{}}');

        self::assertTrue($result->isFailure());
        self::assertSame('The update feed does not say which format it is in, so no update is offered.', $result->getMessage());
    }

    public function testMalformedJsonIsRefused(): void
    {
        $result = $this->parser->parse('{ this is not json');

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('not valid JSON', $result->getMessage());
    }

    public function testAnEmptyBodyIsRefused(): void
    {
        self::assertTrue($this->parser->parse('   ')->isFailure());
    }

    /** A feed with no list of channels is refused, and one whose list is empty has nothing to offer. */
    public function testAFeedWithNoListOfChannelsIsRefused(): void
    {
        $missing = $this->parser->parse('{"schema":1}');

        self::assertTrue($missing->isFailure());
        self::assertStringContainsString('no list of channels', $missing->getMessage());
        self::assertTrue($this->parser->parse('{"schema":1,"channels":"beta"}')->isFailure());
    }

    /**
 * The most important refusal in this file.
 *
 * A URL with no usable hash is the dangerous shape: complete enough to download, with
 * nothing to check the result against. The release is still announced. The user learns
 * a new version exists. But there is no artifact, so no button and nothing to run.
 *
 * @param array<string, mixed> $windows
 */
    #[DataProvider('unusableArtifactProvider')]
    public function testAnArtifactThatCannotBeVerifiedIsDropped(array $windows, string $why): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel($windows)]);

        self::assertSame('0.2.0-beta', $release->version, 'The version is still announced.');
        self::assertNull($release->file(ReleaseFile::Windows), $why);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unusableArtifactProvider(): array
    {
        $url = 'https://example.test/setup.exe';
        $sha = self::VALID_SHA256;

        return [
            'no hash at all' => [
                ['url' => $url, 'size' => 100],
                'A URL with no hash must never become a download.',
            ],
            'empty hash' => [
                ['url' => $url, 'sha256' => '', 'size' => 100],
                'An empty hash is not a hash.',
            ],
            'truncated hash' => [
                ['url' => $url, 'sha256' => substr($sha, 0, 32), 'size' => 100],
                'A half-length hash is a copy-paste accident, not a shorter algorithm.',
            ],
            'non-hex hash' => [
                ['url' => $url, 'sha256' => str_repeat('zz', 32), 'size' => 100],
                'Hex only — anything else is a placeholder.',
            ],
            'plain http url' => [
                ['url' => 'http://example.test/setup.exe', 'sha256' => $sha, 'size' => 100],
                'HTTPS only: the hash is worthless if the transport can be rewritten.',
            ],
            'no url' => [
                ['sha256' => $sha, 'size' => 100],
                'Nothing to fetch.',
            ],
            'zero size' => [
                ['url' => $url, 'sha256' => $sha, 'size' => 0],
                'A zero-byte installer is not one.',
            ],
            'absurd size' => [
                ['url' => $url, 'sha256' => $sha, 'size' => 999_999_999_999],
                'The size becomes the downloader transfer cap; an absurd one bounds nothing.',
            ],
        ];
    }

    public function testAnUppercaseHashIsNormalized(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel([
            'url'    => 'https://example.test/setup.exe',
            'sha256' => strtoupper(self::VALID_SHA256),
            'size'   => 100,
        ])]);

        // Compared against hash_file() output, which is lower-case; an uppercase pin would
        // otherwise fail every install with a hash mismatch that is not one.
        self::assertNotNull($release->file(ReleaseFile::Windows));
        self::assertSame(self::VALID_SHA256, $release->file(ReleaseFile::Windows)->sha256);
    }

    public function testAPlainHttpNotesUrlIsDroppedRatherThanRendered(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel(null, 'http://example.test/notes')]);

        // Not fatal. But it must not reach the card as something to click.
        self::assertSame('', $release->notesUrl);
    }

    /** One broken channel must not take out the one this installation is on. */
    public function testABrokenChannelIsDroppedNotFatal(): void
    {
        $manifest = $this->parsedManifest([
            'beta'    => $this->betaChannel(),
            'nightly' => ['released' => '2026-09-02'],   // no version
        ]);

        self::assertSame(['beta'], $manifest->channels());
        self::assertNotNull($manifest->forChannel('beta'));
    }

    public function testAFeedWhoseEveryChannelIsBrokenIsRefused(): void
    {
        self::assertTrue($this->parse(['beta' => ['released' => '2026-09-01']])->isFailure());
    }

    public function testAReleaseWithNoFilesStillAnnounces(): void
    {
        $channel = $this->betaChannel();
        unset($channel['files']);

        $release = $this->betaRelease(['beta' => $channel]);

        // How a .deb or Docker install learns there is something to upgrade to.
        self::assertSame('0.2.0-beta', $release->version);
        self::assertNull($release->file(ReleaseFile::Windows));
    }
    /**
 * THE HTTPS PIN IS CASE-INSENSITIVE, BECAUSE URI SCHEMES ARE.
 *
 * RFC 3986 §3.1 makes the scheme case-insensitive, and `HTTPS://host/setup.exe` is a
 * perfectly ordinary way for a feed to be written. Comparing the raw string against
 * the lower-case literal drops it. Silently, into the "no artifact" branch. So the
 * release is announced with no download and the operator is told nothing about why.
 * `testAPlainHttpNotesUrlIsDroppedRatherThanRendered()` and the `plain http url`
 * provider row only exercise the pin's other side.
 *
 * Kills `UpdateManifestParser.php:193:UnwrapStrToLower`.
 */
    public function testAnUppercaseHttpsSchemeIsStillHttps(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel([
            'url'    => 'HTTPS://example.test/setup.exe',
            'sha256' => self::VALID_SHA256,
            'size'   => 100,
        ], 'HTTPS://example.test/notes')]);

        self::assertNotNull($release->file(ReleaseFile::Windows), 'An uppercase scheme is still HTTPS.');
        self::assertSame('HTTPS://example.test/setup.exe', $release->file(ReleaseFile::Windows)->url);
        self::assertSame('HTTPS://example.test/notes', $release->notesUrl);
    }

    /**
 * ...and both URL fields are trimmed before the pin is applied. A feed with a newline
 * after the value. A hand-edited JSON, or a generator that pretty-printed a string.
 * Would otherwise fail `str_starts_with()` on its leading whitespace and lose the
 * artifact.
 *
 * Kills `UpdateManifestParser.php:191:UnwrapTrim` and `:169:UnwrapTrim` (the hash's
 * own padding, which decides a strict length check).
 */
    public function testPaddedUrlsAndHashesAreTrimmedBeforeTheyAreJudged(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel([
            'url'    => "  https://example.test/setup.exe\n",
            'sha256' => ' ' . self::VALID_SHA256 . " \t",
            'size'   => 100,
        ], '  https://example.test/notes  ')]);

        self::assertNotNull($release->file(ReleaseFile::Windows));
        self::assertSame('https://example.test/setup.exe', $release->file(ReleaseFile::Windows)->url);
        self::assertSame(self::VALID_SHA256, $release->file(ReleaseFile::Windows)->sha256);
        self::assertSame('https://example.test/notes', $release->notesUrl);
    }

    /**
 * The version and the release date get the same treatment, and the version is the one
 * that matters: it is compared against the running build to decide whether an update
 * exists, and `" 0.2.0-beta"` is not a version anything can compare.
 *
 * Kills `UpdateManifestParser.php:139:UnwrapTrim` and `:147:UnwrapTrim`.
 */
    public function testThePaddedVersionAndReleaseDateAreTrimmed(): void
    {
        $manifest = $this->parsedManifest(['beta' => [
            'version'  => '  0.2.0-beta  ',
            'released' => "  2026-09-01\n",
        ]]);
        $release = $manifest->forChannel('beta');

        self::assertNotNull($release);
        self::assertSame('0.2.0-beta', $release->version);
        self::assertSame('2026-09-01', $release->releasedOn);
    }

    /**
 * THE ARTIFACT SIZE CAP INCLUDES ITS OWN LIMIT.
 *
 * `absurd size` in the provider is 999 GB. A thousand times the cap, where `>` and
 * `>=` agree. The cap becomes the downloader's transfer limit, so the value AT the
 * cap is the largest installer this app can ever be asked to fetch, and refusing it
 * drops the artifact with no message: the release is announced and the button is
 * simply absent.
 *
 * Kills `UpdateManifestParser.php:175:GreaterThan`.
 */
    public function testAnArtifactOfExactlyTheMaximumSizeIsAccepted(): void
    {
        $cap = 1_073_741_824;

        $atCap = $this->betaRelease(['beta' => $this->betaChannel([
            'url' => 'https://example.test/setup.exe', 'sha256' => self::VALID_SHA256, 'size' => $cap,
        ])]);
        self::assertNotNull($atCap->file(ReleaseFile::Windows), 'Exactly the cap is within it.');
        self::assertSame($cap, $atCap->file(ReleaseFile::Windows)->bytes);

        $overCap = $this->betaRelease(['beta' => $this->betaChannel([
            'url' => 'https://example.test/setup.exe', 'sha256' => self::VALID_SHA256, 'size' => $cap + 1,
        ])]);
        self::assertNull($overCap->file(ReleaseFile::Windows), 'One byte past it is not.');
    }

    /** A publisher that withdrew its only release says so with an empty list, which is an answer. */
    public function testAnEmptyListOfChannelsIsAnAnswer(): void
    {
        foreach (['{"schema":1,"channels":{}}', '{"schema":1,"channels":[]}'] as $feed) {
            $result = $this->parser->parse($feed);
            self::assertTrue($result->isSuccess(), $result->getMessage());
            $manifest = $result->getValue();
            self::assertInstanceOf(UpdateManifest::class, $manifest);
            self::assertSame([], $manifest->channels());
            self::assertNull($manifest->forChannel('beta'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function versionsNobodyPublishes(): iterable
    {
        yield 'a word' => ['latest'];
        yield 'two segments' => ['1.2'];
        yield 'markup' => ['1.2.3<b>'];
        yield 'a line break inside' => ["1.2.3\nx"];
        yield 'a page of text' => ['1.2.3-' . str_repeat('a', 64)];
    }

    /** A version of another shape would never be offered and would still be shown, so its channel is dropped. */
    #[DataProvider('versionsNobodyPublishes')]
    public function testAMalformedVersionDropsItsChannel(string $version): void
    {
        self::assertTrue($this->parse(['beta' => ['version' => $version]])->isFailure());
        self::assertSame(['stable'], $this->parsedManifest(['beta' => ['version' => $version], 'stable' => ['version' => '1.2.3']])->channels());
    }

    /**
     * The card writes a file's URL and name into commands, so a character a shell reads drops the
     * file, and so does a name that is not one of a file of that kind.
     */
    public function testAUrlThatIsNoPlainFileOfItsKindIsDropped(): void
    {
        foreach (['https://example.test/a.deb;reboot', 'https://example.test/..', 'https://example.test/', 'https://example.test/a.rpm', 'https://example.test/.deb', 'https://example.test/-x.deb', 'https://example.test/$(id).deb', 'https://example.test/a b.deb', "https://example.test/a'.deb", 'https://example.test/' . str_repeat('a', 512) . '.deb'] as $url) {
            $release = $this->betaRelease(['beta' => ['version' => '0.2.0-beta', 'files' => [
                'deb' => ['url' => $url, 'sha256' => self::VALID_SHA256, 'size' => 5],
                'rpm' => ['url' => 'https://example.test/a.rpm', 'sha256' => self::VALID_SHA256, 'size' => 5],
            ]]]);

            self::assertNull($release->file(ReleaseFile::Deb), $url);
            self::assertSame('https://example.test/a.rpm', $release->file(ReleaseFile::Rpm)?->url);
            self::assertNull($release->file(null));
        }
    }

    public function testAnUnknownKindOfFileAndAMalformedDateAreIgnored(): void
    {
        $release = $this->betaRelease(['beta' => ['version' => '0.2.0-beta', 'released' => 'soon', 'files' => [
            'haiku' => ['url' => 'https://example.test/a', 'sha256' => self::VALID_SHA256, 'size' => 5],
        ]]]);

        self::assertSame([], $release->files);
        self::assertSame('', $release->releasedOn);
    }

    /** The daily check meets a broken feed every day, so no refusal is a warning or an error. */
    public function testNoRefusalIsLouderThanANotice(): void
    {
        foreach (['', '{', '[]', '{"schema":2}', '{"schema":1}', '{"schema":1,"channels":{"beta":{}}}', '<html></html>'] as $body) {
            $result = $this->parser->parse($body);

            self::assertTrue($result->isFailure(), $body);
            self::assertSame(LogLevel::Notice, $result->getLogLevel(), $body);
        }
    }

    /**
 * The same shape one level down: a channel is skipped when its NAME is empty or when
 * its body is not an object, and either alone is enough. Widened to a conjunction, a
 * numeric-keyed entry (`"channels": ["..."]`. A JSON array rather than an object)
 * is parsed as a channel named `0`.
 *
 * Kills `UpdateManifestParser.php:104:LogicalOr`.
 */
    public function testAChannelWithAnEmptyNameOrANonObjectBodyIsSkipped(): void
    {
        $manifest = $this->parsedManifest([
            ''     => ['version' => '9.9.9'],
            'beta' => ['version' => '0.2.0-beta'],
        ]);
        self::assertNull($manifest->forChannel(''), 'A nameless channel is not a channel.');

        // Parsed straight, because a channel whose body is a bare string is exactly the
        // shape the helper's own type forbids.
        $result = $this->parser->parse((string) json_encode([
            'schema'   => 1,
            'channels' => ['stable' => 'not-an-object', 'beta' => ['version' => '0.2.0-beta']],
        ]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $notAnObject = $result->getValue();
        self::assertInstanceOf(UpdateManifest::class, $notAnObject);
        self::assertNull($notAnObject->forChannel('stable'));
        self::assertNotNull($notAnObject->forChannel('beta'), 'and the good channel survives');
    }

    /**
 * A feed with no `schema` key at all is refused and says so. Reading it as the format this
 * build understands instead would make the version check optional, because any document that
 * happens to have a `channels` object would parse as though it had declared that format.
 */
    public function testAFeedWithNoSchemaKeyIsRefusedAndSaysItNamesNoFormat(): void
    {
        $result = $this->parser->parse((string) json_encode([
            'channels' => ['beta' => ['version' => '0.2.0-beta']],
        ]));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('does not say which format', $result->getMessage());
    }

    /**
 * A body of nothing but whitespace is an empty document, not a JSON parse error. The
 * two refusals read differently to whoever is looking at the log. "the feed returned
 * an empty document" points at the server, "not valid JSON" points at its content.
 *
 * Kills `UpdateManifestParser.php:56:UnwrapTrim`.
 */
    public function testAWhitespaceOnlyBodyIsReportedAsAnEmptyDocument(): void
    {
        $result = $this->parser->parse("  \n\t ");

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('empty document', $result->getMessage());
    }

    /**
 * AN ARTIFACT WITH NO `size` IS NOT AN ARTIFACT.
 *
 * The advertised size becomes the downloader's transfer cap, so defaulting a missing
 * one to 1 would not merely accept an incomplete entry. It would accept it with a
 * one-byte ceiling, and every download of that release would abort as "too large".
 * `zero size` in the provider covers a size that is PRESENT and 0; nothing covered
 * the key being absent.
 *
 * Kills `UpdateManifestParser.php:174:IncrementInteger` and `:174:DecrementInteger`.
 */
    public function testAnArtifactWithNoSizeAtAllIsDropped(): void
    {
        $release = $this->betaRelease(['beta' => $this->betaChannel([
            'url'    => 'https://example.test/setup.exe',
            'sha256' => self::VALID_SHA256,
        ])]);

        self::assertSame('0.2.0-beta', $release->version, 'The version is still announced.');
        self::assertNull($release->file(ReleaseFile::Windows), 'A missing size is a missing transfer cap.');
    }

    /**
 * The channel name is a JSON object KEY, and a key with whitespace in it is what a
 * hand-edited feed produces. Untrimmed it becomes a channel nobody is pinned to, so
 * the release is parsed, stored under `" beta "` and then never found. Reported as
 * "the feed does not publish the beta channel".
 *
 * Kills `UpdateManifestParser.php:103:UnwrapTrim`.
 */
    public function testAPaddedChannelNameIsTrimmedToTheChannelItNames(): void
    {
        $manifest = $this->parsedManifest([' beta ' => ['version' => '0.2.0-beta']]);

        self::assertSame(['beta'], $manifest->channels());
        self::assertNotNull($manifest->forChannel('beta'));
    }

    /** Verifies the parser's declared nesting limit on unused channel metadata. */
    public function testJsonNestingIsBoundedAtTheDeclaredDepth(): void
    {
        foreach ([28 => true, 29 => false] as $levels => $accepted) {
            $extra = 'value';
            for ($i = 0; $i < $levels; $i++) {
                $extra = ['child' => $extra];
            }
            $result = $this->parser->parse((string) json_encode(['schema' => 1, 'channels' => ['beta' => ['version' => '9.0.0-beta', 'extra' => $extra]]], JSON_THROW_ON_ERROR, 64));
            self::assertSame($accepted, $result->isSuccess());
        }
    }

    /**
     * A release names what each version asks a person to do before they update, so an install
     * shows the entries of the versions it skips before it installs the release.
     */
    public function testAReleaseNamesWhatEachVersionAsksBeforeYouUpdate(): void
    {
        $channel = $this->betaChannel();
        $channel['before_you_update'] = [
            ['version' => '0.1.0-beta', 'items' => ['Sign in again after the update.', 5]],
            ['version' => 'not a version', 'items' => ['Dropped.']],
            ['version' => '0.2.0-beta', 'items' => ['Change your scripts first.', str_repeat('x', 601)]],
            'not a block',
        ];

        self::assertSame(
            ['0.1.0-beta' => ['Sign in again after the update.'], '0.2.0-beta' => ['Change your scripts first.']],
            $this->betaRelease(['beta' => $channel])->beforeYouUpdate,
        );
    }

    /** A release without the list asks nothing before an update. */
    public function testAReleaseWithoutTheListAsksNothing(): void
    {
        self::assertSame([], $this->betaRelease(['beta' => $this->betaChannel()])->beforeYouUpdate);
    }
}
