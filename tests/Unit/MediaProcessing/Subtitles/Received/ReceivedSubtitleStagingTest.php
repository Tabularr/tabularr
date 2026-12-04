<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Received;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Files\UploadStaging;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultSubtype;
use App\MediaProcessing\Subtitles\Received\ReceivedSubtitleStaging;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ReceivedSubtitleStagingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ReceivedSubtitleStaging $subject;
    private string|false $previousDataRoot;

    protected function setUp(): void
    {
        $this->previousDataRoot = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::setAppRootForTests($this->createTemporaryDirectory('received-subtitles'));
        $logger = self::createStub(LoggerInterface::class);
        $this->subject = new ReceivedSubtitleStaging(new UploadStaging($logger, \Tests\Support\FileTransferFactory::sameDevice()), $logger);
    }

    protected function tearDown(): void
    {
        AppDataRoot::resetForTests();
        putenv($this->previousDataRoot === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataRoot);
    }

    public function testVerifiedChunksStayInsideOneSessionAndCanBeDiscarded(): void
    {
        $created = $this->subject->create('first-session', 'Episode.en.srt', 5, 123);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        self::assertStringContainsString('/runtime/subtitle-received/', str_replace('\\', '/', $this->subject->pathFor($file)));
        self::assertFalse($this->subject->isComplete($file));
        self::assertTrue($this->subject->findForSession('other-session', $file->id)->isFailure());

        $input = fopen('php://temp', 'w+b');
        self::assertIsResource($input);
        fwrite($input, 'hello');
        rewind($input);
        $receipt = $this->subject->append('first-session', $file->id, 0, $input, hash('crc32b', 'hello'), 5);
        fclose($input);

        self::assertTrue($receipt->isSuccess());
        self::assertTrue($this->subject->isComplete($file));
        self::assertSame('hello', file_get_contents($this->subject->pathFor($file)));
        $this->subject->discard($file);
        self::assertFalse(is_file($this->subject->pathFor($file)));
        self::assertTrue($this->subject->findForSession('first-session', $file->id)->isFailure());
    }

    public function testARejectedChecksumLeavesTheReceivedFileIncomplete(): void
    {
        $created = $this->subject->create('session', 'Episode.en.srt', 5, null);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        $input = fopen('php://temp', 'w+b');
        self::assertIsResource($input);
        fwrite($input, 'hello');
        rewind($input);
        $receipt = $this->subject->append('session', $file->id, 0, $input, hash('crc32b', 'wrong'), 5);
        fclose($input);

        self::assertTrue($receipt->isSuccess());
        self::assertFalse($this->subject->isComplete($file));
        self::assertSame('', file_get_contents($this->subject->pathFor($file)));
    }

    public function testUnsupportedFilesAndOversizedFilesAreRefused(): void
    {
        self::assertTrue($this->subject->create('session', 'movie.exe', 5, null)->isFailure());
        self::assertTrue($this->subject->create('session', 'movie.srt', 67108865, null)->isFailure());
    }

    public function testExpiredTransferIsRemovedBeforeItCanBeAnalyzed(): void
    {
        $created = $this->subject->create('session', 'Episode.en.srt', 5, null);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        $path = $this->subject->pathFor($file);
        $manifest = AppDataRoot::runtimeDir() . '/subtitle-received/' . $file->sessionKey . '/' . $file->id . '.json';
        $expiredAt = time() - SettingsRegistry::SUBTITLE_RECEIVED_MAX_AGE_SECONDS - 1;
        self::assertTrue(touch($path, $expiredAt));
        self::assertTrue(touch($manifest, $expiredAt));

        self::assertTrue($this->subject->findForSession('session', $file->id)->isFailure());
        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($manifest);
    }

    public function testReceivingTheSameNameKeepsExistingTargetAndEarlierUpload(): void
    {
        $target = $this->createTemporaryDirectory('received-target') . '/Episode.en.srt';
        file_put_contents($target, 'existing subtitle');
        $first = $this->subject->create('session', basename($target), 5, 123)->getValue();
        $this->appendBytes($first->id, 'first');
        $created = $this->subject->create('session', basename($target), 5, 456);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $second = $created->getValue();
        $this->appendBytes($second->id, 'other');

        self::assertSame(
            ['existing subtitle', 'first', 'other', true, true],
            [file_get_contents($target), file_get_contents($this->subject->pathFor($first)),
                file_get_contents($this->subject->pathFor($second)), $first->id !== $second->id, $this->subject->isComplete($second)],
        );
    }

    #[DataProvider('invalidManifestFields')]
    public function testInvalidManifestFieldTypesCannotBeUsed(string $field, mixed $value): void
    {
        $file = $this->subject->create('session', 'Episode.en.srt', 5, null)->getValue();
        $manifest = AppDataRoot::runtimeDir() . '/subtitle-received/' . $file->sessionKey . '/' . $file->id . '.json';
        $data = ['id' => $file->id, 'session_key' => $file->sessionKey, 'name' => $file->name,
            'size' => $file->size, 'created_at' => $file->createdAt];
        $data[$field] = $value;
        file_put_contents($manifest, json_encode($data, JSON_THROW_ON_ERROR));

        self::assertTrue($this->subject->findForSession('session', $file->id)->isSubtype(ResultSubtype::InvalidArgumentFailure));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidManifestFields(): iterable
    {
        yield 'numeric name' => ['name', 42];
        yield 'string size' => ['size', '5'];
        yield 'missing creation time' => ['created_at', null];
    }

    public function testPruningRemovesAnExpiredOrphanButKeepsRecentTransfers(): void
    {
        $old = $this->subject->create('session', 'Old.en.srt', 5, null)->getValue();
        $recent = $this->subject->create('session', 'Recent.en.srt', 5, null)->getValue();
        $manifest = AppDataRoot::runtimeDir() . '/subtitle-received/' . $old->sessionKey . '/' . $old->id . '.json';
        unlink($manifest);
        touch($this->subject->pathFor($old), time() - SettingsRegistry::SUBTITLE_RECEIVED_MAX_AGE_SECONDS - 10);
        clearstatcache();

        $this->subject->pruneExpired();

        self::assertSame([false, true], [is_file($this->subject->pathFor($old)), is_file($this->subject->pathFor($recent))]);
    }

    /** Transfers one verified chunk and closes its input stream. */
    private function appendBytes(string $id, string $bytes): void
    {
        $input = fopen('php://temp', 'w+b');
        if ($input === false) {
            self::fail('The fixture input stream cannot be opened.');
        }
        try {
            fwrite($input, $bytes);
            rewind($input);
            $this->subject->append('session', $id, 0, $input, hash('crc32b', $bytes), strlen($bytes))->getValue();
        } finally {
            fclose($input);
        }
    }

    public function testMalformedManifestIsAnExpiredSubtitleFailure(): void
    {
        $created = $this->subject->create('session', 'episode.srt', 5, null);
        self::assertTrue($created->isSuccess());
        $file = $created->getValue();
        $manifest = dirname(dirname($this->subject->pathFor($file))) . '/' . $file->id . '.json';
        self::assertFileExists($manifest);
        file_put_contents($manifest, '{broken');
        $found = $this->subject->findForSession('session', $file->id);
        self::assertTrue($found->isFailure());
        self::assertSame(ResultSubtype::FileNotFoundFailure, $found->getSubtype());
    }

    public function testALongSenderNameUsesTheHashedStagingName(): void
    {
        $name = str_repeat('é', 130) . '.srt';
        $created = $this->subject->create('session', $name, 5, null);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $file = $created->getValue();
        self::assertSame($name, $file->name);
        self::assertLessThanOrEqual(255, strlen(basename($this->subject->pathFor($file))));
        self::assertFileExists($this->subject->pathFor($file));
        $this->appendBytes($file->id, 'hello');
        self::assertTrue($this->subject->isComplete($file));
        self::assertSame($name, $this->subject->findForSession('session', $file->id)->getValue()->name);
    }

}
