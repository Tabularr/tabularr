<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/** Loads every valid file quality from one Sonarr or Radarr connection. */
class ServarrQualityDefinitionClient extends AbstractServarrClient
{
    /** @return Result<array<string, ServarrQualityChoice>> */
    public function choices(ServarrContext $context): Result
    {
        $data = $this->getJsonList($context, $context->getApiPrefix() . '/qualitydefinition', 'Could not load quality definitions');
        if ($data === null || !array_is_list($data) || $data === []) {
            return Result::commandFailure('Quality definitions could not be loaded from ' . LogText::name($context->getConnectionName()) . '.');
        }
        $choices = [];
        foreach ($data as $row) {
            if (!is_array($row) || !is_array($row['quality'] ?? null)) {
                return Result::commandFailure('A quality definition is invalid in ' . LogText::name($context->getConnectionName()) . '.');
            }
            $quality = $row['quality'];
            if (!is_int($quality['id'] ?? null) || $quality['id'] < 0 || !is_string($quality['name'] ?? null) || $quality['name'] === '') {
                return Result::commandFailure('A quality identifier is invalid in ' . LogText::name($context->getConnectionName()) . '.');
            }
            /** @var array<string, mixed> $quality */
            $choice = new ServarrQualityChoice(Cast::toString($row['title'] ?? $quality['name']), $quality);
            $choices[$choice->key()] = $choice;
        }
        return Result::successWithArray($choices);
    }
}
