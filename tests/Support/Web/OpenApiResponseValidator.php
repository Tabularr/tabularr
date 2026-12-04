<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Http\Response;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/**
 * Validates a real v1 response against the operation's schema in `api/openapi.json`.
 *
 * The schema is found by path, method, status and media type, so a response with a status
 * or a content type the description does not list fails as surely as a body that does not
 * match. See docs/API.md "The spec".
 */
final class OpenApiResponseValidator
{
    private const string DOCUMENT_ID = 'https://tabularr.invalid/api/v1/openapi.json';

    private static ?Validator $validator = null;

    /** @var array<string, mixed>|null */
    private static ?array $document = null;

    /**
     * @param string $path The operation's path as the description spells it, such as `/system/status`.
     */
    public static function assertMatches(Response $response, string $path, string $method): void
    {
        $status = (string) $response->getStatusCode();
        $paths = self::document()['paths'] ?? null;
        Assert::assertIsArray($paths);
        $item = $paths[$path] ?? null;
        $operation = is_array($item) ? ($item[strtolower($method)] ?? null) : null;
        Assert::assertIsArray($operation, sprintf('api/openapi.yaml has no %s %s.', strtoupper($method), $path));
        $responses = $operation['responses'] ?? [];
        Assert::assertIsArray($responses);
        Assert::assertArrayHasKey($status, $responses, sprintf('%s %s does not list a %s response.', strtoupper($method), $path, $status));

        $mediaType = trim(explode(';', $response->getHeaders()['Content-Type'] ?? '')[0]);
        $pointer = self::responsePointer($path, strtolower($method), $status, $responses[$status]);
        $resolved = self::resolve($pointer);
        if (!array_key_exists('content', $resolved)) {
            // A response the description lists without content, such as a 204, has no body.
            Assert::assertSame('', $response->getBody(), sprintf('%s %s %s lists no content and answered a body.', strtoupper($method), $path, $status));
            Assert::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->getHeaders()['X-Request-Id'] ?? '', 'Every v1 response carries X-Request-Id.');
            return;
        }
        $content = $resolved['content'];
        Assert::assertIsArray($content);
        // A file's bytes are listed as `*/*` with no schema, so only the headers are checked.
        if (!array_key_exists($mediaType, $content) && array_key_exists('*/*', $content)) {
            Assert::assertIsArray($content['*/*']);
            Assert::assertArrayNotHasKey('schema', $content['*/*'], sprintf('%s %s %s lists a schema for */*.', strtoupper($method), $path, $status));
            Assert::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->getHeaders()['X-Request-Id'] ?? '', 'Every v1 response carries X-Request-Id.');
            return;
        }
        Assert::assertArrayHasKey($mediaType, $content, sprintf('%s %s %s does not list %s.', strtoupper($method), $path, $status, $mediaType));

        $data = json_decode($response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        $errors = self::schemaErrors($data, $pointer . '/content/' . self::escape($mediaType) . '/schema');
        Assert::assertSame([], $errors, sprintf(
            "%s %s %s does not match its schema:\n  %s\n%s",
            strtoupper($method),
            $path,
            $status,
            implode("\n  ", $errors),
            $response->getBody(),
        ));
        Assert::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->getHeaders()['X-Request-Id'] ?? '', 'Every v1 response carries X-Request-Id.');
    }

    /**
     * Why $data breaks the schema at $schemaPointer, a JSON Pointer into `api/openapi.json`, or
     * an empty list when it matches. $data is decoded with objects, so `{}` stays an object.
     *
     * @return list<string>
     */
    public static function schemaErrors(mixed $data, string $schemaPointer): array
    {
        // A path template's braces are not allowed in a URI fragment, so they are percent-encoded.
        $fragment = str_replace(['{', '}'], ['%7B', '%7D'], $schemaPointer);
        $error = self::validator()->validate($data, (object) ['$ref' => self::DOCUMENT_ID . '#' . $fragment])->error();

        return $error === null ? [] : array_values(array_map(
            static fn(mixed $line): string => is_string($line) ? $line : (string) json_encode($line),
            (new ErrorFormatter())->formatFlat($error),
        ));
    }

    /**
     * The path of the operation a request path calls, such as `/tags/{key}` for `/tags/drama`.
     * A literal segment wins over a parameter, as the router matches.
     */
    public static function operationPath(string $path, string $method): string
    {
        $path = (string) preg_replace('#^/api/v1#', '', $path);
        $paths = self::document()['paths'] ?? [];
        Assert::assertIsArray($paths);
        $best = null;
        $bestLiterals = -1;
        foreach ($paths as $template => $item) {
            if (!is_array($item) || !isset($item[strtolower($method)])) {
                continue;
            }
            $pattern = '#^' . preg_replace('#\\\\\{[^/]+?\\\\\}#', '[^/]+', preg_quote((string) $template, '#')) . '$#';
            if (preg_match($pattern, $path) !== 1) {
                continue;
            }
            $literals = substr_count((string) $template, '/') - substr_count((string) $template, '{');
            if ($literals > $bestLiterals) {
                $best = (string) $template;
                $bestLiterals = $literals;
            }
        }
        Assert::assertNotNull($best, sprintf('api/openapi.yaml has no %s operation that serves %s.', strtoupper($method), $path));

        return $best;
    }

    /** The description decoded with objects, as the validator reads it, for walking its examples. */
    public static function rawDocument(): object
    {
        $raw = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/api/openapi.json'), false, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsObject($raw);

        return $raw;
    }

    /** @return array<string, mixed> */
    public static function document(): array
    {
        if (self::$document === null) {
            $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
            Assert::assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            self::$document = $decoded;
        }

        return self::$document;
    }

    /** The pointer to a response, following one `$ref` into `components.responses`. */
    private static function responsePointer(string $path, string $method, string $status, mixed $response): string
    {
        if (is_array($response) && is_string($response['$ref'] ?? null)) {
            return substr($response['$ref'], 1);
        }

        return '/paths/' . self::escape($path) . '/' . $method . '/responses/' . $status;
    }

    /** @return array<string, mixed> */
    private static function resolve(string $pointer): array
    {
        $node = self::document();
        foreach (array_slice(explode('/', $pointer), 1) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            Assert::assertIsArray($node);
            Assert::assertArrayHasKey($segment, $node, 'api/openapi.yaml has no ' . $pointer);
            $node = $node[$segment];
        }
        Assert::assertIsArray($node);

        /** @var array<string, mixed> $node */
        return $node;
    }

    private static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            $validator = new Validator();
            $validator->resolver()?->registerRaw(self::rawDocument(), self::DOCUMENT_ID);
            self::$validator = $validator;
        }

        return self::$validator;
    }
}
