<?php

declare(strict_types=1);

use App\Core\AppVersion;
use App\Core\ReleaseFile;
use App\Core\Utils\Cast;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateSignature;
use App\Updates\UpdateSigningKeys;
use PresetSite\Release\PresetTree;
use Site\Changelog\ChangelogReader;
use Site\Release\ShellPrint;
use Site\Releases\Platform;
use Site\View\LicenseText;
use Site\View\SiteUrls;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * What a release is cut from: its version, the commit its tag names, and that commit's build
 * number, runtime pins and runtime recipe.
 */
final readonly class ReleaseFacts
{
    /**
     * @param string $release The release, such as `0.1.0-beta`, which its tag carries.
     * @param string $version The packages' version, such as `0.1.0.12600-beta`.
     * @param string $commit  The full hash of the commit the tag names.
     * @param string $channel The feed's key for the release, such as `beta`.
     * @param string $recipe  The bytes of `deploy/linux/frankenphp-build.json` at that commit.
     * @param array<string, string> $runtimes The pinned SHA-256 of each Linux runtime by platform,
     *                                        or `''` while the pin is pending.
     * @param string $keys    The public keys the packages carry, as the tagged commit holds them.
     * @param string $caList  The bytes of `CaListPin::FILE` at that commit.
     * @param array<string, array{name: string, sha256: string}> $builders The files a release carries for
     *                        people who build the packages, by kind, as `BuilderFiles::pinned()` reads them.
     * @param string $notices The bytes of `THIRD-PARTY-NOTICES.txt` at that commit.
     * @param string $codeSigningIssuer The certificate authority every Windows signature has to chain
     *                        to, `AuthenticodeSignature::ISSUER_FILE` at that commit.
     * @param string $codeSigningIdentity The publisher identity every Windows signer's certificate
     *                        has to carry, `AuthenticodeSignature::IDENTITY_FILE` at that commit.
     * @param string $timestampIssuer The certificate authority every Windows signature's timestamp has
     *                        to chain to, `AuthenticodeSignature::TIMESTAMP_ISSUER_FILE` at that commit.
     */
    public function __construct(
        public string $release,
        public string $version,
        public string $commit,
        public string $channel,
        public string $recipe,
        public array $runtimes,
        public string $keys = '',
        public string $caList = '',
        public array $builders = [],
        public string $notices = '',
        public string $codeSigningIssuer = '',
        public string $codeSigningIdentity = '',
        public string $timestampIssuer = '',
    ) {}

    /** The address every file of this release is published under. */
    public function downloadUrl(string $fileName): string
    {
        return AppVersion::REPOSITORY_URL . '/releases/download/v' . $this->release . '/' . $fileName;
    }

    public function notesUrl(): string
    {
        return AppVersion::REPOSITORY_URL . '/releases/tag/v' . $this->release;
    }

    /**
     * The title of the GitHub release, such as `Tabularr 0.2.0-beta`. It writes the version as the
     * release is named, as the websites do, so a fix release such as 0.1.1 never reads like the
     * release it fixes.
     */
    public function title(): string
    {
        return AppVersion::NAME . ' ' . $this->release;
    }

    /**
     * Reads the facts of a tagged release from git, or says why there are none.
     *
     * @param callable(list<string>): ?string $git Runs git and answers its output, or null when it failed.
     */
    public static function fromGit(string $release, callable $git): self|string
    {
        if (preg_match('/^\d+\.\d+\.\d+(?:-[a-z]+)?$/D', $release) !== 1) {
            return "{$release} is not a release, such as 0.1.0-beta. It carries no build number.";
        }

        $commit = trim($git(['rev-parse', '--verify', '--quiet', 'v' . $release . '^{commit}']) ?? '');
        if ($commit === '') {
            return "The tag v{$release} does not exist.";
        }

        $source = $git(['show', $commit . ':src/Core/AppVersion.php']) ?? '';
        preg_match("/const\\s+string\\s+VERSION\\s*=\\s*'([^']+)'/", $source, $core);
        preg_match("/const\\s+string\\s+CHANNEL\\s*=\\s*'([^']*)'/", $source, $channel);
        $tagged = AppVersion::composeFull($core[1] ?? '', '', $channel[1] ?? '');
        if ($tagged !== $release) {
            return "The tag v{$release} names a commit whose AppVersion says {$tagged}.";
        }

        // The base counts the history before the published one, as docs/VERSIONING.md says.
        $base = trim($git(['show', $commit . ':deploy/build-number-base']) ?? '');
        $count = trim($git(['--no-replace-objects', 'rev-list', '--count', $commit]) ?? '');
        if (!ctype_digit($base) || !ctype_digit($count)) {
            return 'The build number of the tagged commit could not be counted.';
        }

        $runtimePins = $git(['show', $commit . ':deploy/frankenphp.json']) ?? '';
        /** @var mixed $pins */
        $pins = json_decode($runtimePins, true);
        $runtimes = [];
        foreach (['linux-x86_64', 'linux-aarch64'] as $platform) {
            $pin = is_array($pins) && is_array($pins[$platform] ?? null) ? $pins[$platform]['sha256'] ?? '' : '';
            $runtimes[$platform] = is_string($pin) ? $pin : '';
        }

        return new self(
            $release,
            AppVersion::composeFull($core[1] ?? '', (string) ((int) $count + (int) $base), $channel[1] ?? ''),
            $commit,
            ($channel[1] ?? '') !== '' ? $channel[1] : AppVersion::STABLE_CHANNEL,
            $git(['show', $commit . ':deploy/linux/frankenphp-build.json']) ?? '',
            $runtimes,
            $git(['show', $commit . ':src/Updates/release-signing-keys.txt']) ?? '',
            $git(['show', $commit . ':' . CaListPin::FILE]) ?? '',
            BuilderFiles::pinned($runtimePins, $git(['show', $commit . ':' . BuilderFiles::SOURCES]) ?? ''),
            $git(['show', $commit . ':' . BuilderFiles::NOTICES]) ?? '',
            $git(['show', $commit . ':' . AuthenticodeSignature::ISSUER_FILE]) ?? '',
            $git(['show', $commit . ':' . AuthenticodeSignature::IDENTITY_FILE]) ?? '',
            $git(['show', $commit . ':' . AuthenticodeSignature::TIMESTAMP_ISSUER_FILE]) ?? '',
        );
    }
}

/**
 * The pin of the certificate list the Windows package ships.
 *
 * Only a release looks at the list's age. A build warns, so an old version can still be built, and
 * the installed app never looks. curl.se publishes a list when Mozilla changes its own, which has
 * taken 107 days, so an old list is refused only when curl.se has a newer one.
 */
final class CaListPin
{
    public const string FILE = 'deploy/windows/installer/cacert.json';

    /** The page that names the list of every date. */
    public const string PAGE = 'https://curl.se/docs/caextract.html';

    /** The one step that pins a newer list. */
    public const string REFRESH = 'Pin the newest one of https://curl.se/docs/caextract.html with: python deploy/windows/installer/pin-cacert.py <its date>. Land that, then tag and build the release again.';

    /**
     * Why a release on the given day cannot ship the pinned list, or null when it can.
     *
     * A date after that day is refused, because it would make the list younger than it is. A list
     * past its age is accepted when it is the newest {@see PAGE} names, and refused when that page
     * cannot be read.
     *
     * @param callable(): array{body: string, error: string} $page Reads {@see PAGE}, only for a list past its age.
     */
    public static function releaseProblem(string $pin, string $day, callable $page): ?string
    {
        /** @var mixed $fields */
        $fields = json_decode($pin, true);
        $fields = is_array($fields) ? $fields : [];
        $date = $fields['date'] ?? null;
        $limit = $fields['release_days'] ?? null;
        $pinned = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')) : false;
        $released = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if ($pinned === false || $released === false || !is_int($limit) || $limit < 1 || preg_match('/^[0-9a-f]{64}$/D', is_string($fields['sha256'] ?? null) ? $fields['sha256'] : '') !== 1) {
            return 'windows: the tagged commit pins no certificate list in ' . self::FILE . '.';
        }

        $days = (int) $pinned->diff($released)->format('%r%a');
        if ($days < 0) {
            return "windows: the certificate list is dated {$date}, after {$day}. " . self::REFRESH;
        }

        if ($days <= $limit) {
            return null;
        }
        $old = "windows: the certificate list of {$date} is {$days} days old, and a release takes one past {$limit} days only when curl.se has no newer one. ";
        $answer = $page();
        preg_match_all('/\bcacert-(\d{4}-\d{2}-\d{2})\.pem\b/', $answer['body'], $named);
        if (!in_array($date, $named[1], true)) {
            return $old . self::PAGE . ' could not be read, so run this again when it answers'
                . ($answer['error'] !== '' ? ": {$answer['error']}" : ', because it does not name that list') . '.';
        }
        $newest = max($named[1]);

        return $newest > $date ? $old . "It has the one of {$newest}. " . self::REFRESH : null;
    }
}

/**
 * The files a release carries for people who build the packages: the Windows runtime as FrankenPHP
 * published it, the macOS runtime this project built, the sources archive of each, and the license
 * texts.
 *
 * FrankenPHP can replace a file under its tag, and the builds then take it from the release. The
 * download page names none of these.
 */
final class BuilderFiles
{
    /** The pins of the sources archive. */
    public const string SOURCES = 'deploy/notices/runtime-sources.json';

    /** The license texts, published under the same name. */
    public const string NOTICES = 'THIRD-PARTY-NOTICES.txt';

    /** What every release carries. One whose macOS runtime this project built also has its sources. */
    public const array REQUIRED = ['runtime-windows', 'runtime-macos', 'runtime-sources'];

    /** What each kind's row in the release post's Downloads says. */
    private const array SYSTEMS = [
        'runtime-windows'  => 'Windows runtime, to build the packages',
        'runtime-macos'    => 'macOS runtime, to build the packages',
        'runtime-sources'  => 'Sources of the Windows runtime',
        'sources-macos'    => 'Sources of the macOS runtime',
    ];

    /** Where each kind comes from, for a file that is missing. */
    public const array ORIGINS = [
        'runtime-windows' => 'The Windows build keeps it in deploy/windows/installer/build-cache when it is given no -FrankenPhpDir.',
        'runtime-macos'   => 'The macOS tarball build keeps it in deploy/macos/build-cache when it is given no --macos-frankenphp.',
        'runtime-sources' => 'Build it with: python deploy/notices/runtime-sources.py',
        'sources-macos'   => 'deploy/macos/build-frankenphp.sh writes it beside the runtime it builds.',
    ];

    /** A kind's row in Downloads. */
    public static function system(string $kind): string
    {
        return self::SYSTEMS[$kind];
    }

    /**
     * The public name and SHA-256 of each kind, with an empty SHA-256 where a pin is missing or its
     * name is not one GitHub keeps.
     *
     * @return array<string, array{name: string, sha256: string}>
     */
    public static function pinned(string $runtimes, string $sources): array
    {
        /** @var mixed $pins */
        $pins = json_decode($runtimes, true);
        /** @var mixed $archive */
        $archive = json_decode($sources, true);
        $pins = is_array($pins) ? $pins : [];
        $macos = is_array($pins['macos'] ?? null) ? $pins['macos'] : [];
        $built = isset($macos['build']);
        $entries = [
            'runtime-windows' => [$pins['windows'] ?? null, 'published_as', 'sha256'],
            'runtime-macos'   => [$macos, 'published_as', 'sha256'],
            'runtime-sources' => [is_array($archive) ? $archive['archive'] ?? null : null, 'name', 'sha256'],
            ...($built ? ['sources-macos' => [$macos, 'sources', 'sources_sha256']] : []),
        ];
        $files = [];
        foreach ($entries as $kind => [$entry, $key, $hash]) {
            $name = is_array($entry) && is_string($entry[$key] ?? null) ? $entry[$key] : '';
            $sha256 = is_array($entry) && is_string($entry[$hash] ?? null) ? $entry[$hash] : '';
            $sound = preg_match('/^frankenphp-[A-Za-z0-9._-]+$/D', $name) === 1 && preg_match('/^[0-9a-f]{64}$/D', $sha256) === 1;
            $files[$kind] = ['name' => $name, 'sha256' => $sound ? $sha256 : ''];
        }

        return $files;
    }
}

/** Reads a plain tar file's entries without loading them. */
final class TarFile
{
    /**
     * The first bytes of one entry, up to `$limit`, or null when the tar has no such entry.
     */
    public static function read(string $file, string $name, int $limit = 1_048_576): ?string
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            while (($header = (string) fread($handle, 512)) !== '' && strlen($header) === 512 && $header[0] !== "\0") {
                $entry = rtrim(substr($header, 0, 100), "\0");
                $prefix = str_starts_with(substr($header, 257, 8), "ustar\0") ? rtrim(substr($header, 345, 155), "\0") : '';
                $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
                if (($prefix === '' ? $entry : $prefix . '/' . $entry) === $name) {
                    return $size === 0 ? '' : (string) stream_get_contents($handle, min($size, $limit));
                }
                if (fseek($handle, (int) (ceil($size / 512) * 512), SEEK_CUR) !== 0) {
                    return null;
                }
            }
        } finally {
            fclose($handle);
        }

        return null;
    }

    /** Whether every entry's header is sound and the file reaches the end a whole tar has. */
    public static function isComplete(string $file): bool
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }

        try {
            while (strlen($header = (string) fread($handle, 512)) === 512) {
                if ($header === str_repeat("\0", 512)) {
                    return fread($handle, 512) === $header;
                }
                $sum = array_sum(unpack('C*', substr_replace($header, '        ', 148, 8)) ?: []);
                if ($sum !== (int) octdec(trim(substr($header, 148, 8), " \0"))) {
                    return false;
                }
                $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
                if (fseek($handle, (int) (ceil($size / 512) * 512), SEEK_CUR) !== 0) {
                    return false;
                }
            }
        } finally {
            fclose($handle);
        }

        return false;
    }
}

/**
 * Reads what a `docker save` archive says about the image it holds.
 */
final class ImageArchive
{
    /**
     * The image's architecture and labels, or null when the file is no image archive.
     *
     * @return array{architecture: string, labels: array<array-key, mixed>}|null
     */
    public static function config(string $file): ?array
    {
        /** @var mixed $manifest */
        $manifest = json_decode(TarFile::read($file, 'manifest.json') ?? '', true);
        $path = is_array($manifest) && is_array($manifest[0] ?? null) ? $manifest[0]['Config'] ?? null : null;
        if (!is_string($path)) {
            return null;
        }

        /** @var mixed $config */
        $config = json_decode(TarFile::read($file, $path) ?? '', true);
        if (!is_array($config) || !is_string($config['architecture'] ?? null)) {
            return null;
        }
        $labels = is_array($config['config'] ?? null) ? $config['config']['Labels'] ?? [] : [];

        return ['architecture' => $config['architecture'], 'labels' => is_array($labels) ? $labels : []];
    }
}

