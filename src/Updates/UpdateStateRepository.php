<?php

declare(strict_types=1);

namespace App\Updates;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;

/**
 * Where the last check's answer is kept between the task that produced it and the page
 * that shows it.
 *
 * These are state rows rather than settings. They live in `app_settings` because that is
 * where the app keeps small keyed values, but they are this installation's history rather
 * than its configuration, which is the distinction
 * {@see \App\Backup\SettingsBundle\SettingsBundleService} draws. Every key here is prefixed
 * `updates.state.` and that prefix is on the bundle's non-portable list. Exporting the fact
 * that 0.2.0 is available, checked at 09:00, onto another machine would tell it about a
 * moment it did not live through, and could show an update banner on an installation that
 * is already newer.
 *
 * The two settings, `updates.feed_url` and `updates.channel`, deliberately do not share
 * that prefix. Those are configuration and travel normally.
 */
final class UpdateStateRepository
{
    /**
     * The prefix that marks these as non-portable.
     * {@see \App\Backup\SettingsBundle\SettingsBundleService} references it so the two cannot drift.
     * Renaming it here without renaming it there starts exporting run state again, and
     * nothing says so.
     */
    public const string KEY_PREFIX = 'updates.state.';

    private const string KEY_CHECKED_AT = self::KEY_PREFIX . 'last_checked_at';
    private const string KEY_LATEST_VERSION = self::KEY_PREFIX . 'latest_version';
    private const string KEY_NOTES_URL = self::KEY_PREFIX . 'notes_url';
    private const string KEY_FILE_URL = self::KEY_PREFIX . 'file_url';
    private const string KEY_FILE_SHA256 = self::KEY_PREFIX . 'file_sha256';
    private const string KEY_BEFORE_YOU_UPDATE = self::KEY_PREFIX . 'before_you_update';
    private const string KEY_ERROR = self::KEY_PREFIX . 'last_error';
    private const string KEY_REFUSAL = self::KEY_PREFIX . 'feed_refusal';
    private const string KEY_ACCEPTED = self::KEY_PREFIX . 'accepted_feeds';

    public function __construct(
        private readonly AppSettingsRepository $appSettings,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /**
     * The last recorded check.
     *
     * It never fails. A read error, a missing row and a state of never checked mean the
     * same thing to every caller, which is that there is nothing to show, and a `Result`
     * here would push a three-branch decision into a settings page that has one sentence to
     * say.
     */
    public function load(): UpdateCheckState
    {
        return new UpdateCheckState(
            checkedAt: $this->read(self::KEY_CHECKED_AT),
            latestVersion: $this->read(self::KEY_LATEST_VERSION),
            notesUrl: $this->read(self::KEY_NOTES_URL),
            error: $this->read(self::KEY_ERROR),
            fileUrl: $this->read(self::KEY_FILE_URL),
            fileSha256: $this->read(self::KEY_FILE_SHA256),
            feedRefusal: $this->refusal(),
            beforeYouUpdate: $this->beforeYouUpdate(),
        );
    }

    /**
     * Why the last feed that was read was refused, or `''` when it was accepted.
     *
     * A row that cannot be read counts as a refusal, so nothing is offered on a guess.
     */
    public function refusal(): string
    {
        $result = $this->appSettings->getByKey(self::KEY_REFUSAL)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return 'This installation could not read whether the update feed passed its check.';
        }

        /** @var array<string, mixed>|null $row */
        $row = $result->getValue();

        return trim(Cast::toString($row['value'] ?? ''));
    }

    /**
     * Record a feed that was not used. It stays recorded until one passes, so a check that cannot
     * reach the feed does not clear it.
     *
     * @return Result<null>
     */
    public function recordRefusal(string $reason): Result
    {
        return $this->writeAll([self::KEY_REFUSAL => $reason]);
    }

    /**
     * The newest issue time accepted from each signing key.
     *
     * A record that cannot be read is a failure rather than an empty list, because an empty list
     * lets an older feed pass. A settings import never writes it, because of {@see KEY_PREFIX}.
     *
     * @return Result<AcceptedFeeds|null>
     */
    public function acceptedFeeds(): Result
    {
        $result = $this->appSettings->getByKey(self::KEY_ACCEPTED)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return Result::databaseFailure('The record of accepted update feeds could not be read.', LogLevel::Warning)->withFailureReason(MessageAudience::Reader)
                ->withCategory(LogCategory::forClass(self::class));
        }

