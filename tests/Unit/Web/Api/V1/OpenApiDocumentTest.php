<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api\V1;

use App\Auth\ApiTokenService;
use App\Web\Api\V1\Http\ErrorCode;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\OpenApiDocument;
use Tests\Support\Web\OpenApiResponseValidator;

/**
 * `api/openapi.yaml` is the API's contract, and these checks keep it and the code saying the
 * same thing. See docs/API.md "The spec".
 */
final class OpenApiDocumentTest extends TestCase
{
    /** The app serves the JSON, so a YAML edit that was never built is a description nobody sees. */
    public function testTheServedJsonIsBuiltFromTheYaml(): void
    {
        self::assertSame(
            OpenApiDocument::buildJson(),
            (string) file_get_contents(OpenApiDocument::jsonPath()),
            'api/openapi.json is out of date. Run: php tools/openapi-build.php',
        );
    }

    public function testItIsOpenApiThreeOne(): void
    {
        self::assertSame('3.1.0', OpenApiDocument::read()['openapi'] ?? null);
    }

    /** The error catalog is every code {@see ErrorCode} can answer, and no other. */
    public function testTheErrorCatalogIsTheErrorCodeEnum(): void
    {
        self::assertSame(
            array_map(static fn(ErrorCode $code): string => $code->value, ErrorCode::cases()),
            $this->schema('ErrorCode')['enum'] ?? null,
        );
    }

    /** The scopes a token may hold are the ones Settings, Security mints. */
    public function testTheScopesAreTheMintableScopes(): void
    {
        self::assertSame(ApiTokenService::SCOPES, $this->schema('Scope')['enum'] ?? null);
    }

    /**
     * Every operation names itself and the scope it needs, so a reader of the reference knows
     * which token can call it. An operation open to anybody says so with `security: []`.
     */
    public function testEveryOperationNamesItsIdAndScope(): void
    {
        $ids = [];
        foreach (self::operations() as $label => $operation) {
            self::assertIsString($operation['operationId'] ?? null, $label . ' has no operationId.');
            $ids[] = $operation['operationId'];
            if (($operation['security'] ?? null) === []) {
                self::assertArrayNotHasKey('x-required-scope', $operation, $label . ' is open to anybody and names a scope.');
                continue;
            }
            self::assertContains($operation['x-required-scope'] ?? null, ApiTokenService::SCOPES, $label . ' names no scope a token can hold.');
        }

        self::assertSame(array_values(array_unique($ids)), $ids, 'Two operations share an operationId.');
    }

    /**
     * Every operation that needs a token can answer each refusal the kernel and V1Auth give,
     * and the `400` with which it refuses a query parameter it does not take.
     */
    public function testEveryGatedOperationListsTheRefusals(): void
    {
        foreach (self::operations() as $label => $operation) {
            if (($operation['security'] ?? null) === []) {
                continue;
            }
            $responses = $operation['responses'] ?? [];
            self::assertIsArray($responses);
            foreach (['400', '401', '403', '429'] as $status) {
                self::assertArrayHasKey($status, $responses, $label . ' does not list ' . $status . '.');
            }
        }
    }

    /** Every operation that takes a body can refuse one past the limit. */
    public function testEveryOperationWithABodyListsTheSizeRefusal(): void
    {
        $checked = 0;
        foreach (self::operations() as $label => $operation) {
            if (!isset($operation['requestBody'])) {
                continue;
            }
            $responses = $operation['responses'] ?? [];
            self::assertIsArray($responses);
            self::assertArrayHasKey('413', $responses, $label . ' does not list 413.');
            $checked++;
        }

        self::assertGreaterThanOrEqual(13, $checked, 'Fewer operations with a body were checked than the description holds.');
    }

    /** Every example in the description matches the schema beside it, so no example drifts from the contract. */
    public function testEveryExampleMatchesItsSchema(): void
    {
        $checked = 0;
        foreach (self::examples(OpenApiResponseValidator::rawDocument(), '') as [$pointer, $name, $value]) {
            $errors = OpenApiResponseValidator::schemaErrors($value, $pointer . '/schema');
            self::assertSame([], $errors, sprintf("The example %s at %s does not match its schema:\n  %s", $name, $pointer, implode("\n  ", $errors)));
            $checked++;
        }

        self::assertGreaterThanOrEqual(89, $checked, 'Fewer examples were checked than the description holds.');
    }