/**
 * Reads a macOS disk image: its Developer ID signature, its notarization ticket, and the version
 * its app was stamped with.
 *
 * An image is data blocks, a property list describing them, the signature, and a 512 byte trailer
 * that starts with `koly` and says where each part is.
 */
final readonly class DiskImage
{
    /** The notarization ticket's slot number, from Apple's `cs_blobs.h`. */
    private const int SLOT_TICKET = 0x10002;

    /** @param array{data: int, plist: int, plistLength: int, signature: int, signatureLength: int} $parts */
    private function __construct(
        private string $file,
        private array $parts,
    ) {}

    public static function open(string $file): ?self
    {
        $size = (int) @filesize($file);
        $trailer = $size >= 512 ? (string) file_get_contents($file, false, null, $size - 512, 512) : '';
        if (!str_starts_with($trailer, 'koly')) {
            return null;
        }

        $number = static function (int $offset) use ($trailer): int {
            $value = unpack('J', substr($trailer, $offset, 8));

            return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
        };

        return new self($file, [
            'data'            => $number(24),
            'plist'           => $number(216),
            'plistLength'     => $number(224),
            'signature'       => $number(296),
            'signatureLength' => $number(304),
        ]);
    }

    /**
     * Why the image is not signed and notarized for distribution, or null when it is.
     *
     * An ad hoc signature holds no certificate, so its CMS slot is missing or empty.
     */
    public function signatureProblem(): ?string
    {
        if ($this->parts['signatureLength'] <= 0) {
            return 'it is not signed';
        }

        $slots = $this->signatureSlots();
        if (CodeSignature::signerTeam($slots[CodeSignature::SLOT_CMS] ?? '') === null) {
            return 'its signature names no Developer ID Application certificate';
        }
        if (strlen($slots[self::SLOT_TICKET] ?? '') <= 8) {
            return 'it carries no notarization ticket';
        }

        return null;
    }

    /**
     * The Team ID of the Developer ID Application certificate the image is signed with, or null for
     * an image signed without one.
     *
     * The image's own code directory names no team, so the certificate is what tells it. It is the
     * team the release's Mac app, and so its window, is signed by.
     */
    public function team(): ?string
    {
        return $this->parts['signatureLength'] > 0 ? CodeSignature::signerTeam($this->signatureSlots()[CodeSignature::SLOT_CMS] ?? '') : null;
    }

    /** @return array<int, string> Each slot of the image's signature by its number. */
    private function signatureSlots(): array
    {
        return self::slots((string) file_get_contents($this->file, false, null, $this->parts['signature'], min($this->parts['signatureLength'], 16_777_216)));
    }

    /**
     * The build number and commit stamped into the app inside, and the SHA-256 of the server
     * tarball it was made from, or null when one was not found.
     *
     * The image's file system stores its files uncompressed, so `AppVersion.php`'s constants and
     * the line `deploy/macos/build-app.sh` writes read as text once the blocks are unpacked.
     *
     * @return array{build: string, commit: string, server: string}|null
     */
    public function stamp(): ?array
    {
        $build = '';
        $commit = '';
        $server = '';
        $tail = '';
        foreach ($this->blocks() as $block) {
            $text = $tail . $block;
            if ($build === '' && preg_match("/const string BUILD = '(\\d+)';/", $text, $match) === 1) {
                $build = $match[1];
            }
            if ($commit === '' && preg_match("/const string COMMIT = '([0-9a-f]{7,40})';/", $text, $match) === 1) {
                $commit = $match[1];
            }
            if ($server === '' && preg_match('/server-tarball-sha256 = ([0-9a-f]{64})\b/', $text, $match) === 1) {
                $server = $match[1];
            }
            if ($build !== '' && $commit !== '' && $server !== '') {
                return ['build' => $build, 'commit' => $commit, 'server' => $server];
            }
            $tail = substr($text, -100);
        }

        return null;
    }

    /** @return array<int, string> Each slot's blob by its number. */
    private static function slots(string $signature): array
    {
        return CodeSignature::slots($signature);
    }

    /** @return Generator<string> The image's data, one unpacked block at a time. */
    private function blocks(): Generator
    {
        $plist = (string) file_get_contents($this->file, false, null, $this->parts['plist'], $this->parts['plistLength']);
        $handle = fopen($this->file, 'rb');
        if ($handle === false) {
            return;
        }

        preg_match_all('~<data>([^<]+)</data>~', $plist, $tables);
        foreach ($tables[1] as $encoded) {
            $table = (string) base64_decode((string) preg_replace('/\s+/', '', $encoded), true);
            if (!str_starts_with($table, 'mish')) {
                continue;
            }
            $count = unpack('N', substr($table, 200, 4))[1] ?? 0;
            $start = unpack('J', substr($table, 24, 8))[1] ?? 0;
            for ($i = 0; $i < $count; $i++) {
                $row = unpack('Ntype/Ncomment/Jsector/Jsectors/Joffset/Jlength', str_pad(substr($table, 204 + $i * 40, 40), 40, "\0"));
                if ($row === false || !in_array($row['type'], [0x00000001, 0x80000005], true)) {
                    continue;
                }
                fseek($handle, $this->parts['data'] + (int) $start + (int) $row['offset']);
                $bytes = (int) $row['length'] > 0 ? (string) stream_get_contents($handle, (int) $row['length']) : '';
                yield $row['type'] === 0x80000005 ? (string) @gzuncompress($bytes) : $bytes;
            }
        }
        fclose($handle);
    }
}

/**
 * Reads Apple's code signature, the superblob a signed disk image or Mach-O file carries: a header,
 * an index of slots, and each slot's blob, all in big-endian order.
 */
final class CodeSignature
{
    /** The slot numbers of the code directory and the CMS signature, from Apple's `cs_blobs.h`. */
    public const int SLOT_CODE_DIRECTORY = 0;
    public const int SLOT_CMS = 0x10000;

    /** The code directory's flag for the hardened runtime, CS_RUNTIME. */
    public const int RUNTIME = 0x10000;

    /** How the common name of a Developer ID signer's certificate starts. */
    private const string SIGNER = 'Developer ID Application:';

    /** The common name of the authority that issues every Developer ID signer's certificate. */
    private const string AUTHORITY = 'Developer ID Certification Authority';

    /** @return array<int, string> Each slot's blob by its number, or an empty list for anything but a superblob. */
    public static function slots(string $signature): array
    {
        $header = strlen($signature) >= 12 ? unpack('Nmagic/Nlength/Ncount', $signature) : false;
        if ($header === false || $header['magic'] !== 0xfade0cc0) {
            return [];
        }

        $slots = [];
        for ($i = 0; $i < min((int) $header['count'], 64); $i++) {
            $index = unpack('Ntype/Noffset', substr($signature, 12 + $i * 8, 8) . str_repeat("\0", 8));
            if ($index === false) {
                break;
            }
            $length = unpack('N', substr($signature, (int) $index['offset'] + 4, 4) . "\0\0\0\0");
            $slots[(int) $index['type']] = substr($signature, (int) $index['offset'], (int) ($length[1] ?? 0));
        }

        return $slots;
    }

    /**
     * The Team ID of a Developer ID signature with the hardened runtime, or why the signature is not
     * one, as a sentence that ends with what it names.
     *
     * An ad-hoc signature holds no certificate, so its CMS slot is missing or empty, and it names no
     * team. The code directory names the team from version 0x20200 on, at offset 48.
     *
     * @return array{team: string, problem: null}|array{team: null, problem: string}
     */
    public static function developerId(string $signature): array
    {
        $slots = self::slots($signature);
        $directory = $slots[self::SLOT_CODE_DIRECTORY] ?? '';
        $fields = strlen($directory) >= 52 ? unpack('Nmagic/Nlength/Nversion/Nflags', $directory) : false;
        if ($fields === false || $fields['magic'] !== 0xfade0c02) {
            return ['team' => null, 'problem' => 'is not signed'];
        }
        $cms = $slots[self::SLOT_CMS] ?? '';
        if (strlen($cms) <= 8) {
            return ['team' => null, 'problem' => 'is signed ad hoc, with no Developer ID Application certificate'];
        }
        $signer = self::signerTeam($cms);
        if ($signer === null) {
            return ['team' => null, 'problem' => 'carries no Developer ID Application certificate'];
        }
        $offset = $fields['version'] >= 0x20200 ? (int) (unpack('N', substr($directory, 48, 4))[1] ?? 0) : 0;
        $team = $offset > 0 ? strstr(substr($directory, $offset, 32), "\0", true) : false;
        if (!is_string($team) || preg_match('/^[A-Z0-9]{10}$/D', $team) !== 1) {
            return ['team' => null, 'problem' => 'carries no Team ID'];
        }
        if ($team !== $signer) {
            return ['team' => null, 'problem' => "names the Team ID {$team}, but its certificate is of {$signer}"];
        }
        if (($fields['flags'] & self::RUNTIME) === 0) {
            return ['team' => null, 'problem' => 'is not signed with the hardened runtime'];
        }

        return ['team' => $team, 'problem' => null];
    }

    /**
     * The Team ID of the Developer ID Application certificate in a signature's CMS blob, or null
     * when the blob carries none.
     *
     * The blob is its slot's magic and length followed by DER or BER signed data, which carries the
     * signer's certificate and the authorities above it. The signer's certificate is the one whose
     * common name starts with "Developer ID Application:" and whose issuer is the Developer ID
     * Certification Authority, and its organizational unit is the team. The check reads what the
     * certificates say and does not follow them to Apple's root, because it is there to catch a
     * file the release's own build signed with another identity, and macOS itself refuses to run a
     * program whose certificate does not chain to Apple.
     */
    public static function signerTeam(string $cms): ?string
    {
        $der = substr($cms, 8);
        $head = strlen($der) >= 2 && $der[0] === "\x30" ? ord($der[1]) : 0;
        $bytes = $head > 0x80 ? $head - 0x80 : 0;
        if ($head === 0 || $bytes > 4 || strlen($der) < 2 + $bytes) {
            return null;
        }
        // A definite length ends the blob where it says, before the slot's padding. An indefinite
        // one, 0x80, which some signers write, ends at its own end marker, so the blob is read whole.
        $length = $head < 0x80 ? $head : 0;
        for ($i = 0; $i < $bytes; $i++) {
            $length = ($length << 8) | ord($der[2 + $i]);
        }
        $blob = $head === 0x80 ? $der : substr($der, 0, 2 + $bytes + $length);
        $certificates = [];
        $pem = "-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($blob), 64, "\n") . "-----END PKCS7-----\n";
        if (!@openssl_pkcs7_read($pem, $certificates)) {
            return null;
        }

        foreach (is_array($certificates) ? $certificates : [] as $certificate) {
            $fields = is_string($certificate) ? @openssl_x509_parse($certificate) : false;
            $subject = is_array($fields) && is_array($fields['subject'] ?? null) ? $fields['subject'] : [];
            $issuer = is_array($fields) && is_array($fields['issuer'] ?? null) ? $fields['issuer'] : [];
            $name = $subject['CN'] ?? null;
            $team = $subject['OU'] ?? null;
            if (is_string($name) && str_starts_with($name, self::SIGNER) && ($issuer['CN'] ?? null) === self::AUTHORITY
                && is_string($team) && preg_match('/^[A-Z0-9]{10}$/D', $team) === 1) {
                return $team;
            }
        }

        return null;
    }
}

/**
 * Reads the Developer ID signatures of the macOS server tarball, the one Homebrew installs.
 *
 * The Mac window opens only a Server whose running code carries Tabularr's Developer ID, so the
 * tarball carries its frankenphp signed, and the server bundle deploy/run-app.sh runs, signed and
 * sealed the same way. `deploy/macos/sign-app.sh --server` makes both. The tarball is read as a
 * stream, because its frankenphp is tens of megabytes, and a Mach-O file's signature lies where its
 * LC_CODE_SIGNATURE load command says.
 */
final class MacServerTarball
{
    public const string FRANKENPHP = 'tabularr/runtime/frankenphp/frankenphp';

    public const string BUNDLE = 'tabularr/deploy/macos/server-bundle/Tabularr.app';

    /** How much of a Mach-O file is read for its load commands. */
    private const int HEAD = 65_536;

    /** The largest signature read, which is far above a real one. */
    private const int SIGNATURE_LIMIT = 16_777_216;

    /** Why the tarball cannot be published, or null when both its Mach-O files carry one team's Developer ID signature. */
    public static function signatureProblem(string $file): ?string
    {
        return self::signature($file)['problem'];
    }

    /**
     * The team both of the tarball's Mach-O files are signed by, or why the tarball cannot be
     * published.
     *
     * @return array{team: string, problem: null}|array{team: null, problem: string}
     */
    public static function signature(string $file): array
    {
        $executable = self::BUNDLE . '/Contents/MacOS/frankenphp';
        $read = [self::FRANKENPHP => null, $executable => null];
        $sealed = false;
        $handle = @gzopen($file, 'rb');
        if ($handle !== false) {
            try {
                $long = null;
                while (strlen($header = self::read($handle, 512)) === 512 && $header !== str_repeat("\0", 512)) {
                    $prefix = str_starts_with(substr($header, 257, 8), "ustar\0") ? rtrim(substr($header, 345, 155), "\0") : '';
                    $name = $long ?? (($prefix === '' ? '' : $prefix . '/') . rtrim(substr($header, 0, 100), "\0"));
                    $name = str_starts_with($name, './') ? substr($name, 2) : $name;
                    $long = null;
                    $size = (int) octdec(trim(substr($header, 124, 12), " \0"));
                    $padded = (int) (ceil($size / 512) * 512);
                    $type = $header[156];
                    if ($type === 'L') {
                        $long = rtrim(substr(self::read($handle, $padded), 0, $size), "\0");
                        continue;
                    }
                    if (array_key_exists($name, $read) && ($type === '0' || $type === "\0")) {
                        $read[$name] = self::signatureOf($handle, $size);
                        self::skip($handle, $padded - $size);
                        continue;
                    }
                    $sealed = $sealed || $name === self::BUNDLE . '/Contents/_CodeSignature/CodeResources';
                    self::skip($handle, $padded);
                }
            } finally {
                gzclose($handle);
            }
        }

        $teams = [];
        foreach ($read as $name => $signature) {
            if ($signature === null) {
                return ['team' => null, 'problem' => "it carries no {$name}"];
            }
            if ($signature['problem'] !== null) {
                return ['team' => null, 'problem' => "{$name} {$signature['problem']}"];
            }
            $teams[$signature['team']] = true;
        }
        if (!$sealed) {
            return ['team' => null, 'problem' => 'its server bundle carries no seal, _CodeSignature/CodeResources'];
        }

        return count($teams) === 1 ? ['team' => (string) array_key_first($teams), 'problem' => null] : ['team' => null, 'problem' => 'its frankenphp and its server bundle carry two Team IDs'];
    }

