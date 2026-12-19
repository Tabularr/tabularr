<?php

declare(strict_types=1);

/**
 * Prepares a release for publishing, and checks the links once it is published.
 *
 *   php tools/prepare-release.php --release=0.1.0-beta --from=deploy --out=DIR [--from=DIR …] [--date=YYYY-MM-DD]
 *   php tools/prepare-release.php verify [--site=DIR] [--hosts]
 *   php tools/prepare-release.php withdraw --to=COMMIT --out=DIR
 *
 * The first reads the built packages from the `--from` folders and refuses the release unless
 * every platform, both image architectures, the pinned Windows and macOS runtimes, and the source
 * archives are there, of the tagged commit, the Mac image is signed and notarized, and the Windows
 * package's certificate list is recent or the newest there is, which curl.se is asked for an old one.
 * `--out` gets the files to upload with their SHA-256 sums, the release list to sign, the
 * release post's text, the website's `releases.yaml`, the Homebrew formula, and the steps in order.
 * It uploads nothing and signs nothing.
 *
 * `--dry-run` with `--stand-in=KIND` takes a kind without its proof, and names its folder so nobody
 * uploads it. `withdraw` writes the release list of an earlier commit to sign again, because an
 * install refuses the older feed itself. `verify` checks the feed's signature, then downloads every
 * file the website and the checksums name and compares it. `verify --hosts`, once the websites are
 * up, holds tabularr.com, presets.tabularr.com, and feedback.tabularr.com to each other instead, and
 * reads every https address that the download page's install steps name, such as the package key.
 * `--connect` sends one host's requests to another address, and `--ca` names the file of certificate
 * authorities to trust, which a lab needs. Without it the tool finds one, as {@see ReleaseCaBundle}
 * says, and prints which one it uses. docs/VERSIONING.md "Publish a release" describes each.
 */

use App\Updates\UpdateSigningKeys;
use Site\Releases\Releases;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/prepare-release-core.php';

/** Prints a line to standard error and stops with exit code 1. */
function refuse_release(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

/**
 * The page that names every certificate list, or why it could not be read.
 *
 * @return array{body: string, error: string}
 */
function certificate_list_page(string $ca): array
{
    $curl = curl_init(CaListPin::PAGE);
    if ($curl === false) {
        return ['body' => '', 'error' => 'a bad URL'];
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER  => true,
        CURLOPT_PROTOCOLS_STR   => 'https',
        CURLOPT_SSL_VERIFYPEER  => true,
        CURLOPT_SSL_VERIFYHOST  => 2,
        CURLOPT_CONNECTTIMEOUT  => 20,
        CURLOPT_TIMEOUT         => 60,
    ]);
    if ($ca !== '') {
        curl_setopt($curl, CURLOPT_CAINFO, $ca);
    }
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

    return is_string($body) && $status === 200
        ? ['body' => $body, 'error' => '']
        : ['body' => '', 'error' => curl_error($curl) !== '' ? curl_error($curl) : "status {$status}"];
}

/** @return list<string> */
function release_option_list(mixed $value): array
{
    return array_values(array_filter((array) $value, static fn(mixed $one): bool => is_string($one) && $one !== ''));
}

$repository = dirname(__DIR__);
$verify = ($argv[1] ?? '') === 'verify';
$withdraw = ($argv[1] ?? '') === 'withdraw';
if ($verify || $withdraw) {
    array_splice($argv, 1, 1);
}
$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(release|from|out|date|stand-in|site|connect|ca|to)=(.+)$/sD', $argument, $match) === 1) {
        $options[$match[1]][] = $match[2];
    } elseif (preg_match('/^--(dry-run|hosts)$/D', $argument, $match) === 1) {
        $options[$match[1]][] = '1';
    } else {
        refuse_release("Unknown argument: {$argument}");
    }
}
$one = static fn(string $name): string => release_option_list($options[$name] ?? [])[0] ?? '';
$site = $one('site') !== '' ? $one('site') : $repository . '/site';
$caBundle = ReleaseCaBundle::find($one('ca'), ReleaseCaBundle::phpSettings(), ReleaseCaBundle::here());
if (is_string($caBundle)) {
    refuse_release($caBundle);
}
print $caBundle->said . "\n";

