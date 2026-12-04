<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Identity\PeopleRepository;

/**
 * Deletes the images and credits a metadata provider supplied once they are older than
 * {@see SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS}, for any connection, enabled or not. See
 * docs/METADATA_PROVIDERS.md "How long provider data is kept".
 *
 * Three things go: cached posters, backdrops and photos past the limit; credits written past it
 * or whose title row from that connection is gone or holds no answer; and the people only those
 * credits named. A read already ignores an image that old, and this deletes it whatever File
 * Cleanup's state. {@see MetadataProviderExpiry}
 * deletes the title rows themselves.
 */
class MetadataProviderImageExpiry
{
    public function __construct(
        private readonly ArtworkCacheStore $artworkCache,
        private readonly PeopleRepository $people,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return Result<int> images, credits and people deleted */
    public function run(): Result
    {
        $keepSeconds = SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86400;
        $images = $this->artworkCache->deleteKeysOlderThan(MetadataProviderImageKeys::TITLE_PREFIX, $keepSeconds)
            + $this->artworkCache->deleteKeysOlderThan(MetadataProviderImageKeys::PERSON_PREFIX, $keepSeconds)
            + $this->artworkCache->deleteKeysOlderThan(MetadataProviderImageKeys::CANDIDATE_PREFIX, $keepSeconds);

        $cutoff = DbClock::fromTimestamp((int) DbClock::parse(DbClock::now()) - $keepSeconds);
        $credits = 0;
        $people = 0;
        do {
            $batch = $this->people->deleteExpiredProviderCredits($cutoff, SettingsRegistry::METADATA_PROVIDER_CREDIT_CHUNK);
            if ($batch->isFailure()) {
                return $batch;
            }
            $credits += $batch->getValue()['credits'];
            $people += $batch->getValue()['people'];
        } while ($batch->getValue()['credits'] > 0);

        $total = $images + $credits + $people;
        if ($total > 0) {
            $this->logger->info(sprintf(
                'Deleted %s, %s and %s a metadata provider supplied more than %d days ago.',
                CountFormatter::withNoun($images, 'image', 'images'),
                CountFormatter::withNoun($credits, 'credit', 'credits'),
                CountFormatter::withNoun($people, 'person', 'people'),
                SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS,
            ), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($total, 'Expired metadata provider images and credits deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
