<?php

declare(strict_types=1);

/**
 * Raises the wrong episodes a media server shows and stops at one step, for
 * {@see \Tests\Integration\Notifications\KilledEpisodeMismatchTest} to kill it there.
 *
 *     php run_episode_mismatch_until.php <before-keep|after-keep> <marker file>
 *
 * `before-keep` stops once the files hold their event's id, and `after-keep` once the event is kept.
 */

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\EpisodeGuard\ShownEpisodeSeries;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\Notifications\NotificationSenderLauncher;
use App\Tasks\System\EpisodeMismatchNotifier;

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

$argv = $GLOBALS['argv'] ?? [];
$step = is_array($argv) && is_string($argv[1] ?? null) ? $argv[1] : '';
$marker = is_array($argv) && is_string($argv[2] ?? null) ? $argv[2] : '';

/** @var MainDatabase $main */
$main = $container->get(MainDatabase::class);
/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);
/** @var SqliteRunnerFactory $factory */
$factory = $container->get(SqliteRunnerFactory::class);
/** @var MetadataProviderTitlesRegistry $titles */
$titles = $container->get(MetadataProviderTitlesRegistry::class);

$repository = new class ($main, $logger, $factory, $titles) extends ShownEpisodeRepository {
    public string $step = '';
    public string $marker = '';

    public function page(array $kinds, int $limit, int $offset, ?int $titleId = null, ?string $eventId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null, bool $hidden = false): Result
    {
        $this->stopAt('before-keep');

        return parent::page($kinds, $limit, $offset, $titleId, $eventId, $search, $series, $hidden);
    }

    public function announced(array $kinds, string $eventId): Result
    {
        $this->stopAt('after-keep');

        return parent::announced($kinds, $eventId);
    }

    private function stopAt(string $step): void
    {
        if ($this->step !== $step) {
            return;
        }
        file_put_contents($this->marker, $step);
        sleep(120);
        exit(1);
    }
};
$repository->step = $step;
$repository->marker = $marker;
$container->set(ShownEpisodeRepository::class, $repository);
// The test reads the deliveries, so nothing sends them.
$container->set(NotificationSenderLauncher::class, new class extends NotificationSenderLauncher {
    public function __construct() {}

    public function startIfIdle(): Result
    {
        return Result::successWithBool(false);
    }
});

/** @var EpisodeMismatchNotifier $notifier */
$notifier = $container->get(EpisodeMismatchNotifier::class);
$notifier->notify();

exit(0);
