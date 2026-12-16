<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\SubtitleBytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A subtitle that cannot be read is a failure, and never an empty subtitle. */
final class SubtitleBytesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $path = '';

    protected function setUp(): void
    {
        $this->path = $this->createTemporaryDirectory('subtitle-bytes') . '/track.srt';
    }

    /** @return iterable<string, array{string, bool}> */
    public static function contents(): iterable
    {
        yield 'nothing' => ['', true];
        yield 'a byte order mark' => ["\xEF\xBB\xBF\n", true];
        yield 'one byte more' => ["\xEF\xBB\xBF\n1", false];
    }

    #[DataProvider('contents')]
    public function testAFileIsEmptyOrNotByItsBytes(string $contents, bool $empty): void
    {
        file_put_contents($this->path, $contents);

        self::assertSame([$empty, $contents], [SubtitleBytes::isEmpty($this->path)->getValue(), SubtitleBytes::load($this->path)->getValue()]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function textsWithAndWithoutACue(): iterable
    {
        yield 'no bytes' => ['', true];
        yield 'a byte order mark alone' => ["\xEF\xBB\xBF", true];
        yield 'text with no timing line' => ["held by another show\n", true];
        yield 'an ASS header with no dialogue' => ["[Events]\nFormat: Layer, Start, End, Text\n", true];
        yield 'one SRT cue' => ["1\n00:00:01,000 --> 00:00:02,000\nHello.\n", false];
        yield 'one ASS line' => ["[Events]\nDialogue: 0,0:00:01.00,0:00:02.00,Default,,0,0,0,,Hello\n", false];
        yield 'one SRT cue in UTF-16' => ["\xFF\xFE" . mb_convert_encoding("1\n00:00:01,000 --> 00:00:02,000\nHello.\n", 'UTF-16LE', 'UTF-8'), false];
    }

    #[DataProvider('textsWithAndWithoutACue')]
    public function testAFileHoldsNoCueWithoutATimingLine(string $contents, bool $noCue): void
    {
        $path = $this->createTemporaryDirectory('subtitle-cue') . '/a.srt';
        file_put_contents($path, $contents);

        $result = SubtitleBytes::holdsNoCue($path);

        self::assertTrue($result->isSuccess());
        self::assertSame($noCue, $result->getValue());
    }

    public function testAFileThatIsGoneHoldsNoAnswerAboutItsCues(): void
    {
        self::assertTrue(SubtitleBytes::holdsNoCue($this->createTemporaryDirectory('subtitle-cue') . '/gone.srt')->isFailure());
    }

    public function testASubtitleIsReadWhole(): void
    {
        file_put_contents($this->path, 'text');

        self::assertSame('text', SubtitleBytes::read($this->path));
    }

    public function testAFileAtTheLimitIsReadAndOnePastItIsNot(): void
    {
        $handle = fopen($this->path, 'wb');
        self::assertIsResource($handle);
        ftruncate($handle, SettingsRegistry::SUBTITLE_MAX_BYTES);
        fclose($handle);
        clearstatcache();
        self::assertSame(SettingsRegistry::SUBTITLE_MAX_BYTES, strlen((string) SubtitleBytes::read($this->path)));

        file_put_contents($this->path, 'x', FILE_APPEND);
        self::assertFalse(SubtitleBytes::read($this->path));
        self::assertStringContainsString('it is larger than ', SubtitleBytes::load($this->path)->getMessage());
        self::assertFalse(SubtitleBytes::isEmpty($this->path)->getValue());
    }

    public function testAMissingFileIsNotRead(): void
    {
        self::assertFalse(SubtitleBytes::read($this->path));
    }

    public function testAFileThatIsGoneIsAFailureWithTheReason(): void
    {
        $this->assertUnreadable(SubtitleBytes::isEmpty($this->path));
        $this->assertUnreadable(SubtitleBytes::load($this->path));
    }

    /** Windows answers a read of a locked range with nothing, which is no empty subtitle. */
    public function testALockedFileIsAFailureWithTheReason(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A lock refuses a read on Windows alone.');
        }
        file_put_contents($this->path, 'text');
        $lock = fopen($this->path, 'r+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $read = SubtitleBytes::load($this->path);

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertUnreadable($read);
        self::assertSame('text', SubtitleBytes::load($this->path)->getValue());
    }

    public function testAFileTheAccountMayNotReadIsAFailureWithTheReason(): void
    {
        file_put_contents($this->path, 'text');
        chmod($this->path, 0000);
        if (is_readable($this->path)) {
            chmod($this->path, 0600);
            self::markTestSkipped('This account reads a file without read permission.');
        }

        $read = SubtitleBytes::load($this->path);
        $empty = SubtitleBytes::isEmpty($this->path);
        chmod($this->path, 0600);

        $this->assertUnreadable($read);
        $this->assertUnreadable($empty);
    }

    /** @param Result<bool>|Result<string> $result */
    private function assertUnreadable(Result $result): void
    {
        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("The subtitle could not be read\n" . PathNormalizer::forDisplay($this->path) . ': ', $result->getMessage());
        self::assertStringNotContainsString('gave no reason', $result->getMessage());
    }
}
