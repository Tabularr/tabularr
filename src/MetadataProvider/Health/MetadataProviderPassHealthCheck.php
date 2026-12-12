<?php

declare(strict_types=1);

namespace App\MetadataProvider\Health;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\MetadataProviderPassOutcome;
use App\MetadataProvider\Models\MetadataProviderPassRecord;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use Override;

/**
 * Reports metadata providers whose last pass was throttled or had its key refused.
 *
 * A pass is throttled when it ended because 429s outlasted their retries, or when it finished
 * after at least {@see SettingsRegistry::METADATA_PROVIDER_THROTTLED_ANSWER_WARNING} 429s. A
 * warning clears after a later pass that finishes below that count, when the connection's key
 * or type changes, and {@see SettingsRegistry::METADATA_PROVIDER_PASS_WARNING_HOURS} after its pass.
 * It reads {@see MetadataProviderPassRepository} and opens no socket.
 */
final readonly class MetadataProviderPassHealthCheck implements HealthCheck
{
    /** Stable id for the throttled row, so the UI can target it. */
    public const string THROTTLED_KEY = 'metadata_providers.throttled';

    /** Stable id for the refused key row, so the UI can target it. */
    public const string KEY_REFUSED_KEY = 'metadata_providers.key_refused';

    public function __construct(
        private ConnectionRegistry $connectionRegistry,
        private MetadataProviderTitlesRegistry $titlesRegistry,
        private MetadataProviderPassRepository $passes,
        private DateFormatterFactory $dateFormatterFactory,
        private ResultHandler $resultHandler,
    ) {}

    /** @return list<HealthIssue> */
    #[Override]
    public function issues(): array
    {
        $read = $this->passes->lastPasses()->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [HealthIssue::notChecked(self::KEY_REFUSED_KEY, 'Could not check the metadata providers', 'the results of the last metadata provider updates', 'a metadata provider refused its API key or is throttling requests')];
        }
        if ($read->getValue() === []) {
            return [];
        }
        $passes = $read->getValue();
        $since = time() - SettingsRegistry::METADATA_PROVIDER_PASS_WARNING_HOURS * 3600;

        /** @var list<array{Connection, MetadataProviderPassRecord}> $throttled */
        $throttled = [];
        /** @var list<array{Connection, MetadataProviderPassRecord}> $refused */
        $refused = [];
        foreach ($this->connectionRegistry->getEnabledConnections() as $connection) {
            $pass = $passes[$connection->id] ?? null;
            if ($pass === null || $this->titlesRegistry->forType($connection->type) === null
                || $pass->fingerprint !== ConnectionHealthLedger::fingerprint($connection)
                || (DbClock::parse($pass->endedAt) ?? 0) < $since) {
                continue;
            }
            if ($pass->outcome === MetadataProviderPassOutcome::KeyRefused) {
                $refused[] = [$connection, $pass];
            } elseif (self::isThrottled($pass)) {
                $throttled[] = [$connection, $pass];
            }
        }
        if ($throttled === [] && $refused === []) {
            return [];
        }

        $dates = $this->dateFormatterFactory->create();
        $issues = [];
        if ($refused !== []) {
            $issues[] = new HealthIssue(
                key: self::KEY_REFUSED_KEY,
                severity: HealthSeverity::Warning,
                title: count($refused) === 1
                    ? self::name($refused[0][0]) . ' refused its API key'
                    : CountFormatter::format(count($refused)) . ' metadata providers refused their API keys',
                message: self::refusedMessage($refused, $dates),
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            );
        }
        if ($throttled !== []) {
            $issues[] = new HealthIssue(
                key: self::THROTTLED_KEY,
                severity: HealthSeverity::Warning,
                title: count($throttled) === 1
                    ? self::name($throttled[0][0]) . ' is throttling requests'
                    : CountFormatter::format(count($throttled)) . ' metadata providers are throttling requests',
                message: self::throttledMessage($throttled, $dates),
                actionUrl: '/settings/connections',
                actionLabel: 'Open Connections',
            );
        }

        return $issues;
    }

    /** Whether the pass ended on 429s or finished with too many of them. */
    private static function isThrottled(MetadataProviderPassRecord $pass): bool
    {
        return $pass->outcome === MetadataProviderPassOutcome::RateLimited
            || $pass->throttledAnswers >= SettingsRegistry::METADATA_PROVIDER_THROTTLED_ANSWER_WARNING;
    }

    /** @param list<array{Connection, MetadataProviderPassRecord}> $affected */
    private static function refusedMessage(array $affected, DateFormatter $dates): string
    {
        $sentences = [];
        foreach ($affected as [$connection, $pass]) {
            $sentences[] = sprintf('"%s" refused its API key in the pass of %s, so the pass stopped.', self::name($connection), $dates->absolute($pass->endedAt));
        }
        $sentences[] = 'Titles get no new data from ' . (count($affected) === 1 ? 'it' : 'them')
            . ' until the key works. Enter a key of your own on the connection, and this clears after a pass that finishes.';

        return implode(' ', $sentences);
    }

    /** @param list<array{Connection, MetadataProviderPassRecord}> $affected */
    private static function throttledMessage(array $affected, DateFormatter $dates): string
    {
        $sentences = [];
        foreach ($affected as [$connection, $pass]) {
            $sentences[] = $pass->outcome === MetadataProviderPassOutcome::RateLimited
                ? sprintf(
                    '"%s" kept answering 429 Too Many Requests after every retry, so the pass of %s stopped early. It answered 429 to %s of its %s requests.',
                    self::name($connection),
                    $dates->absolute($pass->endedAt),
                    CountFormatter::format($pass->throttledAnswers),
                    CountFormatter::format($pass->answers),
                )
                : sprintf(
                    '"%s" answered 429 Too Many Requests to %s of %s requests in the pass of %s.',
                    self::name($connection),
                    CountFormatter::format($pass->throttledAnswers),
                    CountFormatter::format($pass->answers),
                    $dates->absolute($pass->endedAt),
                );
        }
        $sentences[] = 'Each 429 waits before its retry, so a pass takes longer and fetches less. The next pass resumes, and this clears after one that finishes with fewer than '
            . SettingsRegistry::METADATA_PROVIDER_THROTTLED_ANSWER_WARNING . '.';

        return implode(' ', $sentences);
    }

    private static function name(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }
}
