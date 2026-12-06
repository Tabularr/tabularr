<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Json;

/** Reads the metadata consumers of a media manager, which write files beside the media. */
class ServarrMetadataClient extends AbstractServarrClient
{
    /** @return Result<list<array<array-key, mixed>>> */
    public function getConsumers(ServarrContext $context): Result
    {
        $url = $context->getApiPrefix() . '/metadata';
        $body = $this->getRawJsonBody($context, $url, 'Error fetching metadata settings');
        if ($body === null) {
            return Result::commandFailure('Could not read the metadata settings of ' . LogText::name($context->getConnectionName()) . ' (' . UrlRedactor::redact($url) . ').')
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_values(array_filter(Json::decodeArrayOrEmpty($body), is_array(...))), '', LogLevel::Debug);
    }
}
