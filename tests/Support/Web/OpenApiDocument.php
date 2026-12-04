<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use PHPUnit\Framework\Assert;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads the API description and renders the JSON the app serves.
 *
 * Shared by `tools/openapi-build.php` and the tests that hold the description to the code. It
 * lives with the test support because its YAML parser is a development dependency.
 */
final class OpenApiDocument
{
    public static function yamlPath(): string
    {
        return dirname(__DIR__, 3) . '/api/openapi.yaml';
    }

    public static function jsonPath(): string
    {
        return dirname(__DIR__, 3) . '/api/openapi.json';
    }

    /**
     * The description as nested arrays, read from the YAML.
     *
     * @return array<string, mixed>
     */
    public static function read(): array
    {
        $document = Yaml::parseFile(self::yamlPath());
        Assert::assertIsArray($document, 'api/openapi.yaml is not a mapping.');

        /** @var array<string, mixed> $document */
        return $document;
    }

    /**
     * The JSON the app serves: pretty printed, slashes and Unicode unescaped, one trailing
     * newline. A YAML mapping is read as an object, so an empty one such as `options: {}`
     * stays `{}` rather than becoming `[]`.
     */
    public static function buildJson(): string
    {
        $json = json_encode(Yaml::parseFile(self::yamlPath(), Yaml::PARSE_OBJECT_FOR_MAP), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $json . "\n";
    }
}