    /** The check above refuses an example that breaks its schema, so its pass means something. */
    public function testABrokenExampleIsRefused(): void
    {
        $problem = (object) ['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'code' => 'no_such_code', 'detail' => 'x', 'requestId' => '9a41c07e2b5d8f13'];

        self::assertNotSame([], OpenApiResponseValidator::schemaErrors($problem, '/components/schemas/Problem'));
    }

    /**
     * Every JSON request body and every response with a schema carries an example, which the
     * website's API reference shows beside the operation.
     */
    public function testEveryJsonBodyAndResponseHasAnExample(): void
    {
        $document = OpenApiResponseValidator::document();
        $holders = [];
        foreach (self::operations() as $label => $operation) {
            $body = $operation['requestBody'] ?? null;
            if (is_array($body)) {
                $holders[$label . ' body'] = $body;
            }
            foreach (is_array($operation['responses'] ?? null) ? $operation['responses'] : [] as $status => $response) {
                if (is_array($response) && !isset($response['$ref'])) {
                    $holders[$label . ' ' . $status] = $response;
                }
            }
        }
        $components = is_array($document['components'] ?? null) ? $document['components'] : [];
        foreach (is_array($components['responses'] ?? null) ? $components['responses'] : [] as $name => $response) {
            self::assertIsArray($response);
            $holders['components.responses.' . $name] = $response;
        }

        $media = 0;
        foreach ($holders as $label => $holder) {
            foreach (is_array($holder['content'] ?? null) ? $holder['content'] : [] as $mediaType => $content) {
                if (!is_array($content) || !array_key_exists('schema', $content)) {
                    continue;
                }
                self::assertNotEmpty($content['examples'] ?? null, $label . ' ' . $mediaType . ' has no example.');
                $media++;
            }
        }
        self::assertGreaterThanOrEqual(80, $media, 'The walk found too few media types to have looked at the description.');
    }

    /** `x-enum-descriptions` describes every error code, in the enum's order, for the website's Errors page. */
    public function testEveryErrorCodeHasADescription(): void
    {
        $descriptions = $this->schema('ErrorCode')['x-enum-descriptions'] ?? null;
        self::assertIsArray($descriptions);

        self::assertSame($this->schema('ErrorCode')['enum'] ?? null, array_keys($descriptions));
        foreach ($descriptions as $code => $description) {
            self::assertIsString($description);
            self::assertMatchesRegularExpression('/^[A-Z`].*\.$/', $description, $code . ' needs a sentence.');
        }
    }

    /** `x-enum-statuses` gives each error code the status {@see ErrorCode::status()} answers it with. */
    public function testEveryErrorCodeNamesItsStatus(): void
    {
        $statuses = [];
        foreach (ErrorCode::cases() as $code) {
            $statuses[$code->value] = $code->status();
        }

        self::assertSame($statuses, $this->schema('ErrorCode')['x-enum-statuses'] ?? null);
    }

    /** Each scope's description is the caption Settings, Security shows beside it. */
    public function testTheScopeDescriptionsAreTheSettingsCaptions(): void
    {
        $captions = [];
        foreach (ApiTokenService::SCOPES as $scope) {
            foreach (ApiTokenService::SCOPE_DEFINITIONS as $definition) {
                if ($definition['id'] === $scope) {
                    $captions[$scope] = $definition['description'];
                }
            }
        }

        self::assertSame($captions, $this->schema('Scope')['x-enum-descriptions'] ?? null);
    }

    /**
     * `x-example-path` is the request the website's samples send, so it fits the operation's
     * path template and names only query parameters the operation takes. An operation with a
     * path parameter needs one, because a sample cannot call a template.
     */
    public function testEveryExamplePathFitsItsOperation(): void
    {
        $paths = OpenApiResponseValidator::document()['paths'] ?? [];
        self::assertIsArray($paths);
        $checked = 0;
        foreach ($paths as $template => $item) {
            self::assertIsArray($item);
            foreach ($item as $method => $operation) {
                if (!is_array($operation) || !in_array($method, ['get', 'post', 'patch', 'delete'], true)) {
                    continue;
                }
                $label = strtoupper($method) . ' ' . $template;
                $example = $operation['x-example-path'] ?? null;
                if ($example === null) {
                    self::assertStringNotContainsString('{', (string) $template, $label . ' has a path parameter and no x-example-path.');
                    continue;
                }
                self::assertIsString($example);
                $parts = explode('?', $example, 2);
                $pattern = '#^' . preg_replace('/\\\\\{[A-Za-z]+\\\\\}/', '[^/?]+', preg_quote((string) $template, '#')) . '$#';
                self::assertMatchesRegularExpression($pattern, $parts[0], $label . ' has an x-example-path outside its template.');
                parse_str($parts[1] ?? '', $query);
                foreach (array_keys($query) as $name) {
                    self::assertContains($name, self::queryParameters($operation), $label . ' has an x-example-path with a parameter it does not take.');
                }
                $checked++;
            }
        }
        self::assertGreaterThan(40, $checked);
    }

    /**
     * The examples of every media type, as their pointer, name and value.
     *
     * @return \Generator<array{string, string, mixed}>
     */
    private static function examples(mixed $node, string $pointer): \Generator
    {
        if (is_array($node)) {
            foreach ($node as $index => $child) {
                yield from self::examples($child, $pointer . '/' . $index);
            }
            return;
        }
        if (!$node instanceof \stdClass) {
            return;
        }
        if (isset($node->schema, $node->examples) && str_contains($pointer, '/content/')) {
            foreach ((array) $node->examples as $name => $example) {
                self::assertInstanceOf(\stdClass::class, $example);
                self::assertTrue(property_exists($example, 'value'), 'The example ' . $name . ' at ' . $pointer . ' has no value.');
                yield [$pointer, (string) $name, $example->value];
            }
            return;
        }
        foreach ((array) $node as $key => $child) {
            yield from self::examples($child, $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key));
        }
    }

