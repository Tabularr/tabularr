<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Kernel\Definitions\ConnectionsDefinitions;

/** Generates the browser copy of the service artwork catalog. */
function service_icon_catalog_js_source(): string
{
    $rows = [];
    foreach (ServiceIconCatalog::all() as $key => $icon) {
        $logo = json_encode($icon['logo'], JSON_THROW_ON_ERROR);
        $title = json_encode($icon['title'], JSON_THROW_ON_ERROR);
        $rows[] = "    {$key}: Object.freeze({logo: {$logo}, title: {$title}}),";
    }

    return "/** Generated from App\\Config\\ServiceIconCatalog. Do not edit by hand. */\n"
        . "export const SERVICE_ICONS = Object.freeze({\n"
        . implode("\n", $rows)
        . "\n});\n";
}

$invokedAs = $_SERVER['argv'] ?? [];
if (PHP_SAPI === 'cli' && is_array($invokedAs) && isset($invokedAs[0])
    && is_string($invokedAs[0]) && realpath($invokedAs[0]) === realpath(__FILE__)) {
    // This script boots no container, so it installs the connection types Bootstrap would.
    ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    file_put_contents(__DIR__ . '/../web/assets/js/app/service-icon-catalog.js', service_icon_catalog_js_source());
}
