<?php

declare(strict_types=1);

namespace App\Library\Factories;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\EpisodeParser;

class EpisodeParserFactory
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function create(string $rangePattern): EpisodeParser
    {
        $this->logger->debug('create: rangePattern=' . $rangePattern, LogCategory::forClass(self::class));
        return new EpisodeParser($rangePattern, $this->logger);
    }
}