if ($verify) {
    $fetch = static function (string $url) use ($one, $caBundle): array {
        $hash = hash_init('sha256');
        $size = 0;
        $body = '';
        $curl = curl_init($url);
        if ($curl === false) {
            return ['status' => 0, 'sha256' => '', 'size' => 0, 'body' => '', 'error' => 'a bad URL'];
        }
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION      => true,
            CURLOPT_MAXREDIRS           => 5,
            CURLOPT_PROTOCOLS_STR       => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'https',
            CURLOPT_SSL_VERIFYPEER      => true,
            CURLOPT_SSL_VERIFYHOST      => 2,
            CURLOPT_CONNECTTIMEOUT      => 20,
            CURLOPT_LOW_SPEED_LIMIT     => 1000,
            CURLOPT_LOW_SPEED_TIME      => 60,
            CURLOPT_WRITEFUNCTION       => static function (CurlHandle $handle, string $chunk) use ($hash, &$size, &$body): int {
                hash_update($hash, $chunk);
                $size += strlen($chunk);
                $body = strlen($body) < 65_536 ? $body . $chunk : $body;

                return strlen($chunk);
            },
        ]);
        if ($one('connect') !== '') {
            curl_setopt($curl, CURLOPT_CONNECT_TO, [$one('connect')]);
        }
        if ($caBundle->path !== '') {
            curl_setopt($curl, CURLOPT_CAINFO, $caBundle->path);
        }
        curl_exec($curl);

        return [
            'status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'sha256' => hash_final($hash),
            'size'   => $size,
            'body'   => $body,
            'error'  => curl_error($curl),
        ];
    };

    if (isset($options['hosts'])) {
        $downloads = Yaml::parseFile($site . '/' . ReleaseWriter::DOWNLOADS);
        $release = $downloads['version'] ?? '';
        $releases = Releases::from($downloads);
        if (!$releases instanceof Releases) {
            refuse_release(ReleaseWriter::DOWNLOADS . " has problems:\n  " . implode("\n  ", $releases));
        }
        $addresses = ReleaseHosts::stepAddresses($releases->platforms);
        $problems = ReleaseHosts::check(is_string($release) ? $release : '', $fetch, ($downloads['feedback'] ?? '') !== '', $addresses);
        if ($problems !== []) {
            refuse_release("The websites have problems:\n  " . implode("\n  ", $problems));
        }
        printf(
            "tabularr.com, presets.tabularr.com, and feedback.tabularr.com are one website, Tabularr %s drew the previews, and %s.\n",
            $release,
            count($addresses) === 1 ? 'the one address that the download steps name answers' : 'the ' . count($addresses) . ' addresses that the download steps name answer',
        );
        exit(0);
    }

    $feed = (string) file_get_contents($site . '/' . ReleaseWriter::FEED);
    $keys = UpdateSigningKeys::fromFile();
    $refused = SignedFeedFile::problem($feed, $keys);
    if ($refused !== null) {
        refuse_release($refused);
    }
    $links = ReleaseLinks::of($feed, Yaml::parseFile($site . '/' . ReleaseWriter::DOWNLOADS));
    $problems = ReleaseLinks::check($links, $fetch, $keys);
    if ($problems !== []) {
        refuse_release("The published release has problems:\n  " . implode("\n  ", $problems));
    }
    printf("%d files and %d pages answer, and every file is the one the website names.\n", count($links['files']), count($links['pages']));
    exit(0);
}

