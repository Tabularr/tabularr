<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Tools\Provisioning\ToolDownloadCatalog;
use App\Tools\Provisioning\ToolDownloadFile;
use App\Tools\Provisioning\ToolPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The speech language model installs from sherpa-onnx's own release on every system Tabularr runs
 * on, with the Whisper and Silero VAD models beside it, and only when a person installs it. Each
 * pin is the size and the SHA-256 the GitHub release's `digest` field, or Hugging Face's ETag, gave
 * on 2026-12-17, which the lab measured again on the downloaded files.
 */
final class SpeechLanguageModelCatalogTest extends TestCase
{
    /** @return iterable<string, array{HostPlatform, string, string, string, int, string, string}> */
    public static function hosts(): iterable
    {
        yield 'Windows' => [HostPlatform::Windows, 'AMD64', 'sherpa-onnx-v2.0.4-win-x64-shared-MT-Release-no-tts.tar.bz2', '156c0bc9d11c2e487988af145b1884e52b407930e4fbe5f0ff16fb65c7a639a8', 32_427_158, 'sherpa-onnx-v2.0.4-win-x64-shared-MT-Release-no-tts/', '.exe'];
        yield 'Linux x86_64' => [HostPlatform::Linux, 'x86_64', 'sherpa-onnx-v2.0.4-linux-x64-shared.tar.bz2', '941e4d2617bd6cc7a57c0b5db13d1066cecaf1972c500e885bbfd754d441f4d0', 45_551_496, 'sherpa-onnx-v2.0.4-linux-x64-shared/', ''];
        yield 'Linux arm64' => [HostPlatform::Linux, 'aarch64', 'sherpa-onnx-v2.0.4-linux-aarch64-shared-cpu.tar.bz2', 'e17a7c8a8871863f7d6ea5521d33b1ac9700dbf5ee131772834fbe17a1eced4e', 43_867_763, 'sherpa-onnx-v2.0.4-linux-aarch64-shared-cpu/', ''];
        yield 'macOS' => [HostPlatform::MacOs, 'arm64', 'sherpa-onnx-v2.0.4-osx-universal2-shared.tar.bz2', 'b1bc569a86bedb086561a3545eade4516387938b76c5ad28bbff092e61812e2a', 68_564_774, 'sherpa-onnx-v2.0.4-osx-universal2-shared/', ''];
    }

    #[DataProvider('hosts')]
    public function testEveryHostGetsItsOwnPinnedBuildAndTheSameModels(HostPlatform $platform, string $machine, string $asset, string $sha256, int $bytes, string $wrapper, string $suffix): void
    {
        $catalog = new ToolDownloadCatalog($platform, $machine);
        $download = $catalog->for(ToolPackage::SpeechLanguageModel);

        self::assertTrue($catalog->offersOnThisHost(ToolPackage::SpeechLanguageModel));
        self::assertSame(
            ['https://github.com/k2-fsa/sherpa-onnx/releases/download/v2.0.4/' . $asset, $sha256, $bytes, $wrapper, 'tar.bz2'],
            [$download->url, $download->sha256, $download->bytes, $download->stripPrefix, $download->archiveExtension()],
        );
        self::assertSame([
            'sherpa-onnx-vad' => 'bin/sherpa-onnx-vad' . $suffix,
            'sherpa-onnx-offline-language-identification' => 'bin/sherpa-onnx-offline-language-identification' . $suffix,
        ], $download->executables);
        foreach ($download->executables as $program) {
            self::assertContains($program, $download->keep, 'an install keeps each program it runs');
        }
        self::assertSame(
            ['models/whisper-encoder.int8.onnx', 'models/whisper-decoder.int8.onnx', 'models/silero_vad.onnx'],
            array_map(static fn(ToolDownloadFile $file): string => $file->path, $download->files),
        );
        foreach ($download->files as $file) {
            self::assertStringStartsWith('https://', $file->url);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $file->sha256);
        }
        self::assertSame($bytes + 29_120_534 + 130_672_026 + 643_854, $download->totalBytes());
    }

    /** The Windows build keeps the onnxruntime library beside its programs, where Windows looks first. */
    public function testTheWindowsBuildKeepsItsOnnxRuntimeBesideThePrograms(): void
    {
        self::assertContains('bin/onnxruntime.dll', (new ToolDownloadCatalog(HostPlatform::Windows, 'AMD64'))->for(ToolPackage::SpeechLanguageModel)->keep);
        self::assertContains('lib', (new ToolDownloadCatalog(HostPlatform::Linux, 'x86_64'))->for(ToolPackage::SpeechLanguageModel)->keep);
    }

    public function testItIsAnOptionalPackageThatNoPackageManagerCarries(): void
    {
        self::assertFalse(ToolPackage::SpeechLanguageModel->isMediaTool());
        self::assertNotContains(ToolPackage::SpeechLanguageModel, ToolPackage::mediaTools());
        self::assertSame(NameMark::fromStars('Optional. *Set Languages of Undetermined Audio Tracks* uses it to hear which language a track speaks.'), ToolPackage::SpeechLanguageModel->optionalPurpose());
    }
}
