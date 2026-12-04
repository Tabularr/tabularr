<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Updates\SignedFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateSignature;
use App\Updates\UpdateSigningKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Updates\ThrowawaySigningKey;

/**
 * Which update feeds are the publisher's.
 */
final class UpdateFeedVerifierTest extends TestCase
{
    private const string EARLY = '2026-12-01T10:00:00Z';
    private const string LATE = '2027-01-01T10:00:00Z';
    private const string FAR = '2099-01-01T00:00:00Z';

    private ThrowawaySigningKey $active;
    private ThrowawaySigningKey $spare;

    protected function setUp(): void
    {
        parent::setUp();
        $this->active = new ThrowawaySigningKey();
        $this->spare = new ThrowawaySigningKey();
    }

    public function testASignedFeedIsOpened(): void
    {
        foreach ([[$this->active], [$this->spare], [$this->active, $this->spare], [new ThrowawaySigningKey(), $this->active]] as $signers) {
            $feed = $this->opened(ThrowawaySigningKey::feed(['schema' => 1, 'channels' => []], self::EARLY, $signers));

            self::assertSame(self::EARLY, $feed->issued);
            self::assertSame(['issued' => self::EARLY, 'schema' => 1, 'channels' => []], json_decode($feed->payload, true));
        }
    }

    /** The newest key a feed was signed with is the one it counts for. */
    public function testAFeedTwoKeysSignedCountsForTheNewerOne(): void
    {
        $feed = $this->opened(ThrowawaySigningKey::feed([], self::EARLY, [$this->spare, $this->active]));

        self::assertSame($this->spare->public->fingerprint(), $feed->fingerprint);
    }

    /** @return iterable<string, array{string}> */
    public static function unsigned(): iterable
    {
        yield 'a release list alone' => ['{"schema":1,"channels":{}}'];
        yield 'no signature' => ['{"payload":"e30=","signatures":[]}'];
        yield 'a signature of another kind' => ['{"payload":"e30=","signatures":["' . base64_encode('a signature') . '"]}'];
        yield 'signatures that are no list' => ['{"payload":"e30=","signatures":"x"}'];
        yield 'a payload that is no text' => ['{"payload":{"schema":1},"signatures":["x"]}'];
        yield 'a payload that is no base64' => ['{"payload":"{}","signatures":["x"]}'];
        yield 'nothing' => [''];
        yield 'a web page' => ['<!doctype html><title>Parked</title>'];
        yield 'a list' => ['[]'];
    }

    #[DataProvider('unsigned')]
    public function testAnUnsignedFeedIsRefused(string $document): void
    {
        self::assertSame('The update feed is not signed, so nothing it says is used.', $this->refusal($document));
    }

    public function testAnAlteredFeedIsRefused(): void
    {
        $document = ThrowawaySigningKey::feed(['version' => '1'], self::EARLY, [$this->active]);
        /** @var array{payload: string, signatures: list<string>} $decoded */
        $decoded = json_decode($document, true);
        $payload = base64_decode($decoded['payload'], true);
        self::assertIsString($payload);
        $bytes = base64_decode($decoded['signatures'][0], true);
        self::assertIsString($bytes);
        $altered = 'The update feed does not match its signature, so nothing it says is used.';

        self::assertSame($altered, $this->refusal((string) json_encode(['payload' => base64_encode($payload . ' ')] + $decoded)));
        $flipped = substr($bytes, 0, -1) . (substr($bytes, -1) ^ "\x01");
        self::assertSame($altered, $this->refusal((string) json_encode(['signatures' => [base64_encode($flipped)]] + $decoded)));
    }

    /** A signature names what it was made for, so one over a checksum file never opens a feed. */
    public function testASignatureForAnotherPurposeIsRefused(): void
    {
        $payload = (string) json_encode(['issued' => self::EARLY]);
        $document = (string) json_encode(['payload' => base64_encode($payload), 'signatures' => [$this->active->sign($payload, UpdateSignature::RELEASE)]]);

        self::assertSame('The update feed does not match its signature, so nothing it says is used.', $this->refusal($document));
    }

    /** The signature names its key, and the key it names is not the one that made it. */
    public function testASignatureUnderAnotherKeysNameIsRefused(): void
    {
        $thief = new ThrowawaySigningKey();
        $payload = (string) json_encode(['issued' => self::EARLY]);
        $signature = (string) base64_decode($thief->sign($payload), true);
        $renamed = base64_encode(str_replace($thief->public->blob, $this->active->public->blob, $signature));

        self::assertSame(
            'The update feed does not match its signature, so nothing it says is used.',
            $this->refusal((string) json_encode(['payload' => base64_encode($payload), 'signatures' => [$renamed]])),
        );
    }