    /**
     * The names of the query parameters an operation takes, its shared ones included.
     *
     * @param array<mixed> $operation
     * @return list<string>
     */
    private static function queryParameters(array $operation): array
    {
        $components = OpenApiResponseValidator::document()['components'] ?? [];
        self::assertIsArray($components);
        $shared = is_array($components['parameters'] ?? null) ? $components['parameters'] : [];
        $names = [];
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            self::assertIsArray($parameter);
            if (is_string($parameter['$ref'] ?? null)) {
                $parameter = $shared[substr($parameter['$ref'], strlen('#/components/parameters/'))] ?? null;
                self::assertIsArray($parameter);
            }
            if (($parameter['in'] ?? null) === 'query' && is_string($parameter['name'] ?? null)) {
                $names[] = $parameter['name'];
            }
        }

        return $names;
    }

    /** @return array<string, array<string, mixed>> */
    public static function operations(): array
    {
        $operations = [];
        $paths = OpenApiResponseValidator::document()['paths'] ?? [];
        self::assertIsArray($paths);
        foreach ($paths as $path => $item) {
            self::assertIsArray($item);
            foreach ($item as $method => $operation) {
                if (in_array($method, ['get', 'post', 'patch', 'delete'], true)) {
                    self::assertIsArray($operation);
                    /** @var array<string, mixed> $operation */
                    $operations[strtoupper($method) . ' ' . $path] = $operation;
                }
            }
        }

        return $operations;
    }

    /** @return array<string, mixed> */
    private function schema(string $name): array
    {
        $components = OpenApiResponseValidator::document()['components'] ?? null;
        self::assertIsArray($components);
        $schemas = $components['schemas'] ?? null;
        self::assertIsArray($schemas);
        $schema = $schemas[$name] ?? null;
        self::assertIsArray($schema, 'api/openapi.yaml has no schema ' . $name);

        /** @var array<string, mixed> */
        return $schema;
    }
}
