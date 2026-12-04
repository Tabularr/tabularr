<?php

declare(strict_types=1);

/**
 * Writes `api/openapi.json` from `api/openapi.yaml`, the description of the public API.
 *
 * Usage:
 *   php tools/openapi-build.php           write the JSON
 *   php tools/openapi-build.php --check   exit 1 when the JSON differs from the YAML
 *
 * The YAML is the one people edit. The app serves the JSON, so a release needs no YAML
 * parser. `OpenApiDocumentTest` fails when the two differ. See docs/API.md "The spec".
 */

require __DIR__ . '/../vendor/autoload.php';

use Tests\Support\Web\OpenApiDocument;

$check = in_array('--check', array_slice($argv, 1), true);
$built = OpenApiDocument::buildJson();
$target = OpenApiDocument::jsonPath();

if ($check) {
    $current = is_file($target) ? file_get_contents($target) : false;
    if ($current !== $built) {
        fwrite(STDERR, "api/openapi.json is out of date. Run: php tools/openapi-build.php\n");
        exit(1);
    }
    echo "api/openapi.json matches api/openapi.yaml.\n";
    exit(0);
}

if (file_put_contents($target, $built) === false) {
    fwrite(STDERR, "Could not write api/openapi.json.\n");
    exit(1);
}
echo "Wrote api/openapi.json.\n";
