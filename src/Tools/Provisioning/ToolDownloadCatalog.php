<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Platform\HostPlatform;

/**
 * The pinned set of upstream artifacts this app knows how to install.
 *
 * FFmpeg, MediaInfo, and MKVToolNix are pinned for Windows x64 only. dovi_tool and the speech
 * language model are pinned for every system Tabularr runs on, Windows x64, Linux on x86_64 and
 * arm64, and macOS, because no distribution or Homebrew core carries them, so
 * {@see self::offersOnThisHost()} answers per package. Tesseract is pinned for no system, because
 * its project and the builds it links to publish Windows installers only, which the bundled 7-Zip
 * cannot unpack and which Tabularr does not run, and every other system's own packages carry it.
 * Its language models are pinned in {@see OcrModelCatalog}.
 *
 * The speech language model is sherpa-onnx's two programs, its voice activity detector and its
 * spoken language identification, with two models they read: Silero VAD, which finds the speech
 * in a stretch of a track, and OpenAI's multilingual Whisper, which names the language of that
 * speech. The programs come from sherpa-onnx's release, whose archives hold every program the
 * project builds, so an install keeps the two it runs and the libraries they load. The models
 * are pinned files beside them: Whisper's from the Hugging Face repository sherpa-onnx's own
 * documentation names, at a fixed revision, and Silero VAD's from sherpa-onnx's release.
 *
 * Each entry names an immutable, version-specific URL and the SHA-256 of the bytes at it.
 * FFmpeg's hash matches the GitHub release asset's own `digest` field, and MKVToolNix's
 * matches upstream's published `.sha256` sidecar. MediaArea publishes no checksum file
 * for the MediaInfo CLI zip, so that hash is first-party: it proves the bytes have not
 * changed since they were reviewed, not that a third party vouches for them.
 *
 * A "latest" alias such as `ffmpeg-release-essentials.zip` may not be used here. Its
 * content changes under a fixed name, so a pinned hash against one fails every install the
 * day upstream ships a release. Bumping a version is an edit to this file: change the
 * version, the URL, the size and the hash together, then re-run the layout check, because
 * a wrapper directory carrying a version moves with it.
 *
 * Two deployment scripts restate parts of this file in other languages, and neither is
 * reachable from PHP. `tabularr.iss` advertises each download's size in its checkbox
 * description, and `verify-install.ps1` runs each executable path after an install, so a
 * binary that moved inside the archive stops being verified.
 * `Tests\Unit\Deployment\ExternalToolDeploymentVocabularyTest` fails the build when either
 * drifts.
 *
 * FFmpeg and MKVToolNix are taken as `.7z` where upstream offers both: 37 MB and 32 MB
 * against 111 MB and 89 MB for the same content zipped. MediaInfo publishes zip only, so
 * {@see SevenZipExtractor} handles both formats.
 *
 * Linux installs the three media tools from apt, where the distro patches them, and macOS from
 * Homebrew, so their entries are consulted only on Windows. dovi_tool's hash matches the GitHub
 * release asset's own `digest` field, as FFmpeg's does.
 *
 * The class is not final so a test that needs to watch a successful install can subclass it
 * to answer one fixture {@see ToolDownload}, since no fake can satisfy a real pinned hash.
 * The pinning lives in the method body below, not in the class modifier. Nothing in `src/`
 * extends it.
 */
class ToolDownloadCatalog
{
    /** The dovi_tool release every system installs. */
    private const string DOVI_TOOL_VERSION = '2.3.4';

    private readonly HostPlatform $platform;

    /** The machine's processor as `php_uname('m')` names it, such as `x86_64`, `aarch64`, or `arm64`. */
    private readonly string $machine;

    /**
     * The host is the one this process runs on unless a test names another.
     */
    public function __construct(?HostPlatform $platform = null, ?string $machine = null)
    {
        $this->platform = $platform ?? HostPlatform::current();
        $this->machine = strtolower($machine ?? php_uname('m'));
    }

    /**
     * Whether this machine can install the package from this catalog: every package but
     * Tesseract on Windows, and dovi_tool and the speech language model on Linux on x86_64 or
     * arm64 and on macOS, where the package manager provides the others.
     */
    public function offersOnThisHost(ToolPackage $package): bool
    {
        if ($package === ToolPackage::Tesseract) {
            return false;
        }
        if ($this->platform->isWindows()) {
            return true;
        }

        return match ($package) {
            ToolPackage::DoviTool => $this->doviToolBuild() !== null,
            ToolPackage::SpeechLanguageModel => $this->speechBuild() !== null,
            default => false,
        };
    }

    /**
     * The packages this machine can install from this catalog, in case order.
     *
     * @return list<ToolPackage>
     */
    public function packagesOfferedOnThisHost(): array
    {
        return array_values(array_filter(ToolPackage::cases(), $this->offersOnThisHost(...)));
    }