    /**
     * The Developer ID signature of the Mach-O file the stream is at, `$size` bytes long, all of
     * which this reads.
     *
     * @param resource $handle
     *
     * @return array{team: string, problem: null}|array{team: null, problem: string}
     */
    private static function signatureOf($handle, int $size): array
    {
        $head = self::read($handle, min($size, self::HEAD));
        $done = strlen($head);
        $header = strlen($head) >= 32 ? unpack('Vmagic/Vcpu/Vsubtype/Vtype/Vcommands/Vlength', $head) : false;
        if ($header === false || $header['magic'] !== 0xfeedfacf) {
            self::skip($handle, $size - $done);

            return ['team' => null, 'problem' => 'is not a 64-bit Mach-O file'];
        }

        $at = 32;
        $where = null;
        for ($i = 0; $i < min((int) $header['commands'], 1024) && $at + 16 <= strlen($head); $i++) {
            $command = unpack('Vcmd/Vlength/Voffset/Vsize', substr($head, $at, 16));
            if ($command === false || $command['length'] < 8) {
                break;
            }
            if ($command['cmd'] === 0x1d) {
                $where = [(int) $command['offset'], (int) $command['size']];
                break;
            }
            $at += (int) $command['length'];
        }
        if ($where === null || $where[1] <= 0 || $where[1] > self::SIGNATURE_LIMIT || $where[0] + $where[1] > $size) {
            self::skip($handle, $size - $done);

            return ['team' => null, 'problem' => 'is not signed'];
        }

        [$offset, $length] = $where;
        if ($offset >= $done) {
            self::skip($handle, $offset - $done);
            $signature = self::read($handle, $length);
            $done = $offset + strlen($signature);
        } else {
            $signature = substr($head, $offset, $length);
            if ($offset + $length > $done) {
                $more = self::read($handle, $offset + $length - $done);
                $signature .= $more;
                $done += strlen($more);
            }
        }
        self::skip($handle, $size - $done);

        return CodeSignature::developerId($signature);
    }

