<?php

declare(strict_types=1);

namespace App\Updates;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ReleaseFile;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;

/**
 * Turns the bytes of `updates.json` into an {@see UpdateManifest}, or into a refusal.
 *
 * Everything here is hostile input. This document decides which URL the app downloads an
 * elevated installer from and which hash it is checked against. {@see UpdateFeedVerifier}
 * checked its signature, and every field is still validated rather than cast. A
 * missing hash, a hash of the wrong length, a non-HTTPS URL or an absurd size is a refusal
 * rather than a default.
 *
 * That is stricter than it looks like it needs to be, deliberately. The failure mode of
 * leniency is not a crash. It is an install that proceeds against something the publisher
 * did not sign off on. Refusing early also puts the diagnosis in the check task's log,
 * where an operator can read it, rather than at the end of a 45 MB download.
 *
 * A malformed channel is dropped rather than failing the whole document, because one broken
 * entry must not take out the channel this install is on. No failure here is louder than a
 * notice, because the daily check meets a broken feed every day until its publisher repairs it.
 */
final class UpdateManifestParser
{
    /**
     * The document version this parser understands.
     *
     * A feed that publishes a higher number is refused by name, not guessed at. Installs in
     * the field run whatever parser shipped with them, so this is the only way a format
     * change can be made without breaking every existing install on the day it lands.
     */
    public const int SUPPORTED_SCHEMA = 1;

    /** A SHA-256 in hex. Anything else is a placeholder, a truncation or another algorithm. */
    private const int SHA256_HEX_LENGTH = 64;

    /**
     * A ceiling of 1 GB on the advertised installer size.
     *
     * It is not a policy about how big a release may be. It guards against a feed that says
     * `"size": 999999999999`, which the downloader would otherwise treat as its transfer
     * cap and fill the data root chasing.
     */
    private const int MAX_ARTIFACT_BYTES = 1_073_741_824;

    /** A channel key, such as `beta`. It is shown on the card and in a log line. */
    private const string CHANNEL_PATTERN = '/^[a-z0-9][a-z0-9-]{0,31}$/D';