    /**
     * Every pinned artifact, keyed by package.
     *
     * Built per call rather than held in a static. This is read once per install, the
     * objects are small, and a memoized array on a long-lived FrankenPHP worker is one more
     * thing to invalidate.
     *
     * @return array<string, ToolDownload>
     */
    public function all(): array
    {
        $downloads = [];
        foreach (ToolPackage::cases() as $package) {
            $download = $this->find($package);
            if ($download !== null) {
                $downloads[$package->value] = $download;
            }
        }

        return $downloads;
    }

    /**
     * The pinned artifact of a package Tabularr downloads. Tesseract is no such package, and asking
     * for it is a programmer error, as an enum's from() with a wrong value is, so a caller that
     * walks every package asks {@see self::find()}.
     */
    public function for(ToolPackage $package): ToolDownload
    {
        return $this->find($package) ?? throw new \LogicException('Tabularr downloads no ' . $package->label() . ', so ToolDownloadCatalog::for() has no artifact of it; ask find().');
    }

    /**
     * The pinned artifact this machine installs the package from, or null where the system's own
     * packages provide it, as they provide FFmpeg, MediaInfo, and MKVToolNix on Linux and macOS,
     * whose downloads here are Windows builds.
     */
    public function downloadOnThisHost(ToolPackage $package): ?ToolDownload
    {
        return $this->offersOnThisHost($package) ? $this->find($package) : null;
    }

    /**
     * The pinned artifact of the package, or null for Tesseract, which no system downloads from
     * here. It answers the Windows download of the three media tools on every system, so an install
     * asks {@see self::downloadOnThisHost()}.
     */
    public function find(ToolPackage $package): ?ToolDownload
    {
        return match ($package) {
            // GyanD/codexffmpeg is gyan.dev's own release repository, serving the same
            // Windows builds the FFmpeg site links to from immutable release assets with a
            // digest, which the gyan.dev "latest" alias URLs are not. The archive wraps
            // everything in a version-named directory and puts the binaries in bin/.
            // ffplay.exe comes along and is never referenced.
            ToolPackage::Ffmpeg => new ToolDownload(
                package: $package,
                version: '9.1',
                url: 'https://github.com/GyanD/codexffmpeg/releases/download/9.1/ffmpeg-9.1-essentials_build.7z',
                sha256: '835b9a733445ba7a56a37a26cf7bde84e2f3ce7da2a8ec984276bb2abb1b922c',
                bytes: 36_671_021,
                stripPrefix: 'ffmpeg-9.1-essentials_build/',
                executables: [
                    'ffmpeg'  => 'bin/ffmpeg.exe',
                    'ffprobe' => 'bin/ffprobe.exe',
                ],
            ),

            // No wrapper directory: entries sit at the archive root, so nothing is stripped.
            // The binary is spelled `MediaInfo.exe` with capitals, which is the archive's
            // spelling and must not be corrected here. LIBCURL.DLL sits beside it and is
            // required, because the exe alone produces a binary that dies on load and reads
            // as a corrupt download rather than a packaging mistake.
            ToolPackage::MediaInfo => new ToolDownload(
                package: $package,
                version: '26.12',
                url: 'https://mediaarea.net/download/binary/mediainfo/26.12/MediaInfo_CLI_26.12_Windows_x64.zip',
                sha256: 'a293fb47f22d1bdb9226ac13217f7862358951fed6da088ce68898e864270f17',
                bytes: 5_318_309,
                stripPrefix: '',
                executables: [
                    'mediainfo' => 'MediaInfo.exe',
                ],
            ),

            // The wrapper directory is `mkvtoolnix/` with no version in it, so the strip
            // prefix does not move when the version does. The portable build carries its Qt
            // DLLs beside the executables and they must stay together, so the package
            // directory is never flattened into a shared bin/.
            ToolPackage::MkvToolNix => new ToolDownload(
                package: $package,
                version: '104.0',
                url: 'https://mkvtoolnix.download/windows/releases/104.0/mkvtoolnix-64-bit-104.0.7z',
                sha256: '4d14b615819d2e106893d68114e45f7bbe8092dcb4c7c3599a0c0a52313321a9',
                bytes: 31_729_854,
                stripPrefix: 'mkvtoolnix/',
                executables: [
                    'mkvmerge'    => 'mkvmerge.exe',
                    'mkvextract'  => 'mkvextract.exe',
                    'mkvpropedit' => 'mkvpropedit.exe',
                ],
            ),

            ToolPackage::DoviTool => $this->doviTool(),
            ToolPackage::Tesseract => null,
            ToolPackage::SpeechLanguageModel => $this->speechLanguageModel(),
        };
    }

