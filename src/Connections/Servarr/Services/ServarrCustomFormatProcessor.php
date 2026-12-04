<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityProfile;

class ServarrCustomFormatProcessor
{
    public function __construct(
        private readonly ServarrItemClient           $servarrItemClient,
        private readonly ServarrQualityProfileClient $servarrQualityProfileClient,
        private readonly ServarrFilesClient          $servarrFilesClient,
    ) {}

    /**
     * Returns custom-format scores per file path, or null on failure.
     *
     * @return array<string, array{totalScore: int, breakdown: array<int, array{id: int, name: string, score: int}>}>|null
     */
    public function getItemFilesCustomFormatScores(ServarrContext $context, int $itemId): ?array
    {
        $files = $this->fetchFiles($context, $itemId);
        if (empty($files)) {
            return null;
        }

        $item = $this->servarrItemClient->getItem($context, $itemId);
        if ($item === null || !isset($item['qualityProfileId'])) {
            return null;
        }
        /** @var array{qualityProfileId: int} $item */

        $qualityProfileId = (int) $item['qualityProfileId'];
        $profileScores = $this->servarrQualityProfileClient->getFormatScores($context, $qualityProfileId);

        $result = [];
        foreach ($files as $file) {
            $path = $file->path;
            if ($path === '') {
                continue;
            }

            $totalScore = $file->customFormatScore;
            $breakdown = [];

            foreach ($file->customFormats as $cf) {
                $cfId = (int) ($cf['id'] ?? 0);
                $breakdown[] = [
                    'id'    => $cfId,
                    'name'  => (string) ($cf['name'] ?? ''),
                    'score' => $profileScores[$cfId] ?? 0,
                ];
            }

            usort($breakdown, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

            $result[$path] = [
                'totalScore' => $totalScore,
                'breakdown'  => $breakdown,
            ];
        }

        return $result;
    }

    /**
     * Returns the full quality profile model for a Servarr item, or null on failure.
     */
    public function getItemQualityProfile(ServarrContext $context, int $itemId): ?ServarrQualityProfile
    {
        $item = $this->servarrItemClient->getItem($context, $itemId);
        if ($item === null || !isset($item['qualityProfileId'])) {
            return null;
        }
        /** @var array{qualityProfileId: int} $item */

        $qualityProfileId = (int) $item['qualityProfileId'];
        return $this->servarrQualityProfileClient->getQualityProfile($context, $qualityProfileId);
    }

    /**
     * @return array<int, ServarrApiFile>
     */
    private function fetchFiles(ServarrContext $context, int $itemId): array
    {
        return $this->servarrFilesClient->getFiles($context, $itemId);
    }
}