    /**
     * A version this app could have published, such as `0.2.0.1845-beta`.
     *
     * A value of another shape compares as the oldest version possible, so it would never be
     * offered and would still be shown.
     */
    private const string VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:\.\d+)?(?:-[A-Za-z0-9.]+)?$/D';

    private const int MAX_VERSION_LENGTH = 64;

    /** A URL with no character a shell or an HTML page reads as more than text. */
    private const string URL_PATTERN = '~^https://[a-z0-9.-]+(?::\d+)?/[a-z0-9._/%+-]*$~iD';

    private const int MAX_URL_LENGTH = 512;

    /** The most versions and entries a release's Before You Update list is read for, and the longest entry. */
    private const int MAX_BEFORE_VERSIONS = 50;

    private const int MAX_BEFORE_ITEMS = 20;

    private const int MAX_BEFORE_LENGTH = 600;

    /** @return Result<UpdateManifest|null> */
    public function parse(string $json): Result
    {
        $trimmed = trim($json);
        if ($trimmed === '') {
            return Result::invalidJsonFailure(
                'The update feed returned an empty document.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        /** @var mixed $decoded */
        $decoded = Json::decodeValue($trimmed, $jsonError, true, 32);
        if ($jsonError !== null) {
            // A malformed feed becomes a failure value here, because this is the adapter
            // boundary where a third-party document meets the app's error values.
            return Result::invalidJsonFailure(
                'The update feed is not valid JSON: ' . $jsonError,
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!is_array($decoded)) {
            return Result::invalidJsonFailure(
                'The update feed is not a JSON object.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (!array_key_exists('schema', $decoded)) {
            return Result::unexpectedValueFailure(
                'The update feed does not say which format it is in, so no update is offered.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // Only a newer format asks the reader to update Tabularr, because a newer version reads
        // it, while an older one is the feed's fault and an update would not help.
        $schema = Cast::toInt($decoded['schema']);
        if ($schema !== self::SUPPORTED_SCHEMA) {
            return Result::unexpectedValueFailure(sprintf(
                $schema > self::SUPPORTED_SCHEMA
                    ? 'The update feed is in format %d, which is newer than the format %d that this version of Tabularr reads, '
                        . 'so no update is offered. Update Tabularr the way it was installed, and the newer version reads this feed.'
                    : 'The update feed is in format %d, which is older than the format %d that this version of Tabularr reads, '
                        . 'so no update is offered.',
                $schema,
                self::SUPPORTED_SCHEMA,
            ), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $channels = $decoded['channels'] ?? null;
        if (!is_array($channels)) {
            return Result::unexpectedValueFailure(
                'The update feed has no list of channels.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $releases = [];
        foreach ($channels as $name => $entry) {
            $channel = trim(Cast::toString($name));
            if (preg_match(self::CHANNEL_PATTERN, $channel) !== 1 || !is_array($entry)) {
                continue;
            }

            $release = $this->release($channel, $entry);
            if ($release !== null) {
                $releases[$channel] = $release;
            }
        }

        // An empty list is an answer. A publisher that withdrew its only release says so with it,
        // and an install that kept offering that release would be wrong.
        if ($releases === [] && $channels !== []) {
            return Result::unexpectedValueFailure(
                'The update feed has channels but none of them names a version.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            new UpdateManifest($schema, $releases),
            'Parsed ' . CountFormatter::withNoun(count($releases), 'channel', 'channels') . '.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One channel entry, or null when it is too broken to be useful.
     *
     * A version is the minimum. Without one there is nothing to compare against and nothing
     * to show. Everything else is optional and degrades: a release with no file for a platform
     * is announced there and not offered.
     *
     * @param array<array-key, mixed> $entry
     */
    private function release(string $channel, array $entry): ?Release
    {
        $version = trim(Cast::toString($entry['version'] ?? ''));
        if (strlen($version) > self::MAX_VERSION_LENGTH || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            return null;
        }

        $files = [];
        foreach (ReleaseFile::cases() as $kind) {
            $entryFile = is_array($entry['files'] ?? null) ? $entry['files'][$kind->value] ?? null : null;
            $artifact = is_array($entryFile) ? $this->artifact($kind, $entryFile) : null;
            if ($artifact !== null) {
                $files[$kind->value] = $artifact;
            }
        }

        $releasedOn = trim(Cast::toString($entry['released'] ?? ''));

        return new Release(
            channel: $channel,
            version: $version,
            releasedOn: preg_match('/^\d{4}-\d{2}-\d{2}$/D', $releasedOn) === 1 ? $releasedOn : '',
            notesUrl: $this->httpsUrl($entry['notes_url'] ?? ''),
            files: $files,
            beforeYouUpdate: $this->beforeYouUpdate($entry['before_you_update'] ?? null),
        );
    }

    /**
     * What each version asks before an update, by the version, from a list of blocks that each
     * name a version and the titles of its entries. A block or an entry that is not one is left out.
     *
     * @return array<string, list<string>>
     */
    private function beforeYouUpdate(mixed $blocks): array
    {
        $versions = [];
        foreach (is_array($blocks) ? array_slice($blocks, 0, self::MAX_BEFORE_VERSIONS) : [] as $block) {
            $version = is_array($block) ? trim(Cast::toString($block['version'] ?? '')) : '';
            if (strlen($version) > self::MAX_VERSION_LENGTH || preg_match(self::VERSION_PATTERN, $version) !== 1) {
                continue;
            }
            $items = [];
            foreach (is_array($block['items'] ?? null) ? array_slice($block['items'], 0, self::MAX_BEFORE_ITEMS) : [] as $item) {
                $text = is_string($item) ? trim($item) : '';
                if ($text !== '' && mb_strlen($text) <= self::MAX_BEFORE_LENGTH) {
                    $items[] = $text;
                }
            }
            if ($items !== []) {
                $versions[$version] = $items;
            }
        }

        return $versions;
    }

    /**
     * A downloadable artifact, or null when any part of it fails to convince.
     *
     * The URL's last part is a file name of this kind that starts with a letter or a digit,
     * because the card's commands save and install a file of that name.
     *
     * All three fields are required together. A URL with no hash is the dangerous shape,
     * because it looks complete enough to download and has nothing to check the result
     * against, so a partial artifact is dropped entirely and the release is announced
     * instead.
     *
     * @param array<array-key, mixed> $file
     */
    private function artifact(ReleaseFile $kind, array $file): ?ReleaseArtifact
    {
        $url = $this->httpsUrl($file['url'] ?? '');
        if (preg_match('~/[a-z0-9][^/]*' . preg_quote($kind->extension(), '~') . '$~iD', $url) !== 1) {
            return null;
        }

        $sha256 = strtolower(trim(Cast::toString($file['sha256'] ?? '')));
        if (strlen($sha256) !== self::SHA256_HEX_LENGTH || ctype_xdigit($sha256) === false) {
            return null;
        }

        $bytes = Cast::toInt($file['size'] ?? 0);
        if ($bytes <= 0 || $bytes > self::MAX_ARTIFACT_BYTES) {
            return null;
        }

        return new ReleaseArtifact($url, $sha256, $bytes);
    }

    /**
     * The value if it is an HTTPS URL of plain characters, `''` otherwise.
     *
     * Checked here as well as at download time. The downloader's refusal protects the
     * transfer, and this one keeps a plain-HTTP link out of the card, where it would render
     * as something for the user to click. The characters matter too, because the card writes a
     * file's URL into a command a person pastes into a shell.
     */
    private function httpsUrl(mixed $value): string
    {
        $url = trim(Cast::toString($value));

        return strlen($url) <= self::MAX_URL_LENGTH && preg_match(self::URL_PATTERN, $url) === 1 ? $url : '';
    }
}