    /** The sherpa-onnx release every system installs the speech language model from. */
    private const string SHERPA_ONNX_VERSION = '2.0.4';

    /** The Whisper model the speech language model hears with, which {@see self::WHISPER_FILES} pins. */
    public const string WHISPER_MODEL = 'base';

    /**
     * The int8 Whisper encoder and decoder of {@see self::WHISPER_MODEL}, at a fixed revision of the
     * repository sherpa-onnx's documentation names, each with its SHA-256, which Hugging Face's
     * own ETag of the file gives, and its size. They are the same bytes as the files in
     * sherpa-onnx's own `sherpa-onnx-whisper-base.tar.bz2`, which holds the larger float models too.
     */
    private const array WHISPER_FILES = [
        ['https://huggingface.co/csukuangfj/sherpa-onnx-whisper-base/resolve/bb53ee204431c90d314c1cc08d28d23e5b7927cc/base-encoder.int8.onnx', '0b8fb1304b6109976038efff5ace81720e00386f3ff6b54ee8c75291ca0a1e11', 29_120_534, 'models/whisper-encoder.int8.onnx'],
        ['https://huggingface.co/csukuangfj/sherpa-onnx-whisper-base/resolve/bb53ee204431c90d314c1cc08d28d23e5b7927cc/base-decoder.int8.onnx', '9759d217388a01b3a4c7c15533201067b48ae819c4daafc8624e64b9409dc02d', 130_672_026, 'models/whisper-decoder.int8.onnx'],
    ];

    /** Silero VAD from sherpa-onnx's model release, with the SHA-256 its `digest` field gives. */
    private const array SILERO_VAD_FILE = ['https://github.com/k2-fsa/sherpa-onnx/releases/download/asr-models/silero_vad.onnx', '9e2449e1087496d8d4caba907f23e0bd3f78d91fa552479bb9c23ac09cbb1fd6', 643_854, 'models/silero_vad.onnx'];

    /**
     * Each sherpa-onnx build: the release asset, its SHA-256 as the release's `digest` field gives
     * it, its size, the folder that wraps it, the extension of its programs, and the paths an
     * install keeps. The Linux builds need glibc 2.17 or later, so one build runs on every
     * distribution Tabularr runs on. The Windows build is the one linked with the C++ runtime
     * inside it, so it runs on a Windows that has no Visual C++ Redistributable, and it holds
     * onnxruntime beside its programs, where Windows looks first, rather than the older copy some
     * Windows versions keep in System32. The macOS build is universal.
     */
    private const array SHERPA_ONNX_BUILDS = [
        'windows-x86_64' => ['sherpa-onnx-v2.0.4-win-x64-shared-MT-Release-no-tts.tar.bz2', '156c0bc9d11c2e487988af145b1884e52b407930e4fbe5f0ff16fb65c7a639a8', 32_427_158, 'sherpa-onnx-v2.0.4-win-x64-shared-MT-Release-no-tts/', '.exe', ['bin/sherpa-onnx-vad.exe', 'bin/sherpa-onnx-offline-language-identification.exe', 'bin/onnxruntime.dll', 'bin/onnxruntime_providers_shared.dll']],
        'linux-x86_64'   => ['sherpa-onnx-v2.0.4-linux-x64-shared.tar.bz2', '941e4d2617bd6cc7a57c0b5db13d1066cecaf1972c500e885bbfd754d441f4d0', 45_551_496, 'sherpa-onnx-v2.0.4-linux-x64-shared/', '', ['bin/sherpa-onnx-vad', 'bin/sherpa-onnx-offline-language-identification', 'lib']],
        'linux-aarch64'  => ['sherpa-onnx-v2.0.4-linux-aarch64-shared-cpu.tar.bz2', 'e17a7c8a8871863f7d6ea5521d33b1ac9700dbf5ee131772834fbe17a1eced4e', 43_867_763, 'sherpa-onnx-v2.0.4-linux-aarch64-shared-cpu/', '', ['bin/sherpa-onnx-vad', 'bin/sherpa-onnx-offline-language-identification', 'lib']],
        'macos'          => ['sherpa-onnx-v2.0.4-osx-universal2-shared.tar.bz2', 'b1bc569a86bedb086561a3545eade4516387938b76c5ad28bbff092e61812e2a', 68_564_774, 'sherpa-onnx-v2.0.4-osx-universal2-shared/', '', ['bin/sherpa-onnx-vad', 'bin/sherpa-onnx-offline-language-identification', 'lib']],
    ];

