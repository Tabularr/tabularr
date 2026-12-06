<?php

declare(strict_types=1);

namespace App\MediaTable\OnlinePresets;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Http\CurlErrno;
use App\Core\Http\HttpClient;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\GzipText;
use App\Core\Utils\Json;
use App\Core\Utils\NulByteSweep;
use App\MediaTable\Presets\PresetMaker;

/**
 * Asks presets.tabularr.com for its list, one preset, and one collection, and tells it that a preset was saved.
 *
 * The host is written here and is no setting. A request carries the app's name and release and nothing of
 * the install, goes over https alone, follows no redirect, and stops at a size and a time. What comes back
 * is data of strangers. The list comes in parts that the first names, which are asked for together, and a
 * list that changed between them is read again from its first part. A list of more parts than are read keeps
 * the first, which hold the newest presets, and says it was cut.
 *
 * An answer is asked for packed with gzip and unpacked here rather than by cURL, so that the size limit of each
 * answer is on what is read: a small packed answer that unpacks past its limit is refused.
 */
final readonly class OnlinePresetClient
{
    public const string HOST = 'presets.tabularr.com';

    /**
     * The website's page where a person shares a preset with everyone, which the builders' Templates
     * view links to. Share… in a preset's menu opens the same page with the preset filled in.
     */
    public const string SHARE_PAGE = 'https://' . self::HOST . '/submit';

    /** The version of the website's answers this app reads. */
    public const int VERSION = 2;

    private const string API = '/api/2/';

    private const string LIST = self::API . 'index.json';

    /** A later part of the list as the first names it: its number, and the mark of the list it belongs to. */
    private const string PART = '~^/api/2/index/[1-9]\d{0,2}\.json\?list=[0-9a-f]{8,64}$~D';

    /**
     * The most parts of the list that are read, the first among them. Twenty answers of 8 MiB are as many bytes as
     * 2,500 presets of 64 KB, which are the most presets the website lists and the largest file it takes.
     */
    public const int MOST_LIST_PARTS = 20;

    /**
     * The most later parts asked for together. A round of them ends before the next is asked, so a list that
     * changed is read again from its first part after eight requests rather than twenty.
     */
    private const int PARTS_TOGETHER = 7;

    /** How many times the list is read from its first part when it changes while its parts are read. */
    private const int LIST_TRIES = 3;

    /** How deep an answer nests, with room for a later version's. */
    private const int JSON_DEPTH = 32;

    public function __construct(private HttpClient $httpClient) {}

    /** The page of a preset, which only a reader's own browser opens. */
    public static function pageUrl(string $id): string
    {
        return 'https://' . self::HOST . '/p/' . $id;
    }

    /** @return Result<OnlinePresetList> */
    public function presets(): Result
    {
        $read = $this->readList();
        for ($try = 2; $try <= self::LIST_TRIES && $read->getFailureReason() === OnlinePresetProblem::Changed; $try++) {
            $read = $this->readList();
        }

        return $read;
    }

    /**
     * The list once, from its first part and the later parts it names, up to the most parts and the most bytes read.
     *
     * The later parts are asked for in rounds of up to {@see PARTS_TOGETHER}, and each round asks only for as many
     * as could still fit in the bytes left at 8 MiB each, so a worker never holds more of the list than the most.
     * A list whose later parts are left out, or whose presets are more than the most kept, is cut.
     *
     * @return Result<OnlinePresetList>
     */
    private function readList(): Result
    {
        $first = $this->askSized(self::LIST);
        if ($first->isFailure()) {
            return $first->getFailureReason() === OnlinePresetProblem::Gone ? self::problem(OnlinePresetProblem::Unavailable) : $first;
        }
        $named = self::laterParts($first->getValue()['data']['parts'] ?? []);
        if ($named === null) {
            return self::problem(OnlinePresetProblem::Unreadable);
        }
        $later = array_slice($named, 0, self::MOST_LIST_PARTS - 1);
        $isCut = count($named) > count($later);
        $entries = [];
        $bytes = 0;
        $parts = 0;
        $round = [$first];
        while ($round !== []) {
            foreach ($round as $answer) {
                if ($answer->isFailure()) {
                    // A later part that is gone belongs to a list that has fewer parts now.
                    return $parts > 0 && $answer->getFailureReason() === OnlinePresetProblem::Gone ? self::problem(OnlinePresetProblem::Changed) : $answer;
                }
                $parts++;
                $bytes += $answer->getValue()['bytes'];
                $presets = $answer->getValue()['data']['presets'] ?? null;
                if (!is_array($presets) || !array_is_list($presets)) {
                    return self::problem(OnlinePresetProblem::Unreadable);
                }
                $isCut = !self::keep($presets, $entries) || $isCut;
            }
            $room = intdiv(SettingsRegistry::ONLINE_PRESETS_LIST_ALL_MAX_BYTES - $bytes, SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES);
            $asked = array_slice($later, 0, max(0, min(self::PARTS_TOGETHER, $room)));
            $later = array_slice($later, count($asked));
            $isCut = $isCut || $asked === [] && $later !== [];
            $round = $this->askAll($asked);
        }
        $said = 'Read the list of ' . count($entries) . ' online presets in ' . $parts . ' parts' . ($isCut ? ', which the website names more of than Tabularr reads.' : '.');

        return Result::successWithObject(new OnlinePresetList(array_values($entries), $isCut), $said, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds the presets of a part to those kept, each once, and answers false when the most were kept before the
     * part's last.
     *
     * @param list<mixed> $presets
     * @param array<string, OnlinePresetEntry> $entries
     */
    private static function keep(array $presets, array &$entries): bool
    {
        foreach ($presets as $preset) {
            $entry = OnlinePresetEntry::fromList($preset);
            if ($entry === null || isset($entries[$entry->id])) {
                continue;
            }
            if (count($entries) >= SettingsRegistry::ONLINE_PRESETS_MOST) {
                return false;
            }
            $entries[$entry->id] = $entry;
        }

        return true;
    }

    /**
     * The addresses of the later parts the first names, each once, or null when one is not an address of the
     * list. The website writes them, and they ask for nothing else of it.
     *
     * @return list<string>|null
     */
    private static function laterParts(mixed $parts): ?array
    {
        if (!is_array($parts) || !array_is_list($parts)) {
            return null;
        }
        foreach ($parts as $part) {
            if (!is_string($part) || preg_match(self::PART, $part) !== 1) {
                return null;
            }
        }

        return array_values(array_unique($parts));
    }

    /** @return Result<OnlinePreset> */
    public function preset(string $id): Result
    {
        if (!OnlinePresetEntry::isId($id)) {
            return self::problem(OnlinePresetProblem::Gone);
        }
        $answer = $this->ask(self::API . 'presets/' . $id . '.json', SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES);
        if ($answer->isFailure()) {
            return $answer;
        }
        $data = $answer->getValue()['preset'] ?? null;
        $entry = OnlinePresetEntry::fromList($data);
        $file = is_array($data) ? $data['file'] ?? null : null;
        if ($entry === null || $entry->id !== $id || !is_string($file) || $file === '') {
            return self::problem(OnlinePresetProblem::Unreadable);
        }

        return Result::successWithObject(new OnlinePreset($entry, $file), 'Read online preset ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One collection with the file of each of its presets.
     *
     * @return Result<OnlinePresetCollection>
     */
    public function collection(string $id): Result
    {
        if (!OnlinePresetEntry::isId($id)) {
            return self::problem(OnlinePresetProblem::Gone);
        }
        $answer = $this->ask(self::API . 'collections/' . $id . '.json', SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES);
        if ($answer->isFailure()) {
            return $answer;
        }
        $data = $answer->getValue();
        $collection = is_array($data['collection'] ?? null) && is_array($data['presets'] ?? null) ? OnlinePresetCollection::fromAnswer($id, $data['collection'], $data['presets']) : null;
        if ($collection === null) {
            return self::problem(OnlinePresetProblem::Unreadable);
        }

        return Result::successWithObject($collection, 'Read online collection ' . $id . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Tells the website that a preset was saved, which counts as a download there.
     *
     * @return Result<null>
     */
    public function saved(string $id): Result
    {
        if (!OnlinePresetEntry::isId($id)) {
            return self::problem(OnlinePresetProblem::Gone);
        }
        $response = $this->httpClient->request('POST', 'https://' . self::HOST . self::API . 'presets/' . $id . '/saved', self::headers(), '', [
            'connect_timeout'  => SettingsRegistry::ONLINE_PRESETS_CONNECT_TIMEOUT_SECONDS,
            'timeout'          => SettingsRegistry::ONLINE_PRESETS_SAVED_TIMEOUT_SECONDS,
            'max_bytes'        => SettingsRegistry::ONLINE_PRESETS_PRESET_MAX_BYTES,
            'secure_transport' => true,
            'follow_location'  => false,
            'log_failure'      => false,
        ]);

        return $response['status'] === 204
            ? Result::success('Told ' . self::HOST . ' that a preset was saved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : self::problem(self::problemOf($response['status'], $response['errno']) ?? OnlinePresetProblem::Unreadable);
    }

    /** What a request says it is: the app and its release, the same from every install of it. */
    public static function userAgent(): string
    {
        return AppVersion::NAME . '/' . PresetMaker::ofThisApp();
    }

    /** @return list<string> */
    private static function headers(): array
    {
        return ['Accept: application/json', 'User-Agent: ' . self::userAgent()];
    }

    /**
     * The headers of a request for an answer, which may come packed with gzip, as the website offers.
     *
     * @return list<string>
     */
    private static function askHeaders(): array
    {
        return ['Accept: application/json', 'Accept-Encoding: gzip', 'User-Agent: ' . self::userAgent()];
    }

    /**
     * One answer's JSON object, in the shape this version reads.
     *
     * @return Result<array<array-key, mixed>>
     */
    private function ask(string $path, int $maxBytes): Result
    {
        $sized = $this->read($this->httpClient->get('https://' . self::HOST . $path, self::askHeaders(), self::options($maxBytes)), $path, $maxBytes);

        return $sized->isFailure() ? $sized : Result::successWithArray($sized->getValue()['data'], $sized->getMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One part of the list as its JSON object, with the bytes its text took.
     *
     * @return Result<array{data: array<array-key, mixed>, bytes: int}>
     */
    private function askSized(string $path): Result
    {
        return $this->read($this->httpClient->get('https://' . self::HOST . $path, self::askHeaders(), self::options(SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES)), $path, SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES);
    }

    /**
     * Parts of the list asked for together, in their order, each with the bytes its text took.
     *
     * @param list<string> $paths
     * @return list<Result<array{data: array<array-key, mixed>, bytes: int}>>
     */
    private function askAll(array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $maxBytes = SettingsRegistry::ONLINE_PRESETS_LIST_MAX_BYTES;
        $responses = $this->httpClient->getConcurrent(array_map(static fn(string $path): string => 'https://' . self::HOST . $path, $paths), self::askHeaders(), self::options($maxBytes));

        return array_map(fn(string $path, array $response): Result => $this->read($response, $path, $maxBytes), $paths, array_values($responses));
    }

    /** @return array{connect_timeout: int, timeout: int, max_bytes: int, secure_transport: true, follow_location: false} */
    private static function options(int $maxBytes): array
    {
        return [
            'connect_timeout'  => SettingsRegistry::ONLINE_PRESETS_CONNECT_TIMEOUT_SECONDS,
            'timeout'          => SettingsRegistry::ONLINE_PRESETS_TIMEOUT_SECONDS,
            'max_bytes'        => $maxBytes,
            'secure_transport' => true,
            'follow_location'  => false,
        ];
    }

    /**
     * One response as the JSON object of an answer, in the shape this version reads, with the bytes of its text
     * after it was unpacked.
     *
     * @param array{ok: bool, status: int, body: string, errno: int, content_type: string, headers?: array<string, string>} $response
     * @return Result<array{data: array<array-key, mixed>, bytes: int}>
     */
    private function read(array $response, string $path, int $maxBytes): Result
    {
        $problem = self::problemOf($response['status'], $response['errno']);
        $body = $problem === null ? self::unpacked($response['body'], $response['headers']['content-encoding'] ?? '', $maxBytes) : '';
        if ($body instanceof OnlinePresetProblem) {
            $problem = $body;
            $body = '';
        }
        if ($problem === null && strlen($body) > $maxBytes) {
            $problem = OnlinePresetProblem::TooLarge;
        }
        if ($problem === null && (!$response['ok'] || !str_starts_with(strtolower($response['content_type']), 'application/json'))) {
            $problem = OnlinePresetProblem::Unreadable;
        }
        if ($problem !== null) {
            return self::problem($problem);
        }
        // Counted before it is decoded. One byte of text can stand for a list that takes hundreds in memory.
        if (self::structures($body, SettingsRegistry::ONLINE_PRESETS_MOST_PARTS) > SettingsRegistry::ONLINE_PRESETS_MOST_PARTS) {
            return self::problem(OnlinePresetProblem::TooLarge);
        }
        $data = Json::decodeValue($body, $jsonError, depth: self::JSON_DEPTH);
        // The answer is text another program chose, so a text with a NUL byte in it is left out
        // here, and the request that asked logs the refusal, as docs/PATHS.md says.
        if (str_contains($body, '\u0000')) {
            $sweep = NulByteSweep::of($data, 'A value in the answer of ' . self::HOST);
            InputNulByteRefusals::hold($sweep);
            $data = $sweep->value;
        }
        $version = is_array($data) ? $data['version'] ?? null : null;
        if (!is_array($data) || !is_int($version) || $version < 1) {
            return self::problem(OnlinePresetProblem::Unreadable);
        }

        return $version > self::VERSION
            ? self::problem(OnlinePresetProblem::Later)
            : Result::successWithArray(['data' => $data, 'bytes' => strlen($body)], 'Read ' . LogText::path($path) . ' of ' . self::HOST . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * An answer's body as it was before it was packed, up to the most bytes read, or the problem with it. Only
     * gzip is asked for, so an answer packed another way, or packed twice under one header, is not read.
     */
    private static function unpacked(string $body, string $encoding, int $maxBytes): string|OnlinePresetProblem
    {
        $encoding = strtolower(trim($encoding));
        if ($encoding === '' || $encoding === 'identity') {
            return $body;
        }
        if ($encoding !== 'gzip') {
            return OnlinePresetProblem::Unreadable;
        }
        $unpacked = GzipText::inflate($body, $maxBytes, $isTooLarge);
        if ($unpacked === null) {
            return $isTooLarge ? OnlinePresetProblem::TooLarge : OnlinePresetProblem::Unreadable;
        }

        return $unpacked;
    }

    /**
     * How many lists and objects a JSON text opens outside its strings, counted up to one past the most.
     *
     * A preset's file is a string of the list, and the brackets inside it make nothing when the list is decoded.
     */
    private static function structures(string $json, int $most): int
    {
        $count = 0;
        $length = strlen($json);
        $at = strcspn($json, '"[{');
        while ($at < $length && $count <= $most) {
            if ($json[$at] === '"') {
                $at = self::pastString($json, $at + 1, $length);
            } else {
                $count++;
                $at++;
            }
            $at += strcspn($json, '"[{', $at);
        }

        return $count;
    }

    /** Where a JSON string that begins at the offset ends, past its closing quote. A backslash escapes the byte after it. */
    private static function pastString(string $json, int $at, int $length): int
    {
        while ($at < $length) {
            $at += strcspn($json, '"\\', $at);
            if ($at >= $length || $json[$at] === '"') {
                return $at + 1;
            }
            $at += 2;
        }

        return $at;
    }

    private static function problemOf(int $status, int $errno): ?OnlinePresetProblem
    {
        return match (true) {
            // The size cap stops a transfer that began. A refused destination leaves no status.
            $errno === CURLE_ABORTED_BY_CALLBACK && $status !== 0 => OnlinePresetProblem::TooLarge,
            $errno === CURLE_OPERATION_TIMEDOUT                   => OnlinePresetProblem::Slow,
            $errno === CURLE_SSL_CACERT             => OnlinePresetProblem::Unproved,
            $status === 0 || CurlErrno::meansUnreached($errno)    => OnlinePresetProblem::Unreached,
            $errno !== 0                                          => OnlinePresetProblem::Unavailable,
            $status >= 300 && $status < 400                       => OnlinePresetProblem::Elsewhere,
            $status === 404 || $status === 410                    => OnlinePresetProblem::Gone,
            $status === 409                                       => OnlinePresetProblem::Changed,
            $status === 429                                       => OnlinePresetProblem::TooMany,
            $status !== 200                                       => OnlinePresetProblem::Unavailable,
            default                                               => null,
        };
    }

    /** @return Result<never> */
    private static function problem(OnlinePresetProblem $problem): Result
    {
        return Result::commandFailure($problem->sentence(), LogLevel::Notice)->withFailureReason($problem)->withCategory(LogCategory::forClass(self::class));
    }
}
