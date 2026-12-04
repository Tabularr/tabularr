<?php

declare(strict_types=1);

namespace App\JsonFixture;

use App\Core\Utils\Json;
use function json_encode as encode_json;

json_encode(['plain']);
\json_encode(['qualified']);
encode_json(['alias']);
Json::encodeValue(['data']);
Json::encodeDisplayValue(['log']);