/** Runs git in the repository and answers its output, or null when it failed. */
$git = static function (array $arguments) use ($repository): ?string {
    $process = proc_open(['git', '-C', $repository, ...$arguments], [1 => ['pipe', 'w'], 2 => ['file', 'php://temp', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return proc_close($process) === 0 ? $output : null;
};

if ($withdraw) {
    $out = rtrim($one('out'), '/\\');
    if ($one('to') === '' || $out === '' || (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..']))) {
        refuse_release('Usage: php tools/prepare-release.php withdraw --to=COMMIT --out=<a new or empty folder>');
    }
    try {
        ReleaseWriter::withdraw(
            $out,
            $git(['show', $one('to') . ':site/' . ReleaseWriter::FEED]) ?? '',
            $git(['show', $one('to') . ':site/' . ReleaseWriter::DOWNLOADS]) ?? '',
        );
    } catch (UnexpectedValueException $problem) {
        refuse_release($problem->getMessage());
    }
    printf("The release list of %s is in %s. Sign it with deploy\\release-signing\\signing.ps1 sign -Release %s, and copy its site folder over the repository's.\n", $one('to'), $out, $out);
    exit(0);
}

$dryRun = isset($options['dry-run']);
$standIns = release_option_list($options['stand-in'] ?? []);
if ($standIns !== [] && !$dryRun) {
    refuse_release('--stand-in needs --dry-run.');
}
$unknown = array_diff($standIns, [...array_keys(ReleaseInputs::KINDS), ...ReleaseInputs::OTHERS, ...array_keys(BuilderFiles::ORIGINS)]);
if ($unknown !== []) {
    refuse_release('Nothing is of the kind ' . implode(', ', $unknown) . '.');
}
$out = rtrim($one('out'), '/\\');
$from = release_option_list($options['from'] ?? []);
if ($one('release') === '' || $out === '' || $from === []) {
    refuse_release('Usage: php tools/prepare-release.php --release=0.1.0-beta --from=DIR --out=DIR');
}
if (file_exists($out) && (!is_dir($out) || (scandir($out) ?: []) !== ['.', '..'])) {
    refuse_release("{$out} already holds files. Name a new or empty folder.");
}
$date = $one('date') !== '' ? $one('date') : date('Y-m-d');
if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
    refuse_release("{$date} is not a date such as 2026-12-01.");
}

$facts = ReleaseFacts::fromGit($one('release'), $git);
if (is_string($facts)) {
    refuse_release($facts);
}

fwrite(STDERR, "Checking the packages of {$facts->version}, commit {$facts->commit}\n");
$inputs = new ReleaseInputs($facts, $from, $standIns, $dryRun);
// A --date of the past cannot make the certificate list younger.
$problems = array_filter([...$inputs->problems, CaListPin::releaseProblem($facts->caList, max($date, gmdate('Y-m-d')), static fn(): array => certificate_list_page($caBundle->path))]);
if ($problems !== []) {
    refuse_release("This release cannot be prepared:\n  " . implode("\n  ", $problems));
}

$repositoryProblem = $dryRun ? null : ReleaseWriter::repositoryProblem((string) file_get_contents($site . '/' . ReleaseWriter::DOWNLOADS));
if ($repositoryProblem !== null) {
    refuse_release($repositoryProblem);
}

$changelog = $git(['show', $facts->commit . ':CHANGELOG.md']) ?? '';
$writer = new ReleaseWriter($facts, $inputs->found, $date, $dryRun, ReleasePost::beforeYouUpdate($changelog));
try {
    $writer->write(
        $out,
        (string) file_get_contents($site . '/' . ReleaseWriter::FEED),
        (string) file_get_contents($site . '/' . ReleaseWriter::DOWNLOADS),
        (string) file_get_contents($repository . '/deploy/homebrew/tabularr.rb'),
        ReleasePost::text(
            $facts,
            $changelog,
            $git(['show', $facts->commit . ':site/content/changelog/' . $facts->release . '.md']) ?? '',
            isset($inputs->found['docker-amd64'], $inputs->found['docker-arm64']),
        ),
    );
} catch (UnexpectedValueException $problem) {
    refuse_release($problem->getMessage() . " Publish nothing from {$out}.");
}

printf(
    "%s of %s prepared in %s: %d files to upload. STEPS.md has the steps in order, and %s is the release post's text.\n",
    $dryRun ? 'A dry run' : 'The release',
    $facts->release,
    $out,
    count($writer->files()) + 2,
    ReleasePost::FILE,
);