        /** @var array<string, mixed>|null $row */
        $row = $result->getValue();
        $text = Cast::toString($row['value'] ?? '');
        /** @var mixed $decoded */
        $decoded = $text === '' ? [] : Json::decodeValue($text, $error, true, 4);
        if (!is_array($decoded)) {
            return Result::invalidJsonFailure('The record of accepted update feeds is damaged.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $times = [];
        foreach ($decoded as $fingerprint => $issued) {
            $times[(string) $fingerprint] = Cast::toString($issued);
        }

        return Result::successWithObject(new AcceptedFeeds($text, $times), 'Read the accepted update feeds.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Record a feed whose signature passed, unless another check recorded one since `$before` was
     * read. False says that one did, so the caller reads and decides again.
     *
     * @return Result<bool>
     */
    public function recordAccepted(SignedFeed $feed, AcceptedFeeds $before): Result
    {
        $encoded = Json::encodeValue([...$before->times, $feed->fingerprint => $feed->issued]);
        if ($encoded === null) {
            return Result::unexpectedValueFailure('Could not encode the accepted update feeds.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($encoded === $before->stored) {
            return Result::successWithBool(true, 'This update feed was accepted before.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $this->appSettings->compareAndSetString(self::KEY_ACCEPTED, $before->stored, $encoded);
    }

    /**
     * Record a successful check.
     *
     * The error row is cleared at the same time. A stale failure message left beside a
     * fresh version reads as a broken installation, and this is the moment that knows the
     * previous failure is over.
     *
     * A release the feed stopped listing is recorded as its successor, or as `''` with none, so
     * a withdrawn release is not offered past the next check. The file's SHA-256 is kept beside
     * its address, because the update card's commands compare the downloaded file with it.
     *
     * @param ReleaseArtifact|null $file This host's file of that version, or null when the release publishes none for it.
     * @param array<string, list<string>> $beforeYouUpdate What each version asks before an update, by the version.
     * @return Result<null>
     */
    public function recordSuccess(string $checkedAtUtc, string $latestVersion, string $notesUrl, ?ReleaseArtifact $file, array $beforeYouUpdate = []): Result
    {
        return $this->writeAll([
            self::KEY_CHECKED_AT     => $checkedAtUtc,
            self::KEY_LATEST_VERSION => $latestVersion,
            self::KEY_NOTES_URL      => $notesUrl,
            self::KEY_FILE_URL       => $file === null ? '' : $file->url,
            self::KEY_FILE_SHA256    => $file === null ? '' : $file->sha256,
            self::KEY_BEFORE_YOU_UPDATE => $beforeYouUpdate === [] ? '' : (Json::encodeValue($beforeYouUpdate) ?? ''),
            self::KEY_ERROR          => '',
        ]);
    }

    /**
     * What each version asks before an update, as the last check recorded it. A row that cannot
     * be read holds nothing, which shows no list rather than a wrong one.
     *
     * @return array<string, list<string>>
     */
    private function beforeYouUpdate(): array
    {
        /** @var mixed $decoded */
        $decoded = Json::decodeValue($this->read(self::KEY_BEFORE_YOU_UPDATE), $jsonError, true, 4);
        $versions = [];
        foreach (is_array($decoded) ? $decoded : [] as $version => $items) {
            $texts = is_array($items) ? array_values(array_filter($items, is_string(...))) : [];
            if (is_string($version) && $texts !== []) {
                $versions[$version] = $texts;
            }
        }

        return $versions;
    }

    /**
     * Record a failed check, keeping whatever the last successful one found.
     *
     * It deliberately does not clear the version. A machine that lost its network
     * connection has not stopped having an update available, and blanking the card on a
     * transient failure is how a real finding disappears the day before someone looks for
     * it.
     *
     * @return Result<null>
     */
    public function recordFailure(string $checkedAtUtc, string $error): Result
    {
        return $this->writeAll([
            self::KEY_CHECKED_AT => $checkedAtUtc,
            self::KEY_ERROR      => $error,
        ]);
    }

    /**
     * @param array<string, string> $values
     * @return Result<null>
     */
    private function writeAll(array $values): Result
    {
        $failed = [];
        foreach ($values as $key => $value) {
            $result = $this->appSettings->upsertRaw(
                $key,
                $value,
            )->log($this->resultHandler, __METHOD__);

            if ($result->isFailure()) {
                $failed[] = $key;
            }
        }

        if ($failed !== []) {
            return Result::databaseFailure(
                'Could not persist: ' . implode(', ', $failed),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('State recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    private function read(string $key): string
    {
        $result = $this->appSettings->getByKey($key)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return '';
        }

        /** @var array<string, mixed>|null $row */
        $row = $result->getValue();

        return trim(Cast::toString($row['value'] ?? ''));
    }
}