    public function testAKeyThisVersionDoesNotKnowIsRefusedAndSaysWhereToUpdate(): void
    {
        $refusal = $this->refusal(ThrowawaySigningKey::feed([], self::EARLY, [new ThrowawaySigningKey()]));

        self::assertStringStartsWith('The update feed is signed with a key this version does not know', $refusal);
        self::assertStringContainsString('https://github.com/tabularr/tabularr/releases', $refusal);
    }

    public function testABuildWithoutKeysRefusesEveryFeed(): void
    {
        $result = new UpdateFeedVerifier(new UpdateSigningKeys([]))->open(ThrowawaySigningKey::feed([], self::EARLY, [$this->active]), []);

        self::assertSame('This build carries no key to check the update feed with, so nothing is offered.', $result->getMessage());
        self::assertTrue($result->isFailure());
    }

    public function testAnOlderFeedIsRefusedAndTheSameOneIsNot(): void
    {
        $accepted = [$this->active->public->fingerprint() => self::LATE];

        self::assertStringStartsWith('The update feed is older than one', $this->refusal(ThrowawaySigningKey::feed([], self::EARLY, [$this->active]), $accepted));
        self::assertSame(self::LATE, $this->opened(ThrowawaySigningKey::feed([], self::LATE, [$this->active]), $accepted)->issued);
        self::assertSame(self::FAR, $this->opened(ThrowawaySigningKey::feed([], self::FAR, [$this->active]), $accepted)->issued);
    }

    /**
     * A date far ahead, from a stolen key or a wrong clock, binds only the key that signed it.
     */
    public function testAFarDateNeverBlocksTheNextKey(): void
    {
        $far = $this->opened(ThrowawaySigningKey::feed([], self::FAR, [$this->active]));
        $accepted = [$far->fingerprint => $far->issued];
        self::assertStringStartsWith('The update feed is older than one', $this->refusal(ThrowawaySigningKey::feed([], self::LATE, [$this->active]), $accepted));

        $spare = $this->opened(ThrowawaySigningKey::feed([], self::EARLY, [$this->spare]), $accepted);
        self::assertSame(self::EARLY, $spare->issued);

        $accepted[$spare->fingerprint] = $spare->issued;
        self::assertSame(
            'The update feed is signed with a key that was replaced, so nothing it says is used.',
            $this->refusal(ThrowawaySigningKey::feed([], '2099-06-01T00:00:00Z', [$this->active]), $accepted),
            'The stolen key still signs.',
        );
        self::assertSame(self::LATE, $this->opened(ThrowawaySigningKey::feed([], self::LATE, [$this->active, $this->spare]), $accepted)->issued);
    }

    /** A key this version no longer lists neither blocks nor opens anything. */
    public function testARecordOfAnotherVersionsKeyIsLeftAlone(): void
    {
        $accepted = ['SHA256:gone' => self::FAR];

        self::assertSame(self::EARLY, $this->opened(ThrowawaySigningKey::feed([], self::EARLY, [$this->active]), $accepted)->issued);
    }

    /** @return iterable<string, array{string}> */
    public static function badTimes(): iterable
    {
        yield 'none' => [''];
        yield 'a date' => ['2026-12-01'];
        yield 'another zone' => ['2026-12-01T10:00:00+02:00'];
        yield 'more after it' => ['2026-12-01T10:00:00Zzzz'];
        yield 'a line break after it' => ["2026-12-01T10:00:00Z\n"];
    }

    #[DataProvider('badTimes')]
    public function testASignedFeedWithNoTimeIsRefused(string $issued): void
    {
        self::assertSame('The update feed does not say when it was signed, so nothing it says is used.', $this->refusal(ThrowawaySigningKey::feed([], $issued, [$this->active])));
    }

    /** A refused feed is met every day, so nothing about it reaches the Events page. */
    public function testARefusalIsANotice(): void
    {
        self::assertSame(LogLevel::Notice, $this->open('', [])->getLogLevel());
    }

    /**
     * @param array<string, string> $accepted
     * @return Result<SignedFeed|null>
     */
    private function open(string $document, array $accepted): Result
    {
        return new UpdateFeedVerifier(new UpdateSigningKeys([$this->active->public, $this->spare->public]))->open($document, $accepted);
    }

    /** @param array<string, string> $accepted */
    private function opened(string $document, array $accepted = []): SignedFeed
    {
        $result = $this->open($document, $accepted);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $feed = $result->getValue();
        self::assertInstanceOf(SignedFeed::class, $feed);

        return $feed;
    }

    /** @param array<string, string> $accepted */
    private function refusal(string $document, array $accepted = []): string
    {
        $result = $this->open($document, $accepted);
        self::assertTrue($result->isFailure(), 'The feed was opened.');

        return $result->getMessage();
    }
}
