<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;

/**
 * Reads the languages a Sonarr or Radarr names, from `GET /language`.
 *
 * Nothing is cached. Sonarr 4 lists 48, Sonarr 5 lists 55, Radarr 6 lists 60 and Radarr 7
 * lists 61, each with Original as -2 and Unknown as 0, as measured in the lab.
 */
class ServarrLanguageClient extends AbstractServarrClient
{
    /**
     * Every language's name by id, in the app's order.
     *
     * @return Result<array<int, string>>
     */
    public function listLanguageNames(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/language', 'Error fetching the languages');
        if ($rows === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer its languages.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $names = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($name !== '') {
                $names[Cast::toInt($row['id'])] = $name;
            }
        }

        return Result::successWithArray($names, 'Read ' . CountFormatter::withNoun(count($names), 'language', 'languages') . '.', LogLevel::Debug);
    }
}