    /**
     * The speech language model's build for this machine, with the two models beside it. A
     * machine with no build of its own, which {@see self::offersOnThisHost()} never offers it to,
     * is answered with the Linux x86_64 build, as dovi_tool's is.
     */
    private function speechLanguageModel(): ToolDownload
    {
        [$asset, $sha256, $bytes, $wrapper, $suffix, $keep] = $this->speechBuild() ?? self::SHERPA_ONNX_BUILDS['linux-x86_64'];
        $files = array_map(
            static fn(array $file): ToolDownloadFile => new ToolDownloadFile($file[0], $file[1], $file[2], $file[3]),
            [...self::WHISPER_FILES, self::SILERO_VAD_FILE],
        );

        return new ToolDownload(
            package: ToolPackage::SpeechLanguageModel,
            version: self::SHERPA_ONNX_VERSION,
            url: 'https://github.com/k2-fsa/sherpa-onnx/releases/download/v' . self::SHERPA_ONNX_VERSION . '/' . $asset,
            sha256: $sha256,
            bytes: $bytes,
            stripPrefix: $wrapper,
            executables: [
                'sherpa-onnx-vad' => 'bin/sherpa-onnx-vad' . $suffix,
                'sherpa-onnx-offline-language-identification' => 'bin/sherpa-onnx-offline-language-identification' . $suffix,
            ],
            keep: $keep,
            files: $files,
        );
    }

    /**
     * This machine's entry of {@see self::SHERPA_ONNX_BUILDS}, or null when sherpa-onnx publishes no
     * build for it.
     *
     * @return array{0: string, 1: string, 2: int, 3: string, 4: string, 5: list<string>}|null
     */
    private function speechBuild(): ?array
    {
        $key = $this->buildKey();

        return $key === null ? null : self::SHERPA_ONNX_BUILDS[$key];
    }

    /** This machine's key in the per-system build tables, or null for a machine none of them has. */
    private function buildKey(): ?string
    {
        return match (true) {
            $this->platform->isWindows() => 'windows-x86_64',
            $this->platform === HostPlatform::MacOs => 'macos',
            $this->platform === HostPlatform::Linux && in_array($this->machine, ['x86_64', 'amd64'], true) => 'linux-x86_64',
            $this->platform === HostPlatform::Linux && in_array($this->machine, ['aarch64', 'arm64'], true) => 'linux-aarch64',
            default => null,
        };
    }

    /**
     * dovi_tool's build for this machine. Every archive holds the one program at its root, so
     * nothing is stripped. A machine with no build of its own, which
     * {@see self::offersOnThisHost()} never offers it to, is answered with the Linux x86_64
     * build, so the layout question every package answers still has an answer.
     */
    private function doviTool(): ToolDownload
    {
        [$asset, $sha256, $bytes, $program] = $this->doviToolBuild() ?? self::DOVI_TOOL_BUILDS['linux-x86_64'];

        return new ToolDownload(
            package: ToolPackage::DoviTool,
            version: self::DOVI_TOOL_VERSION,
            url: 'https://github.com/quietvoid/dovi_tool/releases/download/' . self::DOVI_TOOL_VERSION . '/' . $asset,
            sha256: $sha256,
            bytes: $bytes,
            stripPrefix: '',
            executables: ['dovi_tool' => $program],
        );
    }

    /**
     * Each dovi_tool build: the release asset, its SHA-256 as the release's `digest` field gives
     * it, its size, and the program inside it. The Linux builds are linked statically against
     * musl, so one build runs on every distribution of its processor, and the macOS build is
     * universal, for Intel and Apple silicon alike.
     */
    private const array DOVI_TOOL_BUILDS = [
        'windows-x86_64' => ['dovi_tool-2.3.4-x86_64-pc-windows-msvc.zip', '0d9733d311dfe49f9dca0c350f7e6d978182673d333c6f07f7365daf9e6c81eb', 1_346_827, 'dovi_tool.exe'],
        'linux-x86_64'   => ['dovi_tool-2.3.4-x86_64-unknown-linux-musl.tar.gz', '1844258e13c26607b32224bf1fa82b595d3b35949f5467405fda560daad32b3f', 1_815_749, 'dovi_tool'],
        'linux-aarch64'  => ['dovi_tool-2.3.4-aarch64-unknown-linux-musl.tar.gz', 'b4f22a7db56954efe4ed8d02276d0f991799e84602f3584711be6c9df950cb15', 1_695_673, 'dovi_tool'],
        'macos'          => ['dovi_tool-2.3.4-universal-macOS.zip', '30d4f512eb67b7f1632cd28be5c62989bedad23f4710578aafc20c384b48ece6', 2_784_236, 'dovi_tool'],
    ];

    /**
     * This machine's entry of {@see self::DOVI_TOOL_BUILDS}, or null when dovi_tool publishes no
     * build for it.
     *
     * @return array{0: string, 1: string, 2: int, 3: string}|null
     */
    private function doviToolBuild(): ?array
    {
        $key = $this->buildKey();

        return $key === null ? null : self::DOVI_TOOL_BUILDS[$key];
    }
}