    /**
     * Up to `$length` bytes, fewer only at the end of the stream.
     *
     * @param resource $handle
     */
    private static function read($handle, int $length): string
    {
        $bytes = '';
        while ($length > strlen($bytes)) {
            $chunk = gzread($handle, min($length - strlen($bytes), 1_048_576));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    /** @param resource $handle */
    private static function skip($handle, int $length): void
    {
        while ($length > 0) {
            $chunk = gzread($handle, min($length, 1_048_576));
            if ($chunk === false || $chunk === '') {
                return;
            }
            $length -= strlen($chunk);
        }
    }
}

/**
 * One file a release publishes, checked and ready to copy to its public name.
 */
final readonly class ReleaseInput
{
    public function __construct(
        public string $kind,
        public string $path,
        public string $sha256,
        public int $size,
    ) {}
}

/**
 * Reads whether a Windows program file carries a timestamped Authenticode signature that Artifact
 * Signing made.
 *
 * The signature is the certificate table that the data directory of the PE header points at, at the
 * end of the file, and holds a WIN_CERTIFICATE of the PKCS #7 kind. Its content is Authenticode's
 * indirect data, which carries the digest of the program file without the checksum, the directory
 * entry of the certificate table, and the table itself, and the signer's signed attributes carry the
 * digest of that content. The release computes the file's digest and requires it to be the one the
 * content carries, requires the content's digest to be the one the attributes carry, and requires the
 * signer's key to have signed the attributes, so a file with one byte changed in the part the
 * signature covers is refused.
 *
 * The build signs with signtool's /tr, which puts an RFC 3161 timestamp under Microsoft's object
 * identifier into the signer's unsigned attributes. The release requires that attribute there, and
 * requires the digest the timestamp carries to be the digest of the signer's signature, so a timestamp
 * made for another signature, or one found anywhere else in the table, does not count. The timestamp
 * is signed data of its own, which the release checks as it checks the program's: the timestamping
 * authority's key signed the timestamp's attributes, those carry the digest of the timestamp's
 * information, the authority's certificate is one for timestamping, and its chain leads to the pinned
 * timestamping authority, Microsoft Public RSA Timestamping CA 2020. So a time changed after the
 * timestamp was made is refused, because Windows takes that time as the moment of signing. The pin is
 * that authority rather than Microsoft's root above it, because the same root also issues the code
 * signing authority.
 *
 * The signed data names its signer by the issuer and the serial number of a certificate it carries,
 * and the release requires the certificates it carries to lead from the signer's to one the pinned
 * authority issued, with each step a signature the next certificate's key made. The pinned authority
 * is Microsoft ID Verified Code Signing PCA 2021, which issues every Artifact Signing intermediate and
 * names no publisher. A name alone proves nothing, because anyone can make a certificate with that
 * name, so each step is checked with a key. Whether Windows trusts the chain today is what the build
 * checked with signtool verify /pa when it signed.
 */
final class AuthenticodeSignature
{
    /** The pinned authority's certificate, at the commit a release is tagged on. */
    public const string ISSUER_FILE = 'deploy/windows/installer/code-signing-issuer.crt';

    /**
     * The publisher's identity at the commit a release is tagged on: the object identifier, under
     * Microsoft's 1.3.6.1.4.1.311.97, that Artifact Signing writes into the extended key usage of
     * every certificate it issues for one identity validation, and of no other customer's.
     */
    public const string IDENTITY_FILE = 'deploy/windows/installer/code-signing-identity.txt';

    /** The pinned timestamping authority's certificate, at the commit a release is tagged on. */
    public const string TIMESTAMP_ISSUER_FILE = 'deploy/windows/installer/timestamp-issuer.crt';

    /** The extended key usage a timestamping authority's certificate carries, as OpenSSL names it. */
    private const string TIME_STAMPING = 'Time Stamping';

    /** The DER of PKCS #7 signed data, 1.2.840.113549.1.7.2. */
    private const string SIGNED_DATA = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x07\x02";

    /** The DER of Authenticode's indirect data, 1.3.6.1.4.1.311.2.1.4, which a program's signed data holds. */
    private const string INDIRECT_DATA = "\x06\x0A\x2B\x06\x01\x04\x01\x82\x37\x02\x01\x04";

    /** The DER of the message digest attribute, 1.2.840.113549.1.9.4. */
    private const string MESSAGE_DIGEST = "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x09\x04";

    /** The DER of Microsoft's RFC 3161 timestamp attribute, 1.3.6.1.4.1.311.3.3.1, which signtool's /tr adds. */
    private const string TIMESTAMP = "\x06\x0A\x2B\x06\x01\x04\x01\x82\x37\x03\x03\x01";

    /** The DER of RFC 3161's timestamp information, 1.2.840.113549.1.9.16.1.4, which a timestamp signs. */
    private const string TIMESTAMP_INFO = "\x06\x0B\x2A\x86\x48\x86\xF7\x0D\x01\x09\x10\x01\x04";

    /** The digests a signature may name, by the contents of their object identifiers: SHA-256, SHA-384, SHA-512, and SHA-1. */
    private const array DIGESTS = [
        "\x60\x86\x48\x01\x65\x03\x04\x02\x01" => 'sha256',
        "\x60\x86\x48\x01\x65\x03\x04\x02\x02" => 'sha384',
        "\x60\x86\x48\x01\x65\x03\x04\x02\x03" => 'sha512',
        "\x2B\x0E\x03\x02\x1A"                 => 'sha1',
    ];

    /** WIN_CERT_TYPE_PKCS_SIGNED_DATA. */
    private const int PKCS_SIGNED_DATA = 2;

    /** The longest chain of certificates followed, which is longer than any Artifact Signing chain. */
    private const int MOST_STEPS = 8;

    /**
     * Why the file cannot pass for a program Artifact Signing signed for the pinned publisher, or
     * null when it can.
     *
     * @param string $issuer The pinned authority's certificate in PEM, which `ISSUER_FILE` holds.
     * @param string $identity The pinned publisher identity, which `IDENTITY_FILE` holds.
     * @param string $timestampIssuer The pinned timestamping authority's certificate in PEM, which `TIMESTAMP_ISSUER_FILE` holds.
     */
    public static function problem(string $path, string $issuer, string $identity, string $timestampIssuer): ?string
    {
        $size = (int) filesize($path);
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        $header = strlen($head) >= 64 ? self::uint32($head, 0x3C) : 0;
        $magic = $header > 0 && $header + 26 <= strlen($head) && substr($head, $header, 4) === "PE\0\0" ? self::uint16($head, $header + 24) : 0;
        $directory = $header + 24 + ($magic === 0x20B ? 144 : 128);
        if (!in_array($magic, [0x10B, 0x20B], true) || $directory + 8 > strlen($head)) {
            return 'it is not signed';
        }
        $offset = self::uint32($head, $directory);
        $length = self::uint32($head, $directory + 4);
        if ($offset === 0 || $length < 8 || $offset + $length > $size) {
            return 'it is not signed';
        }

        $table = (string) file_get_contents($path, false, null, $offset, min($length, 1_048_576));
        if (strlen($table) < 8 || self::uint16($table, 6) !== self::PKCS_SIGNED_DATA || !str_contains($table, self::SIGNED_DATA)) {
            return 'its signature is not an Authenticode signature';
        }
        $authority = @openssl_x509_read($issuer);
        $parsed = $authority === false ? false : openssl_x509_parse($authority);
        $subject = is_array($parsed) ? $parsed['subject'] ?? null : null;
        $name = is_array($subject) ? $subject['CN'] ?? null : null;
        if ($authority === false || !is_string($name)) {
            return 'the tagged commit pins no certificate authority in ' . self::ISSUER_FILE;
        }
        $pinned = self::pinnedIdentity($identity);
        if ($pinned === null) {
            return 'the tagged commit pins no publisher identity in ' . self::IDENTITY_FILE;
        }
        $stampAuthority = @openssl_x509_read($timestampIssuer);
        $stampParsed = $stampAuthority === false ? false : openssl_x509_parse($stampAuthority);
        $stampSubject = is_array($stampParsed) ? $stampParsed['subject'] ?? null : null;
        $stampName = is_array($stampSubject) ? $stampSubject['CN'] ?? null : null;
        if ($stampAuthority === false || !is_string($stampName)) {
            return 'the tagged commit pins no timestamping authority in ' . self::TIMESTAMP_ISSUER_FILE;
        }
        $signed = self::readSignedData(substr($table, 8));
        if ($signed === null) {
            return 'its signature cannot be read';
        }
        $certificate = null;
        foreach ($signed['certificates'] as $der) {
            $parts = self::certificateParts($der);
            if ($parts !== null && $parts['issuer'] === $signed['issuer'] && $parts['serial'] === $signed['serial']) {
                $certificate = $der;
            }
        }
        $key = $certificate === null ? false : openssl_pkey_get_public(self::pem($certificate));
        if ($certificate === null || $key === false || openssl_verify($signed['attributes'], $signed['signature'], $key, $signed['digest']) !== 1) {
            return 'its signature was not made with the certificate it names';
        }
        if (!hash_equals(hash($signed['digest'], $signed['content'], true), $signed['signedDigest'])) {
            return 'the digest its signature carries is not the digest that was signed';
        }
        $file = self::fileDigest($path, $signed['fileDigest']['algorithm'], [[0, $header + 24 + 64], [$header + 24 + 68, $directory], [$directory + 8, $offset], [$offset + $length, $size]]);
        if (!hash_equals($file, $signed['fileDigest']['digest'])) {
            return 'its digest is not the one its signature carries, so the file was changed after it was signed';
        }
        if ($signed['timestamp'] === null) {
            return 'its signature carries no timestamp, so it stops being valid three days after signing, when the certificate expires';
        }
        if (!hash_equals(hash($signed['timestamp']['algorithm'], $signed['signature'], true), $signed['timestamp']['digest'])) {
            return 'its timestamp was made for another signature';
        }
        $stamp = self::timestampSignatureProblem($signed['token'] ?? '', $stampAuthority, $stampName);
        if ($stamp !== null) {
            return $stamp;
        }
        // Windows takes the timestamp's time as the moment of signing, and an Artifact Signing
        // certificate is valid for three days, so a time outside them is a signature Windows refuses.
        $dates = openssl_x509_parse(self::pem($certificate));
        $time = $signed['timestamp']['time'];
        if (!is_array($dates) || $time === null || $time < Cast::toInt($dates['validFrom_time_t'] ?? PHP_INT_MAX) || $time > Cast::toInt($dates['validTo_time_t'] ?? 0)) {
            return 'its timestamp names a time when the certificate that signed it was not valid';
        }
        $chain = self::chainProblem(
            $certificate,
            $signed['certificates'],
            $authority,
            "its signature does not chain to {$name}, the certificate authority " . self::ISSUER_FILE . ' pins, so it was not signed through Artifact Signing',
        );
        if ($chain !== null) {
            return $chain;
        }
        // The authority issues every customer's certificate, so the chain alone names no publisher.
        $usages = array_map('trim', explode(',', Cast::toString(Cast::toStringKeyedArray($dates['extensions'] ?? [])['extendedKeyUsage'] ?? '')));
        if (!in_array($pinned, $usages, true)) {
            return "its signer's certificate does not carry the identity {$pinned} that " . self::IDENTITY_FILE
                . ' pins, so another customer of Artifact Signing signed it';
        }

        return null;
    }

    /**
     * Why the RFC 3161 timestamp `$token` was not signed by a timestamping authority that chains to
     * `$authority`, or null when it was. The authority's signed attributes have to carry the digest
     * of the timestamp's information, which holds the time, so a time changed after signing is refused.
     */
    private static function timestampSignatureProblem(string $token, \OpenSSLCertificate $authority, string $name): ?string
    {
        $unsigned = 'its timestamp carries no signature of a timestamping authority that can be read';
        $data = self::signedDataFields($token);
        $content = $data === null ? null : self::encapsulated($token, $data);
        if ($data === null || count($data) < 4 || $content === null || $content['content']['tag'] !== 0x04) {
            return $unsigned;
        }
        $certificates = [];
        foreach ($data as $part) {
            foreach ($part['tag'] === 0xA0 ? self::children($token, $part, 0xA0) ?? [] : [] as $certificate) {
                $certificates[] = self::bytes($token, $certificate);
            }
        }
        $signers = self::children($token, $data[count($data) - 1], 0x31);
        $signer = $signers === null || count($signers) !== 1 ? null : self::children($token, $signers[0], 0x30);
        if ($signer === null || count($signer) < 6) {
            return $unsigned;
        }
        $identifier = self::children($token, $signer[1], 0x30);
        $digest = self::children($token, $signer[2], 0x30);
        $signedDigest = self::attribute($token, $signer[3], 0xA0, self::MESSAGE_DIGEST);
        $algorithm = $digest === null || $digest === [] ? null : self::DIGESTS[self::value($token, $digest[0])] ?? null;
        if ($identifier === null || count($identifier) !== 2 || $algorithm === null || $signedDigest === null || $signedDigest['tag'] !== 0x04 || $signer[5]['tag'] !== 0x04) {
            return $unsigned;
        }
        $certificate = null;
        foreach ($certificates as $der) {
            $parts = self::certificateParts($der);
            if ($parts !== null && $parts['issuer'] === self::bytes($token, $identifier[0]) && $parts['serial'] === self::bytes($token, $identifier[1])) {
                $certificate = $der;
            }
        }
        $key = $certificate === null ? false : openssl_pkey_get_public(self::pem($certificate));
        // The signature covers the attributes encoded as a SET, whose tag replaces the [0] they are stored under.
        $attributes = "\x31" . substr(self::bytes($token, $signer[3]), 1);
        if ($certificate === null || $key === false || openssl_verify($attributes, self::value($token, $signer[5]), $key, $algorithm) !== 1
            || !hash_equals(hash($algorithm, self::value($token, $content['content']), true), self::value($token, $signedDigest))) {
            return 'its timestamp does not hold the signature its timestamping authority made, so the timestamp was changed after it was made';
        }
        $dates = openssl_x509_parse(self::pem($certificate));
        $usages = array_map('trim', explode(',', Cast::toString(Cast::toStringKeyedArray(is_array($dates) ? $dates['extensions'] ?? [] : [])['extendedKeyUsage'] ?? '')));
        if (!in_array(self::TIME_STAMPING, $usages, true)) {
            return 'its timestamp was signed with a certificate that is not for timestamping';
        }

        return self::chainProblem(
            $certificate,
            $certificates,
            $authority,
            "its timestamp does not chain to {$name}, the timestamping authority " . self::TIMESTAMP_ISSUER_FILE . ' pins',
        );
    }

    /**
     * The identity object identifier the file pins, its first line that is not empty and is not a
     * comment, or null when it pins none that Artifact Signing could have written.
     */
    private static function pinnedIdentity(string $file): ?string
    {
        foreach (preg_split('/\R/', $file) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            return preg_match('/\A1\.3\.6\.1\.4\.1\.311\.97(\.\d{1,10}){2,}\z/', $line) === 1 && $line !== '1.3.6.1.4.1.311.97.1.0' ? $line : null;
        }

        return null;
    }

    /**
     * Why the certificates do not lead from the signer's `$current` to one `$authority` issued, which
     * `$chain` says, or null when they do.
     *
     * @param list<string> $certificates
     */
    private static function chainProblem(string $current, array $certificates, \OpenSSLCertificate $authority, string $chain): ?string
    {
        for ($step = 0; $step < self::MOST_STEPS; $step++) {
            if (openssl_x509_verify(self::pem($current), $authority) === 1) {
                return null;
            }
            $next = null;
            foreach ($certificates as $candidate) {
                if ($candidate !== $current && openssl_x509_verify(self::pem($current), self::pem($candidate)) === 1) {
                    $next = $candidate;
                }
            }
            if ($next === null) {
                return $chain;
            }
            $current = $next;
        }

        return $chain;
    }

    /**
     * The `$algorithm` digest of the file's bytes in `$ranges`, each a start and an end, read a
     * piece at a time, because a Setup is larger than a release should hold in memory.
     *
     * @param list<array{int, int}> $ranges
     */
    private static function fileDigest(string $path, string $algorithm, array $ranges): string
    {
        $context = hash_init($algorithm);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        foreach ($ranges as [$from, $to]) {
            fseek($handle, $from);
            for ($left = $to - $from; $left > 0; $left -= strlen($piece)) {
                $piece = fread($handle, min($left, 1_048_576));
                if ($piece === false || $piece === '') {
                    break;
                }
                hash_update($context, $piece);
            }
        }
        fclose($handle);

        return hash_final($context, true);
    }

    /**
     * What the signed data holds of its one signer and its content: the certificates it carries in
     * DER; the issuer and the serial number of the signer's certificate; the signed attributes as
     * their signature covers them, the signature, and its digest; the content's value and the digest
     * the attributes carry of it; the file's digest the content carries; and the digest a timestamp
     * among the signer's unsigned attributes carries, which is empty when that timestamp cannot be
     * read, or null when there is none, with the time the timestamp names, and the timestamp itself,
     * which is empty when there is none. Null when the data is not
     * Authenticode signed data with one signer and signed attributes.
     *
     * @return array{certificates: list<string>, issuer: string, serial: string, attributes: string, signature: string, digest: string, content: string, signedDigest: string, fileDigest: array{algorithm: string, digest: string}, timestamp: array{algorithm: string, digest: string, time: int|null}|null, token: string}|null
     */
    private static function readSignedData(string $der): ?array
    {
        $data = self::signedDataFields($der);
        $content = $data === null ? null : self::encapsulated($der, $data);
        if ($data === null || count($data) < 4 || $content === null || $content['type'] !== self::INDIRECT_DATA) {
            return null;
        }
        $indirect = self::children($der, $content['content'], 0x30);
        $fileDigest = $indirect === null || count($indirect) !== 2 ? null : self::digestInfo($der, $indirect[1]);
        $certificates = [];
        foreach ($data as $part) {
            foreach ($part['tag'] === 0xA0 ? self::children($der, $part, 0xA0) ?? [] : [] as $certificate) {
                $certificates[] = self::bytes($der, $certificate);
            }
        }
        $signers = self::children($der, $data[count($data) - 1], 0x31);
        $signer = $signers === null || count($signers) !== 1 ? null : self::children($der, $signers[0], 0x30);
        if ($fileDigest === null || $signer === null || count($signer) < 6) {
            return null;
        }
        $identifier = self::children($der, $signer[1], 0x30);
        $digest = self::children($der, $signer[2], 0x30);
        $signedDigest = self::attribute($der, $signer[3], 0xA0, self::MESSAGE_DIGEST);
        $signature = $signer[5];
        if ($identifier === null || count($identifier) !== 2 || $digest === null || $digest === [] || $signedDigest === null
            || $signedDigest['tag'] !== 0x04 || $signature['tag'] !== 0x04) {
            return null;
        }
        $algorithm = self::DIGESTS[self::value($der, $digest[0])] ?? null;
        if ($algorithm === null) {
            return null;
        }
        $token = isset($signer[6]) ? self::attribute($der, $signer[6], 0xA1, self::TIMESTAMP) : null;

        return [
            'certificates' => $certificates,
            'issuer'       => self::bytes($der, $identifier[0]),
            'serial'       => self::bytes($der, $identifier[1]),
            // The signature covers the attributes encoded as a SET, whose tag replaces the [0] they are stored under.
            'attributes'   => "\x31" . substr(self::bytes($der, $signer[3]), 1),
            'signature'    => self::value($der, $signature),
            'digest'       => $algorithm,
            // The digest covers the value of the content, without its own tag and length.
            'content'      => self::value($der, $content['content']),
            'signedDigest' => self::value($der, $signedDigest),
            'fileDigest'   => $fileDigest,
            'timestamp'    => $token === null ? null : self::timestampDigest(self::bytes($der, $token)) ?? ['algorithm' => 'sha256', 'digest' => '', 'time' => null],
            'token'        => $token === null ? '' : self::bytes($der, $token),
        ];
    }

    /**
     * The digest an RFC 3161 timestamp carries of what it was made for, and the time it names, or
     * null when `$token` is not signed data holding timestamp information. The time is null when
     * it cannot be read.
     *
     * @return array{algorithm: string, digest: string, time: int|null}|null
     */
    private static function timestampDigest(string $token): ?array
    {
        $data = self::signedDataFields($token);
        $content = $data === null ? null : self::encapsulated($token, $data);
        if ($content === null || $content['type'] !== self::TIMESTAMP_INFO || $content['content']['tag'] !== 0x04) {
            return null;
        }
        $info = self::value($token, $content['content']);
        $fields = self::children($info, self::element($info, 0, strlen($info)), 0x30);

        $digest = $fields === null || count($fields) < 5 ? null : self::digestInfo($info, $fields[2]);
        if ($fields === null || $digest === null) {
            return null;
        }
        // The fields are the version, the policy, the digest, the serial number, and the time, a
        // GeneralizedTime in UTC that may carry fractions of a second.
        $time = $fields[4]['tag'] === 0x18 && preg_match('/\A(\d{14})(?:\.\d+)?Z\z/', self::value($info, $fields[4]), $match) === 1
            ? \DateTimeImmutable::createFromFormat('!YmdHis', $match[1], new \DateTimeZone('UTC'))
            : false;

        return $digest + ['time' => $time === false ? null : $time->getTimestamp()];
    }

    /**
     * The fields of the PKCS #7 signed data in the content info `$der`, or null when it holds none.
     *
     * @return list<array{tag: int, at: int, start: int, end: int}>|null
     */
    private static function signedDataFields(string $der): ?array
    {
        $info = self::children($der, self::element($der, 0, strlen($der)), 0x30);
        if ($info === null || count($info) < 2 || self::bytes($der, $info[0]) !== self::SIGNED_DATA) {
            return null;
        }
        $wrapped = self::children($der, $info[1], 0xA0);

        return $wrapped === null || count($wrapped) !== 1 ? null : self::children($der, $wrapped[0], 0x30);
    }

    /**
     * The type and the element of the content that signed data's fields hold, or null when they hold none.
     *
     * @param list<array{tag: int, at: int, start: int, end: int}> $fields
     * @return array{type: string, content: array{tag: int, at: int, start: int, end: int}}|null
     */
    private static function encapsulated(string $der, array $fields): ?array
    {
        $encapsulated = count($fields) < 3 ? null : self::children($der, $fields[2], 0x30);
        $wrapped = $encapsulated === null || count($encapsulated) !== 2 ? null : self::children($der, $encapsulated[1], 0xA0);

        return $encapsulated === null || $wrapped === null || count($wrapped) !== 1 ? null : ['type' => self::bytes($der, $encapsulated[0]), 'content' => $wrapped[0]];
    }

    /**
     * The digest algorithm and the digest of the DigestInfo `$element`, or null when it is none or
     * names a digest the release does not know.
     *
     * @param array{tag: int, at: int, start: int, end: int} $element
     * @return array{algorithm: string, digest: string}|null
     */
    private static function digestInfo(string $der, array $element): ?array
    {
        $info = self::children($der, $element, 0x30);
        $algorithm = $info === null || count($info) !== 2 ? null : self::children($der, $info[0], 0x30);
        $name = $algorithm === null || $algorithm === [] ? null : self::DIGESTS[self::value($der, $algorithm[0])] ?? null;

        return $info === null || $name === null || $info[1]['tag'] !== 0x04 ? null : ['algorithm' => $name, 'digest' => self::value($der, $info[1])];
    }

    /**
     * The first value of the attribute `$type` among the attributes in `$set`, which must carry
     * `$tag`, or null when there is none.
     *
     * @param array{tag: int, at: int, start: int, end: int} $set
     * @return array{tag: int, at: int, start: int, end: int}|null
     */
    private static function attribute(string $der, array $set, int $tag, string $type): ?array
    {
        foreach (self::children($der, $set, $tag) ?? [] as $attribute) {
            $parts = self::children($der, $attribute, 0x30);
            if ($parts !== null && count($parts) === 2 && self::bytes($der, $parts[0]) === $type) {
                return self::children($der, $parts[1], 0x31)[0] ?? null;
            }
        }

        return null;
    }

    /**
     * The DER element, with its tag and length.
     *
     * @param array{tag: int, at: int, start: int, end: int} $element
     */
    private static function bytes(string $der, array $element): string
    {
        return substr($der, $element['at'], $element['end'] - $element['at']);
    }

    /**
     * The contents of the DER element, without its tag and length.
     *
     * @param array{tag: int, at: int, start: int, end: int} $element
     */
    private static function value(string $der, array $element): string
    {
        return substr($der, $element['start'], $element['end'] - $element['start']);
    }

    /**
     * The issuer and the serial number of a certificate in DER, each with its tag and length, or
     * null when it is no certificate.
     *
     * @return array{issuer: string, serial: string}|null
     */
    private static function certificateParts(string $der): ?array
    {
        $certificate = self::children($der, self::element($der, 0, strlen($der)), 0x30);
        $fields = $certificate === null || $certificate === [] ? null : self::children($der, $certificate[0], 0x30);
        // The version is an explicit [0] before the serial number, which a version 1 certificate leaves out.
        $first = $fields !== null && $fields !== [] && $fields[0]['tag'] === 0xA0 ? 1 : 0;
        if ($fields === null || count($fields) < $first + 3) {
            return null;
        }

        return [
            'issuer' => substr($der, $fields[$first + 2]['at'], $fields[$first + 2]['end'] - $fields[$first + 2]['at']),
            'serial' => substr($der, $fields[$first]['at'], $fields[$first]['end'] - $fields[$first]['at']),
        ];
    }

    /**
     * The DER element at `$at`: its tag, where it begins, where its contents begin, and where it
     * ends, or null when it does not fit before `$limit`. DER always gives a definite length.
     *
     * @return array{tag: int, at: int, start: int, end: int}|null
     */
    private static function element(string $der, int $at, int $limit): ?array
    {
        if ($at + 2 > $limit) {
            return null;
        }
        $length = ord($der[$at + 1]);
        $start = $at + 2;
        if ($length === 0x80 || $length > 0x84) {
            return null;
        }
        if ($length > 0x80) {
            $bytes = $length - 0x80;
            if ($start + $bytes > $limit) {
                return null;
            }
            $length = 0;
            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($der[$start + $i]);
            }
            $start += $bytes;
        }
        if ($start + $length > $limit) {
            return null;
        }

        return ['tag' => ord($der[$at]), 'at' => $at, 'start' => $start, 'end' => $start + $length];
    }

    /**
     * The elements inside `$parent`, which must carry `$tag`, or null when it does not or when they
     * do not fill it exactly.
     *
     * @param array{tag: int, at: int, start: int, end: int}|null $parent
     * @return list<array{tag: int, at: int, start: int, end: int}>|null
     */
    private static function children(string $der, ?array $parent, int $tag): ?array
    {
        if ($parent === null || $parent['tag'] !== $tag) {
            return null;
        }
        $children = [];
        for ($at = $parent['start']; $at < $parent['end']; $at = $child['end']) {
            $child = self::element($der, $at, $parent['end']);
            if ($child === null) {
                return null;
            }
            $children[] = $child;
        }

        return $children;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    private static function uint32(string $bytes, int $offset): int
    {
        $number = unpack('V', substr($bytes, $offset, 4) . "\0\0\0\0");

        return is_array($number) && is_int($number[1] ?? null) ? $number[1] : 0;
    }

    private static function uint16(string $bytes, int $offset): int
    {
        $number = unpack('v', substr($bytes, $offset, 2) . "\0\0");

        return is_array($number) && is_int($number[1] ?? null) ? $number[1] : 0;
    }
}

/**
 * Finds a release's built files and checks each one against the release.
 *
 * `deploy/build.ps1` writes `<file>.build.json` beside each package and image it builds, with the
 * version, the commit, whether it carries the provider keys and the SHA-256. A folder may hold
 * other builds. A file whose version and commit both belong to another build is passed over, and
 * one that matches only half is refused.
 */
final class ReleaseInputs
{
    /** Each kind of build record, with the first bytes its file must have. */
    public const array KINDS = [
        'windows'      => 'MZ',
        'deb'          => "!<arch>\n",
        'rpm'          => "\xED\xAB\xEE\xDB",
        'arch'         => "\x28\xB5\x2F\xFD",
        'macos-server' => "\x1F\x8B",
        'docker-amd64' => '',
        'docker-arm64' => '',
    ];

    /** The inputs with no build record, which carry their own proof. */
    public const array OTHERS = ['macos', 'sources-x86_64', 'sources-aarch64', 'runtime-windows', 'runtime-macos', 'runtime-sources'];

    private const string RECORD = '.build.json';

    /** rpm's tags for a DSA and an RSA signature of the package's header. */
    private const array RPM_SIGNATURES = [267, 268];

    /** Folders a build fills with copies, which hold no finished file. */
    private const array SKIPPED = ['.git', 'node_modules', 'vendor', 'stage', 'target'];

    /** @var list<string> */
    public array $problems = [];

    /** @var array<string, ReleaseInput> */
    public array $found = [];

    /** The team the macOS server tarball is signed by, which the disk image must share. */
    private ?string $macServerTeam = null;

    /**
     * @param list<string> $folders  The folders the built files are in.
     * @param list<string> $standIns The kinds a dry run takes without their proof.
     */
    public function __construct(
        private readonly ReleaseFacts $facts,
        array $folders,
        private readonly array $standIns = [],
        bool $dryRun = false,
    ) {
        $files = [];
        foreach ($folders as $folder) {
            if (!is_dir($folder)) {
                $this->problems[] = "{$folder} is not a folder.";
                continue;
            }
            $files = [...$files, ...self::files($folder, array_column($this->facts->builders, 'name'))];
        }

        $keyProblem = SignedFeedFile::keyProblem($this->facts->keys);
        if ($keyProblem !== null && !$dryRun) {
            $this->problems[] = $keyProblem;
        }
        $records = self::records($files);
        foreach (array_keys(self::KINDS) as $kind) {
            $this->takeRecorded($kind, $records[$kind] ?? []);
        }
        $this->takeMacApp($files);
        $this->takeSources('sources-x86_64', 'linux-x86_64', ReleaseFile::SourcesX64, $files);
        $this->takeSources('sources-aarch64', 'linux-aarch64', ReleaseFile::SourcesArm64, $files);
        $this->takeBuilderFiles($files);
    }

    /**
     * @param list<string> $named The names of files that have no mark of their own.
     * @return list<string>
     */
    private static function files(string $folder, array $named): array
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS),
            static fn(SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), self::SKIPPED, true),
        ));
        $files = [];
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && (preg_match('/(?:\.build\.json|\.dmg|-sources\.tar)$/D', $file->getFilename()) === 1 || in_array($file->getFilename(), $named, true))) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $files
     * @return array<string, list<array{path: string, record: array<array-key, mixed>}>>
     */
    private static function records(array $files): array
    {
        $records = [];
        foreach ($files as $file) {
            if (!str_ends_with($file, self::RECORD)) {
                continue;
            }
            /** @var mixed $record */
            $record = json_decode((string) file_get_contents($file), true);
            $kind = is_array($record) ? $record['kind'] ?? null : null;
            // The Linux runtime's own record names no kind.
            if (is_array($record) && is_string($kind) && isset(self::KINDS[$kind])) {
                $records[$kind][] = ['path' => substr($file, 0, -strlen(self::RECORD)), 'record' => $record];
            }
        }

        return $records;
    }

    /** @param list<array{path: string, record: array<array-key, mixed>}> $records */
    private function takeRecorded(string $kind, array $records): void
    {
        $standIn = in_array($kind, $this->standIns, true);
        $others = [];
        $matches = [];
        foreach ($records as ['path' => $path, 'record' => $record]) {
            $version = is_string($record['version'] ?? null) ? $record['version'] : '';
            $commit = is_string($record['commit'] ?? null) ? $record['commit'] : '';
            $sameVersion = $version === $this->facts->version;
            $sameCommit = $commit === $this->facts->commit;
            $named = sprintf('%s is %s of commit %s', basename($path), $version, substr($commit, 0, 9));
            if ($standIn || ($sameVersion && $sameCommit)) {
                $matches[] = ['path' => $path, 'record' => $record];
            } elseif ($sameVersion || $sameCommit) {
                $this->problems[] = "{$kind}: {$named}, and the release is {$this->facts->version} of commit " . substr($this->facts->commit, 0, 9) . '.';
            } else {
                $others[] = $named;
            }
        }

        if ($matches === []) {
            $this->problems[] = "{$kind}: there is none of {$this->facts->version}, commit " . substr($this->facts->commit, 0, 9) . '.'
                . ($others === [] ? '' : ' Passed over: ' . implode('; ', array_slice($others, -3)) . '.');

            return;
        }

        $inputs = [];
        foreach ($matches as ['path' => $path, 'record' => $record]) {
            $input = $this->checked($kind, $path, $record, $standIn);
            if ($input !== null) {
                $inputs[$input->sha256] = $input;
            }
        }
        if (count($inputs) > 1) {
            $this->problems[] = "{$kind}: two different files are of this release: " . implode(' and ', array_map(static fn(ReleaseInput $i): string => $i->path, array_values($inputs))) . '.';
        } elseif ($inputs !== []) {
            $this->found[$kind] = array_first($inputs);
        }
    }

    /**
     * Why the PowerShell scripts a Setup installs are not all signed, by its build record, or null
     * when every one is.
     *
     * The record's `scripts` lists every script build-installer.ps1 staged, by its path below the
     * program folder, and `signed_scripts` those it signed. A record without a list of scripts comes
     * from a build that did not look at them, so it shows nothing and is refused too.
     *
     * @param array<array-key, mixed> $record
     */
    private static function unsignedScripts(array $record): ?string
    {
        $scripts = self::paths($record['scripts'] ?? null);
        if ($scripts === []) {
            return 'its build record lists no PowerShell script, so nothing shows that the scripts it installs are signed';
        }
        $unsigned = array_values(array_diff($scripts, self::paths($record['signed_scripts'] ?? null)));
        if ($unsigned === []) {
            return null;
        }

        return sprintf(
            '%d of its %d PowerShell scripts %s not signed: %s',
            count($unsigned),
            count($scripts),
            count($unsigned) === 1 ? 'is' : 'are',
            implode(', ', $unsigned),
        );
    }

    /**
     * A build record's list of paths, or an empty list for anything else.
     *
     * @return list<string>
     */
    private static function paths(mixed $list): array
    {
        $paths = [];
        foreach (is_array($list) && array_is_list($list) ? $list : [] as $path) {
            if (!is_string($path)) {
                return [];
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /** @param array<array-key, mixed> $record */
    private function checked(string $kind, string $path, array $record, bool $standIn): ?ReleaseInput
    {
        $name = basename($path);
        if (!is_file($path)) {
            $this->problems[] = "{$kind}: {$name} has a build record and no file.";

            return null;
        }

        $input = self::input($kind, $path);
        if ($input->sha256 !== ($record['sha256'] ?? null) || $input->size !== ($record['size'] ?? null)) {
            $this->problems[] = "{$kind}: {$name} is not the file its build record describes.";

            return null;
        }
        if (!$standIn && ($record['clean'] ?? null) !== true) {
            $this->problems[] = "{$kind}: {$name} was built from a checkout with uncommitted changes.";

            return null;
        }
        if (!$standIn && ($record['provider_keys'] ?? null) !== true) {
            $this->problems[] = "{$kind}: {$name} was built without the TMDB and TheTVDB project keys.";

            return null;
        }
        if (!str_starts_with((string) file_get_contents($path, false, null, 0, 8), self::KINDS[$kind])) {
            $this->problems[] = "{$kind}: {$name} is not that kind of file.";

            return null;
        }
        $unsigned = $kind === 'windows' && !$standIn ? AuthenticodeSignature::problem($path, $this->facts->codeSigningIssuer, $this->facts->codeSigningIdentity, $this->facts->timestampIssuer) ?? self::unsignedScripts($record) : null;
        if ($unsigned !== null) {
            $this->problems[] = "{$kind}: {$name} cannot be published, because {$unsigned}. Build it again with TABULARR_WINDOWS_SIGNING naming the signing file, as docs/PACKAGING.md \"Signing the Windows programs\" describes, and prepare the release again.";

            return null;
        }
        $serverSignature = $kind === 'macos-server' && !$standIn ? MacServerTarball::signature($path) : null;
        $this->macServerTeam = $serverSignature['team'] ?? $this->macServerTeam;
        $unsignedServer = $serverSignature['problem'] ?? null;
        if ($unsignedServer !== null) {
            $this->problems[] = "{$kind}: {$name} cannot be published, because {$unsignedServer}. Build it again with TABULARR_SIGNING_IDENTITY naming the signing file, as docs/PACKAGING.md \"Developer ID signing\" describes, and prepare the release again.";

            return null;
        }
        if ($kind === 'rpm' && !$standIn && (!is_string($record['signed_by'] ?? null) || !self::isSignedRpm($path))) {
            $this->problems[] = "{$kind}: {$name} is not signed. Sign it once with deploy\\repository\\repository.ps1 sign, and prepare the release again.";

            return null;
        }
        $image = str_starts_with($kind, 'docker-') ? $this->imageProblem(substr($kind, 7), $path, $standIn) : null;
        if ($image !== null) {
            $this->problems[] = "{$kind}: {$name} {$image}.";

            return null;
        }

        return $input;
    }

    private function imageProblem(string $architecture, string $path, bool $standIn): ?string
    {
        $config = ImageArchive::config($path);
        if ($config === null) {
            return 'is not an image archive';
        }
        if ($config['architecture'] !== $architecture) {
            return "holds an image for {$config['architecture']}";
        }
        if ($standIn) {
            return null;
        }
        $version = $config['labels']['org.opencontainers.image.version'] ?? '';
        $revision = $config['labels']['org.opencontainers.image.revision'] ?? '';
        if ($version !== $this->facts->version) {
            return 'holds an image labeled ' . (is_string($version) && $version !== '' ? $version : 'with no version');
        }
        if (($config['labels']['com.tabularr.without-provider-keys'] ?? null) !== '') {
            return 'holds an image built without the TMDB and TheTVDB project keys';
        }

        return is_string($revision) && strlen($revision) >= 7 && str_starts_with($this->facts->commit, $revision)
            ? null
            : 'holds an image of another commit';
    }

    /** @param list<string> $files */
    private function takeMacApp(array $files): void
    {
        $standIn = in_array('macos', $this->standIns, true);
        $named = 'Tabularr-' . $this->facts->version . '.dmg';
        $images = array_values(array_filter($files, static fn(string $file): bool => str_ends_with($file, '.dmg') && ($standIn || basename($file) === $named)));
        $hashes = [];
        foreach ($images as $image) {
            $hashes[(string) hash_file('sha256', $image)] = $image;
        }
        if (count($hashes) !== 1) {
            $this->problems[] = $hashes === []
                ? "macos: there is no {$named}."
                : 'macos: two different disk images are of this release: ' . implode(' and ', $hashes) . '.';

            return;
        }

        $path = array_first($hashes);
        $image = DiskImage::open($path);
        if ($image === null) {
            $this->problems[] = 'macos: ' . basename($path) . ' is not a disk image.';

            return;
        }
        if (!$standIn) {
            $problem = $image->signatureProblem();
            if ($problem !== null) {
                $this->problems[] = 'macos: ' . basename($path) . ' cannot be published, because ' . $problem . '.';

                return;
            }
            $stamp = $image->stamp();
            if ($stamp === null || !str_contains('.' . $this->facts->version . '-', '.' . $stamp['build'] . '-') || !str_starts_with($this->facts->commit, $stamp['commit'])) {
                $this->problems[] = 'macos: ' . basename($path) . ' holds an app of ' . ($stamp === null ? 'no known build' : "build {$stamp['build']}, commit {$stamp['commit']}") . '.';

                return;
            }
            // The image has no build record. The tarball it was made from has one, which says
            // that the checkout was clean and the provider keys are in it.
            $server = $this->found['macos-server'] ?? null;
            if ($server !== null && $stamp['server'] !== $server->sha256) {
                $this->problems[] = 'macos: ' . basename($path) . ' was made from another server tarball than ' . basename($server->path) . '.';

                return;
            }
            // The Mac window trusts a Server by the team of its own signature, which is the image's.
            $team = $image->team();
            if ($server !== null && $this->macServerTeam !== null && $team !== $this->macServerTeam) {
                $this->problems[] = 'macos: ' . basename($path) . ' is signed by the team ' . $team . ' and ' . basename($server->path) . ' by the team ' . $this->macServerTeam
                    . ', so the Mac window of this release would refuse the Server that Homebrew installs. Build both with TABULARR_SIGNING_IDENTITY naming the one signing file, as docs/PACKAGING.md "Developer ID signing" describes, and prepare the release again.';

                return;
            }
        }
        $this->found['macos'] = self::input('macos', $path);
    }

    /** @param list<string> $files */
    private function takeSources(string $kind, string $platform, ReleaseFile $file, array $files): void
    {
        $standIn = in_array($kind, $this->standIns, true);
        $name = $file->fileName($this->facts->version);
        if (!$standIn && $this->facts->runtimes[$platform] === '') {
            $this->problems[] = "{$kind}: deploy/frankenphp.json pins no {$platform} runtime yet.";
        }

        $wrong = null;
        $inputs = [];
        foreach ($files as $path) {
            if (basename($path) !== $name) {
                continue;
            }
            $recipe = substr($name, 0, -4) . '/recipe/deploy/linux/frankenphp-build.json';
            if (!$standIn && TarFile::read($path, $recipe) !== $this->facts->recipe) {
                $wrong ??= 'is the sources of another runtime recipe';
            } elseif (!$standIn && !TarFile::isComplete($path)) {
                $wrong = 'is cut off or damaged';
            } else {
                $input = self::input($kind, $path);
                $inputs[$input->sha256] = $input;
            }
        }
        if (count($inputs) > 1) {
            $this->problems[] = "{$kind}: two different files are of this release: " . implode(' and ', array_map(static fn(ReleaseInput $i): string => $i->path, array_values($inputs))) . '.';
        } elseif ($inputs === []) {
            $this->problems[] = $wrong === null ? "{$kind}: there is no {$name}." : "{$kind}: {$name} {$wrong}.";
        } else {
            $this->found[$kind] = array_first($inputs);
        }
    }

    /**
     * Takes the file each pin names, and no other of its name.
     *
     * @param list<string> $files
     */
    private function takeBuilderFiles(array $files): void
    {
        foreach (array_unique([...BuilderFiles::REQUIRED, ...array_keys($this->facts->builders)]) as $kind) {
            $standIn = in_array($kind, $this->standIns, true);
            ['name' => $name, 'sha256' => $sha256] = $this->facts->builders[$kind] ?? ['name' => '', 'sha256' => ''];
            if ($name === '' || ($sha256 === '' && !$standIn)) {
                $this->problems[] = "{$kind}: the tagged commit pins none.";
                continue;
            }

            $other = null;
            foreach ($files as $path) {
                if (basename($path) !== $name) {
                    continue;
                }
                $input = self::input($kind, $path);
                if ($standIn || hash_equals($sha256, $input->sha256)) {
                    $this->found[$kind] = $input;
                    continue 2;
                }
                $other ??= $input;
            }
            $this->problems[] = $other === null
                ? "{$kind}: there is no {$name}. " . BuilderFiles::ORIGINS[$kind]
                : "{$kind}: {$other->path} is not the pinned file. Expected SHA-256 {$sha256}, actual {$other->sha256}.";
        }
        if (!str_starts_with($this->facts->notices, 'Third-party notices for ')) {
            $this->problems[] = 'The tagged commit carries no ' . BuilderFiles::NOTICES . ', which holds the licenses of the files a release hands out.';
        }
    }

    /**
     * Whether an `.rpm` carries a signature. Its signature header follows the 96 byte lead: 8 bytes,
     * the number of entries, the size of the data, and 16 bytes for each entry, which start with a tag.
     * `repository.ps1 sign` checks the signature itself before it writes the record.
     */
    private static function isSignedRpm(string $path): bool
    {
        $head = (string) file_get_contents($path, false, null, 96, 16);
        if (strlen($head) !== 16 || !str_starts_with($head, "\x8E\xAD\xE8")) {
            return false;
        }
        $count = self::uint32($head, 8);
        $entries = $count > 256 ? '' : (string) file_get_contents($path, false, null, 112, $count * 16);
        for ($offset = 0; $offset + 16 <= strlen($entries); $offset += 16) {
            if (in_array(self::uint32($entries, $offset), self::RPM_SIGNATURES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function uint32(string $bytes, int $offset): int
    {
        $number = unpack('N', substr($bytes, $offset, 4));

        return is_array($number) && is_int($number[1] ?? null) ? $number[1] : 0;
    }

    private static function input(string $kind, string $path): ReleaseInput
    {
        return new ReleaseInput($kind, $path, (string) hash_file('sha256', $path), (int) filesize($path));
    }
}

/**
 * The update feed as the website serves it, and the release list inside it.
 *
 * `tools/prepare-release.php` writes the list, `deploy/release-signing/signing.py` signs it, and
 * the app reads only a signed one.
 */
final class SignedFeedFile
{
    /** The name every real key carries. A throwaway key has another. */
    public const string IDENTITY = 'releases@tabularr.com';

    /** The release list inside the feed, checked to be one this command can keep the channels of. */
    public static function payload(string $document): string
    {
        /** @var mixed $decoded */
        $decoded = json_decode($document, true);
        $payload = is_array($decoded) && is_string($decoded['payload'] ?? null) ? base64_decode($decoded['payload'], true) : false;
        /** @var mixed $list */
        $list = json_decode((string) $payload, true);
        if ($payload === false || !is_array($list) || ($list['schema'] ?? null) !== 1 || !is_array($list['channels'] ?? null)) {
            throw new UnexpectedValueException('The feed the website serves now is not one this command can keep the channels of.');
        }

        return $payload;
    }

    /** The release list as the signing step reads it, which puts its own time into `issued`. */
    public static function unsigned(string $list): string
    {
        /** @var array<array-key, mixed> $decoded */
        $decoded = json_decode($list, true, flags: JSON_THROW_ON_ERROR);

        return json_encode(
            ['schema' => 1, 'issued' => '', 'channels' => (object) (is_array($decoded['channels'] ?? null) ? $decoded['channels'] : [])],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /** Why the keys a commit carries are not the release keys, or null when they are. */
    public static function keyProblem(string $file): ?string
    {
        $listed = 0;
        foreach (explode("\n", $file) as $line) {
            if (trim($line) === '' || str_starts_with($line, '#')) {
                continue;
            }
            $listed++;
            $key = App\Updates\UpdateSigningKey::parse($line);
            if ($key === null || $key->comment !== self::IDENTITY) {
                return 'The tagged commit carries a signing key that is not a release key.';
            }
        }

        return $listed === 2 ? null : "The tagged commit carries {$listed} signing keys, and a release carries two.";
    }

    /** Why the app would refuse this feed, or null when it reads it. */
    public static function problem(string $document, UpdateSigningKeys $keys): ?string
    {
        $opened = new UpdateFeedVerifier($keys)->open($document, []);

        return $opened->isFailure() ? $opened->getMessage() : null;
    }

    /** Whether a published file's `.sig` was made by one of the keys, for the downloads. */
    public static function isSigned(string $content, string $signature, UpdateSigningKeys $keys): bool
    {
        $parsed = UpdateSignature::fromArmor($signature);
        foreach ($parsed === null ? [] : $keys->keys as $key) {
            if ($parsed?->verifies($content, UpdateSignature::RELEASE, $key) === true) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Writes a release's upload folder, its checksums, the release list to sign, the download page's
 * entries, the Homebrew formula and the steps that publish them. It uploads and signs nothing.
 */
final readonly class ReleaseWriter
{
    /** The website's update feed and download entries, under the site's folder. */
    public const string FEED = 'public/updates.json';
    public const string DOWNLOADS = 'content/releases.yaml';

    /** What the signing step reads, under the release's folder. */
    public const string PAYLOAD = 'sign/updates-payload.json';
    public const string IMAGE = 'sign/image.json';

    /** Each platform of `releases.yaml` with the file it offers and what its button says. */
    private const array PLATFORMS = [
        'windows'  => [ReleaseFile::Windows, '64-bit'],
        'macos'    => [ReleaseFile::MacApp, 'Apple silicon'],
        'deb'      => [ReleaseFile::Deb, '64-bit Intel or AMD'],
        'rpm'      => [ReleaseFile::Rpm, '64-bit Intel or AMD'],
        'opensuse' => [ReleaseFile::Rpm, '64-bit Intel or AMD'],
        'arch'     => [ReleaseFile::Arch, '64-bit Intel or AMD'],
    ];

    /**
     * @param array<string, ReleaseInput> $inputs
     * @param array<string, list<string>> $beforeYouUpdate What each released version asks before an
     *                                                     update, from {@see ReleasePost::beforeYouUpdate()}.
     */
    public function __construct(
        private ReleaseFacts $facts,
        private array $inputs,
        private string $date,
        private bool $dryRun,
        private array $beforeYouUpdate = [],
    ) {}

    /**
     * Why the download page's steps would not work, or null. openSUSE's steps import the key that
     * signs the `.rpm` from the package repository, so a release waits for it.
     */
    public static function repositoryProblem(string $downloads): ?string
    {
        $address = preg_match("/^repository:\\h*['\"]?(https:\\S+?)['\"]?\\h*$/m", $downloads) === 1;

        return $address ? null : 'site/' . self::DOWNLOADS . ' names no package repository, and its steps need the key it serves. Set `repository`, land it, and build the packages again.';
    }

    /**
     * Writes everything into an empty folder, with the site's two files under `site/`.
     *
     * @param string $feed      The feed the website serves now, whose other channels are kept.
     * @param string $downloads The download page's entries now.
     * @param string $formula   The Homebrew formula's template.
     * @param string $post      The text of the GitHub release, from {@see ReleasePost}.
     */
    public function write(string $out, string $feed, string $downloads, string $formula, string $post): void
    {
        $upload = $out . '/' . ($this->dryRun ? 'DRY-RUN-do-not-upload' : 'upload');
        $sums = '';
        $files = $this->files();
        foreach ($files as $name => $input) {
            self::put($upload . '/' . $name, $input->path, true);
            if (hash_file('sha256', $upload . '/' . $name) !== $input->sha256) {
                throw new UnexpectedValueException("{$input->path} changed while it was copied.");
            }
            $sums .= $input->sha256 . '  ' . $name . "\n";
        }
        self::put($upload . '/' . BuilderFiles::NOTICES, $this->facts->notices);
        $sums .= hash('sha256', $this->facts->notices) . '  ' . BuilderFiles::NOTICES . "\n";
        self::put($upload . '/' . ReleaseFile::CHECKSUMS, $sums);
        self::put($out . '/' . self::PAYLOAD, $this->feed($feed));
        self::put($out . '/' . self::IMAGE, json_encode(
            ['image' => AppVersion::IMAGE, 'release' => $this->facts->release, 'version' => $this->facts->version],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ) . "\n");
        self::put($out . '/site/' . self::DOWNLOADS, $this->downloads($downloads));
        self::put($out . '/tap/tabularr.rb', $this->formula($formula));
        self::put($out . '/' . ReleasePost::FILE, $post);
        self::put($out . '/STEPS.md', $this->steps(basename($upload)));
    }

    /**
     * Writes an earlier commit's release list to sign again, and the download page beside it.
     */
    public static function withdraw(string $out, string $feed, string $downloads): void
    {
        $list = SignedFeedFile::unsigned(SignedFeedFile::payload($feed));
        if ($downloads === '') {
            throw new UnexpectedValueException('That commit has no download page.');
        }
        self::put($out . '/' . self::PAYLOAD, $list);
        self::put($out . '/site/' . self::DOWNLOADS, $downloads);
    }

    /** @return array<string, ReleaseInput> The files to upload by public name. */
    public function files(): array
    {
        $files = [];
        foreach (ReleaseFile::cases() as $file) {
            $files[$file->fileName($this->facts->version)] = $this->inputs[$file->value];
        }
        foreach ($this->facts->builders as $kind => ['name' => $name]) {
            $files[$name] = $this->inputs[$kind];
        }

        return $files;
    }

    /**
     * The release list with this release in its channel and the other channels kept.
     *
     * A stable release also replaces an older pre-release channel's entry, so an install that
     * follows that channel reaches 1.0.0 and the channels after it.
     */
    public function feed(string $current): string
    {
        /** @var array{channels: array<string, mixed>} $list */
        $list = json_decode(SignedFeedFile::payload($current), true);
        $channels = $list['channels'];
        $entries = [];
        foreach ([ReleaseFile::Windows, ReleaseFile::MacApp, ReleaseFile::Deb, ReleaseFile::Rpm, ReleaseFile::Arch] as $file) {
            $input = $this->inputs[$file->value];
            $entries[$file->value] = [
                'url'    => $this->facts->downloadUrl($file->fileName($this->facts->version)),
                'sha256' => $input->sha256,
                'size'   => $input->size,
            ];
        }
        $entry = [
            'version'   => $this->facts->version,
            'released'  => $this->date,
            'notes_url' => $this->facts->notesUrl(),
            'files'     => $entries,
        ];
        $asked = [];
        foreach ($this->beforeYouUpdate as $version => $items) {
            $asked[] = ['version' => $version, 'items' => $items];
        }
        if ($asked !== []) {
            $entry['before_you_update'] = $asked;
        }
        $channels[$this->facts->channel] = $entry;
        foreach ($this->facts->channel === AppVersion::STABLE_CHANNEL ? $channels : [] as $channel => $other) {
            $version = is_array($other) && is_string($other['version'] ?? null) ? $other['version'] : '';
            if (AppVersion::isNewerThan($this->facts->version, $version)) {
                $channels[$channel] = $entry;
            }
        }

        return SignedFeedFile::unsigned(json_encode(['channels' => $channels], JSON_THROW_ON_ERROR));
    }

    /** The download page's entries, edited in place so the comments and the steps stay as written. */
    public function downloads(string $yaml): string
    {
        $yaml = self::set($yaml, '/^version:.*$/m', "version: '{$this->facts->release}'");
        // The website writes the version as the release is named, as the preset website does.
        $yaml = self::set($yaml, '/^label:.*$/m', "label: '{$this->facts->release}'");
        $yaml = self::set($yaml, '/^checksums:.*$/m', 'checksums: ' . $this->facts->downloadUrl(ReleaseFile::CHECKSUMS));
        // The three websites go live together, so a release keeps both links in place.
        $yaml = self::set($yaml, '/^presets:.*$/m', 'presets: ' . SiteUrls::PRESETS);
        $yaml = self::set($yaml, '/^feedback:.*$/m', 'feedback: ' . SiteUrls::FEEDBACK);
        foreach (self::PLATFORMS as $id => [$file, $detail]) {
            $name = $file->fileName($this->facts->version);
            $input = $this->inputs[$file->value];
            $yaml = self::setInPlatform($yaml, $id, '/^    files:.*\n(?:      .*\n)*/m', "    files:\n"
                . "      - name: {$name}\n"
                . "        detail: {$detail}\n"
                . "        size: {$input->size}\n"
                . "        sha256: {$input->sha256}\n"
                . '        url: ' . $this->facts->downloadUrl($name) . "\n");
        }

        return self::setInPlatform($yaml, 'docker', '/^    image:.*\n/m', '    image: ' . AppVersion::IMAGE . ':' . AppVersion::IMAGE_TAG . "\n");
    }

    public function formula(string $template): string
    {
        $name = ReleaseFile::MacServer->fileName($this->facts->version);
        $formula = self::set($template, '/^  url ".*"$/m', '  url "' . $this->facts->downloadUrl($name) . '"');
        $formula = self::set($formula, '/^  version ".*"$/m', '  version "' . $this->facts->version . '"');

        return self::set($formula, '/^  sha256 ".*"$/m', '  sha256 "' . $this->inputs['macos-server']->sha256 . '"');
    }

    private function steps(string $upload): string
    {
        $release = $this->facts->release;
        $title = $this->facts->title();
        $post = ReleasePost::FILE;
        $image = AppVersion::IMAGE;
        // The packages' own spelling, which sorts a beta before its release.
        $packages = str_replace('-', '~', $this->facts->version);
        $load = '';
        foreach (['amd64', 'arm64'] as $architecture) {
            $input = $this->inputs['docker-' . $architecture];
            $load .= 'docker load -i ' . basename($input->path) . "\n"
                . "docker tag tabularr:dev {$image}:{$release}-{$architecture}\n"
                . "docker push {$image}:{$release}-{$architecture}\n";
        }
        $websites = <<<'MARKDOWN'
            7. Upload the preset website and the feedback website, each to its own account. Each command builds its website from master, sends it, checks the host, and switches to it, as site/README.md "Uploading the websites" describes. Both go up before the website that links to them.

            ```
            php tools/upload-website.php presets
            php tools/upload-website.php feedback
            ```

            8. Upload the website. It carries `updates.json`, so this is the step that offers the release to every install. Then check that the hosts are of this release and share one header and footer.

            ```
            php tools/upload-website.php site
            php tools/prepare-release.php verify --hosts
            ```
            MARKDOWN;
        $warning = $this->dryRun ? "**This is a dry run. Publish nothing from this folder.**\n\n" : '';

        return <<<MARKDOWN
            # Publishing {$release}

            {$warning}Packages {$this->facts->version}, commit {$this->facts->commit}. docs/VERSIONING.md "Publish a release" explains each step.

            1. Push the image, from the folder that holds the two archives on a machine with Docker.

            ```
            {$load}docker buildx imagetools create -t {$image}:{$release} {$image}:{$release}-amd64 {$image}:{$release}-arm64
            docker buildx imagetools inspect {$image}:{$release}
            ```

            The last command lists linux/amd64 and linux/arm64, and its `Digest` line is the digest of the next step. On the first release, make the package public in the organization's package settings.

            2. Sign the release in the repository's folder. It asks for the passphrase, and it writes the two `.sig` files, `IMAGE-DIGEST`, and `site/public/updates.json` into this folder.

            ```
            deploy\\release-signing\\signing.ps1 sign -Release <this folder> -ImageDigest sha256:<the digest>
            ```

            3. Create the release on GitHub as a draft from the tag `v{$release}`, with the title `{$title}` and the text of `{$post}`. Upload every file in `{$upload}/`, and publish it. Leave "Set as a pre-release" off and "Set as the latest release" on. Then point the image's `latest` at it.

            ```
            docker buildx imagetools create -t {$image}:latest {$image}:{$release}
            ```

            4. Publish the apt and rpm repositories, whose three upload folders go up in the order of their numbers. docs/PACKAGING.md "The package repository" explains it.

            ```
            deploy\\repository\\repository.ps1 build -Version {$packages} -Release <this folder>
            deploy\\repository\\repository.ps1 check
            ```

            5. Put `tap/tabularr.rb` in the Homebrew tap.

            6. Copy `site/` over the repository's `site/` folder, run `php tools/published-headings.php`, which records the headings this website publishes, and land both as "Website: {$release}". Then check every link.

            ```
            php tools/prepare-release.php verify
            ```

            {$websites}

            9. Install once on each platform from the website by its own steps, and press Check Now on an older install.
            MARKDOWN . "\n";
    }

    private static function setInPlatform(string $yaml, string $id, string $pattern, string $replacement): string
    {
        $start = strpos($yaml, "\n  - id: {$id}\n");
        if ($start === false) {
            throw new UnexpectedValueException("releases.yaml has no platform {$id}.");
        }
        $end = strpos($yaml, "\n  - id: ", $start + 1);
        $block = substr($yaml, $start, $end === false ? null : $end - $start);

        return substr($yaml, 0, $start) . self::set($block, $pattern, $replacement) . ($end === false ? '' : substr($yaml, $end));
    }

    private static function set(string $text, string $pattern, string $replacement): string
    {
        $edited = preg_replace_callback($pattern, static fn(): string => $replacement, $text, -1, $count);
        if ($edited === null || $count !== 1) {
            throw new UnexpectedValueException("{$pattern} matched {$count} times, and it must match once.");
        }

        return $edited;
    }

    private static function put(string $path, string $content, bool $copy = false): void
    {
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0o755, true)) {
            throw new UnexpectedValueException('Could not create ' . dirname($path) . '.');
        }
        if ($copy ? !copy($content, $path) : file_put_contents($path, $content) !== strlen($content)) {
            throw new UnexpectedValueException("Could not write {$path}.");
        }
    }
}

/**
 * Writes the text of the GitHub release, as docs/VERSIONING.md "The release post" gives it.
 *
 * Each paragraph and bullet is one line, because GitHub shows a line end in a release as a break.
 */
final readonly class ReleasePost
{
    /** The text's file, beside STEPS.md. */
    public const string FILE = 'POST.md';

    /** GitHub refuses a release with "body is too long (maximum is 125000 characters)". Bytes are never fewer. */
    public const int LONGEST = 125_000;

    private const string BOLD_LEAD = '/^\*\*([A-Za-z][A-Za-z\/ ]{0,23}) — (.+?),?\*\*/su';

    /** What each file's row in Downloads says. */
    private const array SYSTEMS = [
        'windows'         => 'Windows',
        'macos'           => 'macOS',
        'deb'             => 'Debian and Ubuntu',
        'rpm'             => 'Fedora, Rocky, and openSUSE',
        'arch'            => 'Arch Linux',
        'macos-server'    => 'macOS, as Homebrew installs it',
        'sources-x86_64'  => 'Sources of the x86_64 Linux runtime',
        'sources-aarch64' => 'Sources of the aarch64 Linux runtime',
    ];

    private function __construct() {}

    /** What the container image's row in Downloads says. */
    private const string IMAGE_SYSTEM = 'Docker and Podman';

    /** The guide the image's row links, under `AppVersion::WEBSITE`. */
    private const string IMAGE_GUIDE = '/guides/getting-started/install-with-docker';

    /**
     * @param string $changelog  `CHANGELOG.md` of the tagged commit.
     * @param string $highlights The release's highlights file under `site/content/changelog/`.
     * @param bool   $image      Whether the release pushes the container image, which it does when
     *                           both the amd64 and the arm64 image are among its inputs. The image
     *                           is no file of the release, so its row names the image with the
     *                           release's tag and links the guide that installs it.
     */
    public static function text(ReleaseFacts $facts, string $changelog, string $highlights, bool $image): string
    {
        $sections = self::sections($facts->release, str_replace("\r\n", "\n", $changelog));
        $downloads = '';
        foreach (ReleaseFile::cases() as $file) {
            $name = $file->fileName($facts->version);
            $downloads .= self::download(self::SYSTEMS[$file->value], $name, $facts);
            if ($file === ReleaseFile::Arch && $image) {
                $downloads .= '| ' . self::IMAGE_SYSTEM . ' | [' . AppVersion::IMAGE . ':' . $facts->release . '](' . AppVersion::WEBSITE . self::IMAGE_GUIDE . ") |\n";
            }
        }
        foreach ($facts->builders as $kind => ['name' => $name]) {
            $downloads .= self::download(BuilderFiles::system($kind), $name, $facts);
        }
        $downloads .= self::download('Licenses of what these files hold', BuilderFiles::NOTICES, $facts);
        $before = self::lines($sections['Before You Update'] ?? '');
        $fixes = [...self::titles($sections['Fixed'] ?? ''), ...self::titles($sections['Security'] ?? '')];
        $highlighted = self::highlights($facts->release, str_replace("\r\n", "\n", $highlights));

        $compose = static fn(array $fixes): string => implode("\n\n", array_filter([
            self::lines($sections['']),
            '## Before You Update',
            'Make a backup on Settings → Backups first. You cannot go back to an earlier version without one.',
            $before,
            ...self::section('Highlights', $highlighted),
            ...self::section('Fixes', $fixes),
            '[Every change in this version](' . AppVersion::CHANGELOG_URL . '/' . $facts->release . ')',
            "## Downloads\n\n| System | File |\n|---|---|\n" . rtrim($downloads),
            'The [install guides](' . AppVersion::WEBSITE . '/guides) have the steps for each.',
            "## Checksums\n\nEach file's SHA-256 is in `" . ReleaseFile::CHECKSUMS . '`.'
                . ($image ? ' The container image is not a file, so `' . ReleaseFile::CHECKSUMS . '` does not list it.' : ''),
            '## License and no warranty',
            ...LicenseText::PARAGRAPHS,
        ], static fn(string $part): bool => $part !== '')) . "\n";
        $compare = self::compare($facts->release, str_replace("\r\n", "\n", $changelog));
        $post = $compose($fixes) . $compare;
        // The link to the whole changelog stands either way.
        $post = strlen($post) > self::LONGEST ? $compose([]) . $compare : $post;
        if (strlen($post) > self::LONGEST) {
            throw new UnexpectedValueException('The release post is ' . strlen($post) . ' bytes without its list of fixes, and GitHub takes ' . self::LONGEST . ' characters. Shorten the summary, Before You Update, or the highlights.');
        }

        return $post;
    }

    /**
     * The post's last line, which links GitHub's comparison of this release's tag with the tag of the
     * newest dated release below it in `CHANGELOG.md`, as GitHub's own release notes end. The first
     * release has none before it, so its post has no such line.
     */
    private static function compare(string $release, string $changelog): string
    {
        $heading = '/^## \[([^\]]+)\] - \d{4}-\d{2}-\d{2}$/m';
        if (preg_match_all($heading, $changelog, $versions) === false) {
            return '';
        }
        $at = array_search($release, $versions[1], true);
        $before = $at === false ? null : $versions[1][$at + 1] ?? null;

        return $before === null ? '' : "\n**Full Changelog**: " . AppVersion::REPOSITORY_URL . "/compare/v{$before}...v{$release}\n";
    }

    /** One row of Downloads. */
    private static function download(string $system, string $name, ReleaseFacts $facts): string
    {
        return '| ' . $system . ' | [' . $name . '](' . $facts->downloadUrl($name) . ") |\n";
    }

    /** @return array<string, string> The text of each section by name, with the summary under `''`. */
    private static function sections(string $release, string $changelog): array
    {
        if (preg_match('/^## \[' . preg_quote($release, '/') . '\] - \d{4}-\d{2}-\d{2}$/m', $changelog, $heading, PREG_OFFSET_CAPTURE) !== 1) {
            throw new UnexpectedValueException("CHANGELOG.md has no dated heading for {$release}.");
        }
        $start = $heading[0][1] + strlen($heading[0][0]);
        $end = strpos($changelog, "\n## ", $start);
        $block = substr($changelog, $start, $end === false ? null : $end - $start);
        $parts = preg_split('/^### (.+)$/m', $block, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [''];
        $sections = ['' => trim($parts[0])];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $sections[trim($parts[$i])] = trim($parts[$i + 1]);
        }
        if ($sections[''] === '') {
            throw new UnexpectedValueException("CHANGELOG.md has no summary under the heading of {$release}.");
        }

        return $sections;
    }

    /** @return list<string> */
    private static function highlights(string $release, string $file): array
    {
        $path = "site/content/changelog/{$release}.md";
        try {
            $header = preg_match('/\A---\n(.*?)\n---(?:\n|\z)/s', $file, $match) === 1 ? Yaml::parse($match[1]) : null;
        } catch (ParseException $problem) {
            throw new UnexpectedValueException("{$path} is not valid: {$problem->getMessage()}", 0, $problem);
        }
        $highlights = is_array($header) ? $header['highlights'] ?? null : null;
        if (!is_array($highlights)) {
            throw new UnexpectedValueException("{$path} is missing, or lists no highlights.");
        }

        return array_values(array_filter($highlights, is_string(...)));
    }

    /**
     * The titles of each released version's Before You Update entries, by the release, oldest
     * first, which the feed carries so an install shows what the versions it skips ask before it
     * updates. Unreleased has no date in its heading, so it is left out.
     *
     * @return array<string, list<string>>
     */
    public static function beforeYouUpdate(string $changelog): array
    {
        $changelog = str_replace("\r\n", "\n", $changelog);
        preg_match_all('/^## \[([^\]]+)\] - \d{4}-\d{2}-\d{2}$/m', $changelog, $headings);
        $versions = [];
        foreach (array_reverse($headings[1]) as $release) {
            // The app shows the titles as plain text, where a code span's backticks would stand as they are.
            $titles = str_replace('`', '', self::titles(self::sections($release, $changelog)['Before You Update'] ?? ''));
            if ($titles !== []) {
                $versions[$release] = $titles;
            }
        }

        return $versions;
    }

    /** @return list<string> The titles of a section's entries, without those that tell a user nothing. */
    private static function titles(string $section): array
    {
        $titles = [];
        foreach (explode("\n", self::lines($section)) as $line) {
            if (preg_match(self::BOLD_LEAD, substr($line, 2), $match) === 1 && str_starts_with($line, '- ')
                && !in_array($match[1], ChangelogReader::HIDDEN_CATEGORIES, true)) {
                $titles[] = preg_replace_callback('/^\p{Ll}/u', static fn(array $first): string => mb_strtoupper($first[0]), $match[2]) ?? $match[2];
            }
        }

        return $titles;
    }

    /**
     * @param list<string> $titles
     * @return list<string>
     */
    private static function section(string $name, array $titles): array
    {
        return $titles === [] ? [] : ['## ' . $name, '- ' . implode("\n- ", $titles)];
    }

    /** The text with each wrapped line joined to the one it continues. */
    private static function lines(string $text): string
    {
        $lines = [];
        $open = false;
        $code = false;
        foreach (explode("\n", $text) as $line) {
            $fence = str_starts_with(ltrim($line), '```');
            $starts = $fence || $code || trim($line) === '' || preg_match('/^\s*(?:[-*+] |\d+\. |[|>#])/', $line) === 1;
            if ($open && !$starts) {
                $lines[count($lines) - 1] .= ' ' . trim($line);
            } else {
                $lines[] = rtrim($line);
            }
            $code = $fence ? !$code : $code;
            $open = !$fence && !$code && trim($line) !== '';
        }

        return implode("\n", $lines);
    }
}

/**
 * Downloads every file the website's feed and download page name, and compares each one.
 */
final readonly class ReleaseLinks
{
    /**
     * Every file the two documents name, or the problems that keep them from being compared.
     *
     * @return array{files: array<string, array{sha256: string, size: int}>, pages: list<string>, checksums: string, problems: list<string>}
     */
    public static function of(string $feed, mixed $downloads): array
    {
        $files = [];
        $pages = [];
        $problems = [];
        $add = static function (mixed $entry) use (&$files, &$problems): void {
            $url = is_array($entry) && is_string($entry['url'] ?? null) ? $entry['url'] : '';
            $sha256 = is_array($entry) && is_string($entry['sha256'] ?? null) ? $entry['sha256'] : '';
            $size = is_array($entry) && is_int($entry['size'] ?? null) ? $entry['size'] : 0;
            if ($url === '' || $sha256 === '' || $size === 0) {
                $problems[] = 'A file has no URL, SHA-256 or size.';
            } elseif (isset($files[$url]) && $files[$url] !== ['sha256' => $sha256, 'size' => $size]) {
                $problems[] = "{$url} has two sizes or hashes.";
            } else {
                $files[$url] = ['sha256' => $sha256, 'size' => $size];
            }
        };

        /** @var mixed $decoded */
        $decoded = json_decode(SignedFeedFile::payload($feed), true);
        $channels = is_array($decoded) && is_array($decoded['channels'] ?? null) ? $decoded['channels'] : [];
        foreach ($channels as $channel) {
            $entries = is_array($channel) && is_array($channel['files'] ?? null) ? $channel['files'] : [];
            array_map($add, array_values($entries));
            if (is_array($channel) && is_string($channel['notes_url'] ?? null)) {
                $pages[] = $channel['notes_url'];
            }
        }
        $checksums = is_array($downloads) && is_string($downloads['checksums'] ?? null) ? $downloads['checksums'] : '';
        $platforms = is_array($downloads) && is_array($downloads['platforms'] ?? null) ? $downloads['platforms'] : [];
        foreach ($platforms as $platform) {
            $entries = is_array($platform) && is_array($platform['files'] ?? null) ? $platform['files'] : [];
            array_map($add, array_values($entries));
        }
        if ($files === []) {
            $problems[] = 'Neither the feed nor the download page names a file.';
        }

        return ['files' => $files, 'pages' => $pages, 'checksums' => $checksums, 'problems' => $problems];
    }

    /**
     * Fetches each link and says what is wrong with it. The certificate is always verified.
     *
     * The checksum file and the image's digest have to be signed by one of the keys, and the
     * digest has to name the release's image and version.
     *
     * @param array{files: array<string, array{sha256: string, size: int}>, pages: list<string>, checksums: string, problems: list<string>} $links
     * @param callable(string): array{status: int, sha256: string, size: int, body: string, error: string} $fetch
     * @return list<string>
     */
    public static function check(array $links, callable $fetch, UpdateSigningKeys $keys): array
    {
        $problems = $links['problems'];
        foreach ($links['files'] as $url => $file) {
            $answer = $fetch($url);
            if ($answer['status'] !== 200) {
                $problems[] = "{$url} answered " . ($answer['status'] === 0 ? $answer['error'] : 'HTTP ' . $answer['status']) . '.';
            } elseif ($answer['sha256'] !== $file['sha256'] || $answer['size'] !== $file['size']) {
                $problems[] = "{$url} is another file: {$answer['size']} bytes, SHA-256 {$answer['sha256']}.";
            }
        }
        foreach ($links['pages'] as $url) {
            $answer = $fetch($url);
            if ($answer['status'] !== 200) {
                $problems[] = "{$url} answered " . ($answer['status'] === 0 ? $answer['error'] : 'HTTP ' . $answer['status']) . '.';
            }
        }
        if ($links['checksums'] !== '') {
            $answer = $fetch($links['checksums']);
            foreach ($links['files'] as $url => $file) {
                if (!str_contains($answer['body'], $file['sha256'] . '  ' . basename($url) . "\n")) {
                    $problems[] = "{$links['checksums']} does not list " . basename($url) . ' as published.';
                }
            }
            // What the release carries and no page names: the sources, the Mac server, and the builders' files.
            preg_match_all('/^([0-9a-f]{64})  ([A-Za-z0-9._+-]+)$/m', $answer['body'], $listed, PREG_SET_ORDER);
            foreach ($listed as [, $sha256, $name]) {
                $url = dirname($links['checksums']) . '/' . $name;
                $file = isset($links['files'][$url]) ? null : $fetch($url);
                if ($file !== null && $file['status'] !== 200) {
                    $problems[] = "{$url} answered " . ($file['status'] === 0 ? $file['error'] : 'HTTP ' . $file['status']) . '.';
                } elseif ($file !== null && $file['sha256'] !== $sha256) {
                    $problems[] = "{$url} is another file: SHA-256 {$file['sha256']}.";
                }
            }
            $digest = dirname($links['checksums']) . '/' . ReleaseFile::IMAGE_DIGEST;
            foreach ([$links['checksums'] => $answer, $digest => $fetch($digest)] as $url => $signed) {
                if (!SignedFeedFile::isSigned($signed['body'], $fetch($url . ReleaseFile::SIGNATURE)['body'], $keys)) {
                    $problems[] = "{$url} is not signed with a release key.";
                }
                if ($url === $digest && preg_match(self::digestPattern($digest, $links), $signed['body']) !== 1) {
                    $problems[] = "{$url} does not name this release's image, version, and digest.";
                }
            }
        }

        return $problems;
    }

    /**
     * What `IMAGE-DIGEST` says for the release the files belong to.
     *
     * @param array{files: array<string, array{sha256: string, size: int}>, pages: list<string>, checksums: string, problems: list<string>} $links
     */
    private static function digestPattern(string $digest, array $links): string
    {
        $release = substr(basename(dirname($digest)), 1);
        $version = preg_match('~/Tabularr\.([^/]+?)\.windows-x64-setup\.exe$~D', (string) array_find(array_keys($links['files']), static fn(string $url): bool => str_ends_with($url, '.exe')), $match) === 1 ? $match[1] : '';

        return '/^image ' . preg_quote(AppVersion::IMAGE, '/') . '\nrelease ' . preg_quote($release, '/') . '\nversion ' . preg_quote($version, '/') . '\ndigest sha256:[0-9a-f]{64}\n$/D';
    }
}

/**
 * The file of certificate authorities that the release tools' requests trust, with a sentence that
 * says which one it is and why.
 *
 * A PHP for Windows names no such file unless its ini sets `curl.cainfo` or `openssl.cafile`, and
 * curl there then checks no certificate. The tools take, in this order, the file their option or
 * setting names, the file PHP's own settings name, and the first of {@see candidates()} that is
 * there, which are Git for Windows' bundles where it keeps them now and before, and the system
 * bundles of Linux and macOS. The sentence is printed, so a run never trusts a file without saying so.
 */
final readonly class ReleaseCaBundle
{
    /** @param string $path The file, or '' to leave curl the store it was built with. */
    private function __construct(public string $path, public string $said) {}

    /**
     * The file to trust, or why the one named cannot be used.
     *
     * @param string $named The file an option or a setting names, or ''.
     * @param array<string, string|false> $ini `curl.cainfo` and `openssl.cafile` as PHP reads them.
     * @param list<string> $candidates The files to look for, in order.
     */
    public static function find(string $named, array $ini, array $candidates): self|string
    {
        if ($named !== '') {
            return is_file($named)
                ? new self($named, "Requests trust the certificate authorities in {$named}, the file this run names.")
                : "The file of certificate authorities {$named} is not there. Name another, or leave it out to let the tool find one.";
        }
        foreach (['curl.cainfo', 'openssl.cafile'] as $setting) {
            $file = $ini[$setting] ?? '';
            if (is_string($file) && $file !== '' && is_file($file)) {
                return new self($file, "Requests trust the certificate authorities in {$file}, which PHP's {$setting} names.");
            }
        }
        foreach ($candidates as $file) {
            if (is_file($file)) {
                return new self($file, "Requests trust the certificate authorities in {$file}, which PHP names none of, so the tool found it.");
            }
        }

        return new self('', 'Requests trust the certificate authorities curl was built with, because no file of them was found. On Windows such a request fails its certificate check, so name a file with the --ca-file or --ca option.');
    }

    /** What PHP's own settings name, as {@see find()} reads them. @return array<string, string|false> */
    public static function phpSettings(): array
    {
        return ['curl.cainfo' => ini_get('curl.cainfo'), 'openssl.cafile' => ini_get('openssl.cafile')];
    }

    /**
     * The files looked for when neither the run nor PHP names one: Git for Windows' bundles under
     * `$programFiles`, `ucrt64` where it keeps it now before `mingw64` and `usr/ssl` where it kept
     * it, and then the system bundles of Debian, Fedora, and macOS.
     *
     * @return list<string>
     */
    public static function candidates(string $programFiles): array
    {
        $git = rtrim(str_replace('\\', '/', $programFiles), '/') . '/Git';

        return [
            $git . '/ucrt64/etc/ssl/certs/ca-bundle.crt',
            $git . '/mingw64/etc/ssl/certs/ca-bundle.crt',
            $git . '/usr/ssl/certs/ca-bundle.crt',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/cert.pem',
        ];
    }

    /** {@see candidates()} under this computer's Program Files. @return list<string> */
    public static function here(): array
    {
        $programFiles = getenv('ProgramFiles');

        return self::candidates(is_string($programFiles) && $programFiles !== '' ? $programFiles : 'C:/Program Files');
    }
}

/**
 * Compares tabularr.com with presets.tabularr.com once both are up, since either can be uploaded
 * alone: the header and the footer, the shell's files, and the version that drew the previews.
 */
final readonly class ReleaseHosts
{
    /** A small page of each host, which holds the header and the footer. */
    private const string MAIN_PAGE = SiteUrls::MAIN . '/about';
    private const string PRESETS_PAGE = SiteUrls::PRESETS . '/?q=nothing-by-this-name';
    private const string FEEDBACK_PAGE = SiteUrls::FEEDBACK . '/sent';

    /**
     * Every https address that the install steps of the download page name, with the platforms whose steps
     * name it. The steps are read as the website shows them, so an address of the package repository
     * counts only once `repository` in `releases.yaml` gives the repository's address.
     *
     * @param array<array-key, Platform> $platforms
     * @return array<string, list<string>>
     */
    public static function stepAddresses(array $platforms): array
    {
        $addresses = [];
        foreach ($platforms as $platform) {
            preg_match_all('~https://[^\s"\'<>()\[\]`{}]+~', $platform->steps(), $matches);
            foreach ($matches[0] as $address) {
                $address = rtrim($address, '.,;:');
                if (!in_array($platform->name, $addresses[$address] ?? [], true)) {
                    $addresses[$address][] = $platform->name;
                }
            }
        }
        ksort($addresses);

        return $addresses;
    }

    /**
     * @param string $release The release the website names, such as 0.1.0-beta.
     * @param callable(string): array{status: int, sha256: string, size: int, body: string, error: string} $fetch
     * @param bool $feedback Whether the feedback website is up, which is then compared too.
     * @param array<string, list<string>> $addresses What `stepAddresses()` found, each of which must answer.
     * @return list<string> What differs, empty when the hosts are one website.
     */
    public static function check(string $release, callable $fetch, bool $feedback = false, array $addresses = []): array
    {
        $problems = self::unanswered($fetch, $addresses);
        $get = static function (string $url) use ($fetch, &$problems): ?array {
            $answer = $fetch($url);
            if ($answer['status'] !== 200) {
                $problems[] = "{$url} answered " . ($answer['status'] === 0 ? $answer['error'] : 'HTTP ' . $answer['status']) . '.';

                return null;
            }

            return $answer;
        };

        $main    = $get(self::MAIN_PAGE);
        $presets = $get(self::PRESETS_PAGE);
        if ($main !== null && $presets !== null) {
            $print = ShellPrint::of($main['body']);
            if ($print === null || $print !== ShellPrint::of($presets['body'])) {
                $problems[] = 'The header and the footer differ between the two hosts. Build both from the same commit and upload them again.';
            }
            if (!str_contains($main['body'], 'href="' . SiteUrls::PRESETS . '/"')) {
                $problems[] = SiteUrls::MAIN . ' does not link to the preset website.';
            }
            if (!str_contains($presets['body'], "drawn by Tabularr {$release} itself")) {
                $problems[] = SiteUrls::PRESETS . " was not drawn by Tabularr {$release}.";
            }
        }
        foreach (PresetTree::SHELL_ASSETS as $file) {
            $one = $get(SiteUrls::MAIN . '/assets/' . $file);
            $two = $get(SiteUrls::PRESETS . '/assets/' . $file);
            if ($one !== null && $two !== null && $one['sha256'] !== $two['sha256']) {
                $problems[] = "/assets/{$file} differs between the two hosts.";
            }
        }
        $page = $feedback ? $get(self::FEEDBACK_PAGE) : null;
        if ($page === null) {
            return $problems;
        }
        if ($main !== null && ShellPrint::of($main['body']) !== ShellPrint::of($page['body'])) {
            $problems[] = 'The header and the footer of the feedback website differ. Build it from the same commit and upload it again.';
        }
        foreach (PresetTree::SHELL_ASSETS as $file) {
            $one = $get(SiteUrls::MAIN . '/assets/' . $file);
            $two = $get(SiteUrls::FEEDBACK . '/assets/' . $file);
            if ($one !== null && $two !== null && $one['sha256'] !== $two['sha256']) {
                $problems[] = "/assets/{$file} of the feedback website differs.";
            }
        }

        return $problems;
    }

    /**
     * The step addresses that do not answer, each named with the platforms whose steps send a person there.
     *
     * @param callable(string): array{status: int, sha256: string, size: int, body: string, error: string} $fetch
     * @param array<string, list<string>> $addresses
     * @return list<string>
     */
    private static function unanswered(callable $fetch, array $addresses): array
    {
        $problems = [];
        foreach ($addresses as $address => $platforms) {
            $answer = $fetch($address);
            if ($answer['status'] !== 200) {
                $problems[] = "{$address}, which the download steps for " . implode(' and ', $platforms) . ' name, answered ' . ($answer['status'] === 0 ? $answer['error'] : 'HTTP ' . $answer['status']) . '.';
            }
        }

        return $problems;
    }
}
