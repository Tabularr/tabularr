<?php

declare(strict_types=1);

namespace Site\Api;

use Site\Markdown\NavigationPaths;

/**
 * Builds the API reference's prepared data from `openapi.json`.
 *
 * Every text of the description is rendered from Markdown here, once, and every sample and
 * example is written out, so a page only prints what this returns.
 *
 * @phpstan-import-type ReferenceArray from ApiReference
 * @phpstan-import-type OperationArray from ApiReference
 * @phpstan-import-type FieldArray from ApiReference
 * @phpstan-import-type WebhookArray from ApiReference
 */
final class ApiBuilder
{
    private const array METHODS = ['get', 'post', 'patch', 'delete'];

    private const array REASONS = [
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 204 => 'No Content', 206 => 'Partial Content',
        400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 409 => 'Conflict', 416 => 'Range Not Satisfiable',
        422 => 'Unprocessable Content', 429 => 'Too Many Requests', 500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    /** @var array<string, mixed> */
    private array $spec;

    private object $raw;

    /**
     * A description that is not a JSON object reads as an empty one, which has no operation.
     */
    private function __construct(string $json)
    {
        $raw        = json_decode($json, false);
        $this->spec = $this->map(json_decode($json, true));
        $this->raw  = $raw instanceof \stdClass ? $raw : new \stdClass();
    }

    /**
     * @return ReferenceArray
     */
    public static function build(string $json): array
    {
        return (new self($json))->reference();
    }

    /** An `operationId` in kebab case, as an operation's URL names it. */
    public static function slug(string $name): string
    {
        return strtolower((string) preg_replace(['/([a-z0-9])([A-Z])/', '/[^A-Za-z0-9]+/'], ['$1-$2', '-'], $name));
    }

    /**
     * @return ReferenceArray
     */
    private function reference(): array
    {
        $groups = [];
        foreach ($this->list($this->spec['tags'] ?? []) as $tag) {
            $name = $this->string($this->map($tag)['name'] ?? '');
            $groups[$name] = ['slug' => self::slug($name), 'title' => $name, 'operations' => []];
        }

        foreach ($this->map($this->spec['paths'] ?? []) as $path => $item) {
            foreach (self::METHODS as $method) {
                $operation = $this->map($this->map($item)[$method] ?? null);
                if ($operation === []) {
                    continue;
                }
                $tag = $this->string($this->list($operation['tags'] ?? [])[0] ?? '');
                $groups[$tag] ??= ['slug' => self::slug($tag), 'title' => $tag, 'operations' => []];
                $groups[$tag]['operations'][] = $this->operation((string) $path, $method, $operation, $groups[$tag]['slug']);
            }
        }

        $info = $this->map($this->spec['info'] ?? []);

        return [
            'title'           => $this->string($info['title'] ?? ''),
            'descriptionHtml' => SpecMarkdown::html($this->string($info['description'] ?? '')),
            'groups'          => array_values(array_filter($groups, static fn(array $g): bool => $g['operations'] !== [])),
            'errors'          => $this->errors(),
            'errorExamples'   => $this->errorExamples(),
            'scopes'          => $this->scopes($groups),
            'webhooks'        => $this->webhooks(),
        ];
    }

    /**
     * Every notification the app sends, from the description's `webhooks`, in its order: the
     * envelope's fields, the fields of the type's `data`, and its examples.
     *
     * @return list<WebhookArray>
     */
    private function webhooks(): array
    {
        $webhooks = [];
        foreach ($this->map($this->spec['webhooks'] ?? []) as $type => $item) {
            $operation = $this->map($this->map($item)['post'] ?? null);
            if ($operation === []) {
                continue;
            }
            $type        = (string) $type;
            $pointer     = '/webhooks/' . $this->escape($type) . '/post/requestBody/content/application~1json';
            $content     = $this->map($this->map($this->map($operation['requestBody'] ?? [])['content'] ?? [])['application/json'] ?? []);
            $envelope    = $this->merged($content['schema'] ?? []);
            $description = $this->string($operation['description'] ?? '');
            $examples    = [];
            foreach ($this->examples($pointer) as $name => [$summary, $value]) {
                $examples[] = ['label' => 'POST', 'name' => $name, 'summary' => $summary, 'json' => RequestSamples::json($value)];
            }
            $webhooks[] = [
                'type'            => $type,
                'slug'            => self::slug($type),
                'summary'         => $this->string($operation['summary'] ?? $type),
                'descriptionHtml' => SpecMarkdown::html($description),
                'lede'            => $this->lede($description),
                'fields'          => $this->schemaFields($envelope),
                'dataFields'      => $this->schemaFields($this->merged($this->map($envelope['properties'] ?? [])['data'] ?? [])),
                'examples'        => $examples,
            ];
        }

        return $webhooks;
    }

    /**
     * A schema with its `$ref` followed and its `allOf` members folded into one object. A
     * later member's property is laid over the earlier one's, so a `const` keeps the type and
     * the description it narrows.
     *
     * @return array<string, mixed>
     */
    private function merged(mixed $schema): array
    {
        $schema = $this->map($this->resolve($schema));
        if (!isset($schema['allOf'])) {
            return $schema;
        }
        $merged = $schema;
        unset($merged['allOf']);
        foreach ($this->list($schema['allOf']) as $member) {
            $member     = $this->merged($member);
            $properties = $this->map($merged['properties'] ?? []);
            foreach ($this->map($member['properties'] ?? []) as $name => $property) {
                $properties[$name] = array_merge($this->map($properties[$name] ?? []), $this->map($property));
            }
            $merged['properties'] = $properties;
            $merged['required']   = array_values(array_unique(array_map($this->string(...), [...$this->list($merged['required'] ?? []), ...$this->list($member['required'] ?? [])])));
            $merged['description'] ??= $member['description'] ?? null;
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $operation
     * @return OperationArray
     */
    private function operation(string $path, string $method, array $operation, string $groupSlug): array
    {
        $id         = $this->string($operation['operationId'] ?? '');
        $open       = ($operation['security'] ?? null) === [];
        $parameters = array_map(fn(mixed $p): array => $this->map($this->resolve($p)), $this->list($operation['parameters'] ?? []));
        $idempotent = false;
        $headers    = [];
        $fields     = [];
        if (!$open) {
            $headers[] = $this->field('Authorization', 'string', true, SpecMarkdown::html('An API token from ' . NavigationPaths::of('Settings', 'Security') . ', as `Bearer <token>`.'), null, []);
        }
        foreach ($parameters as $parameter) {
            $in = $this->string($parameter['in'] ?? '');
            if ($in === 'header' && ($parameter['name'] ?? null) === 'Idempotency-Key') {
                $idempotent = true;
            }
            $field = $this->parameterField($parameter);
            if ($in === 'header') {
                $headers[] = $field;
            } else {
                $fields[] = $field;
            }
        }

        [$mediaType, $bodySchema, $bodyRequired, $bodyPointer] = $this->body($path, $method, $operation);
        $bodyValue = $bodyPointer === null ? null : $this->firstExample($bodyPointer);

        $responses = [];
        $examples  = [];
        $success   = 0;
        $answer    = RequestSamples::ANSWER_NONE;
        foreach ($this->map($operation['responses'] ?? []) as $status => $response) {
            $status   = (int) $status;
            $pointer  = $this->responsePointer($path, $method, (string) $status, $response);
            $resolved = $this->map($this->resolve($response));
            $content  = $this->map($resolved['content'] ?? []);
            $responses[] = [
                'status' => $status,
                'ok'     => $status < 400,
                'html'   => SpecMarkdown::html($this->string($resolved['description'] ?? '')),
                'codes'  => $this->codes($pointer, $content),
            ];
            if ($status >= 300) {
                continue;
            }
            $success = $success === 0 ? $status : $success;
            if (isset($content['*/*'])) {
                $answer = RequestSamples::ANSWER_FILE;
            } elseif ($content !== [] && $answer !== RequestSamples::ANSWER_FILE) {
                $answer = $this->isCollection($content) ? RequestSamples::ANSWER_PAGE : RequestSamples::ANSWER_DATA;
            }
            foreach (array_keys($content) as $type) {
                foreach ($this->examples($pointer . '/content/' . $this->escape((string) $type)) as $name => [$summary, $value]) {
                    $examples[] = [
                        'label'   => $status . ' ' . (self::REASONS[$status] ?? ''),
                        'name'    => $name,
                        'summary' => $summary,
                        'json'    => RequestSamples::json($value),
                    ];
                }
            }
        }

        $requestPath = $this->string($operation['x-example-path'] ?? $path);

        return [
            'id'              => $id,
            'slug'            => self::slug($id),
            'group'           => $groupSlug,
            'method'          => strtoupper($method),
            'path'            => $path,
            'summary'         => $this->string($operation['summary'] ?? $id),
            'descriptionHtml' => SpecMarkdown::html($this->string($operation['description'] ?? '')),
            'lede'            => $this->lede($this->string($operation['description'] ?? '')),
            'scope'           => $open ? '' : $this->string($operation['x-required-scope'] ?? ''),
            'open'            => $open,
            'idempotent'      => $idempotent,
            'success'         => $success,
            'headers'         => $headers,
            'parameters'      => $fields,
            'body'            => [
                'mediaType'       => $mediaType ?? '',
                'required'        => $bodyRequired,
                'descriptionHtml' => SpecMarkdown::html($this->string($bodySchema['description'] ?? '')),
                'fields'          => $this->schemaFields($bodySchema),
            ],
            'responses'       => $responses,
            'examples'        => $examples,
            'curl'            => RequestSamples::curl(strtoupper($method), $requestPath, !$open, $idempotent, $mediaType, $bodyValue, $answer),
            'python'          => RequestSamples::python(strtoupper($method), $requestPath, !$open, $idempotent, $bodyValue, $answer),
        ];
    }

    /**
     * The request body's media type, its schema, whether it is required, and its pointer.
     *
     * @param array<string, mixed> $operation
     * @return array{0: ?string, 1: array<string, mixed>, 2: bool, 3: ?string}
     */
    private function body(string $path, string $method, array $operation): array
    {
        $body = $this->map($operation['requestBody'] ?? []);
        foreach ($this->map($body['content'] ?? []) as $type => $content) {
            $pointer = '/paths/' . $this->escape($path) . '/' . $method . '/requestBody/content/' . $this->escape((string) $type);

            return [(string) $type, $this->map($this->resolve($this->map($content)['schema'] ?? [])), ($body['required'] ?? false) === true, $pointer];
        }

        return [null, [], false, null];
    }

    /**
     * @param array<string, mixed> $parameter
     * @return FieldArray
     */
    private function parameterField(array $parameter): array
    {
        $schema      = $this->map($parameter['schema'] ?? []);
        $description = $this->string($parameter['description'] ?? '');
        if ($description === '') {
            $description = $this->string($this->map($this->resolve($schema))['description'] ?? '');
        }

        return $this->field(
            $this->string($parameter['name'] ?? ''),
            $this->typeOf($schema),
            ($parameter['required'] ?? false) === true,
            SpecMarkdown::html($description),
            $this->defaultOf($schema),
            $this->enumOf($schema),
        );
    }

    /**
     * The fields of an object schema, in the order it declares them.
     *
     * @param array<string, mixed> $schema
     * @return list<FieldArray>
     */
    private function schemaFields(array $schema): array
    {
        $required = $this->list($schema['required'] ?? []);
        $fields   = [];
        foreach ($this->map($schema['properties'] ?? []) as $name => $property) {
            $property    = $this->map($property);
            $description = $this->string($property['description'] ?? '');
            if ($description === '') {
                $description = $this->string($this->map($this->resolve($property))['description'] ?? '');
            }
            $fields[] = $this->field(
                (string) $name,
                $this->typeOf($property),
                in_array($name, $required, true),
                SpecMarkdown::html($description),
                $this->defaultOf($property),
                $this->enumOf($property),
            );
        }

        return $fields;
    }

    /**
     * @param list<string> $values
     * @return FieldArray
     */
    private function field(string $name, string $type, bool $required, string $descriptionHtml, ?string $default, array $values): array
    {
        return [
            'name'            => $name,
            'type'            => $type,
            'required'        => $required,
            'descriptionHtml' => $descriptionHtml,
            'default'         => $default,
            'values'          => $values,
        ];
    }

    /** A schema's type as a reader says it, such as `array of string` or `integer or null`. */
    private function typeOf(mixed $schema): string
    {
        $schema = $this->map($schema);
        if (is_string($schema['$ref'] ?? null)) {
            $resolved = $this->map($this->resolve($schema));
            $type     = $resolved['type'] ?? null;

            return is_string($type) && $type !== 'object' && $type !== 'array'
                ? $this->typeOf($resolved)
                : substr($schema['$ref'], strrpos($schema['$ref'], '/') + 1);
        }
        if (isset($schema['oneOf'])) {
            return implode(' or ', array_unique(array_map(fn(mixed $s): string => $this->typeOf($s), $this->list($schema['oneOf']))));
        }

        $types = $schema['type'] ?? null;
        $types = is_array($types) ? array_map(fn(mixed $t): string => $this->string($t), $types) : [is_string($types) ? $types : 'any'];
        $words = [];
        foreach ($types as $type) {
            $words[] = $type === 'array' ? 'array of ' . $this->typeOf($schema['items'] ?? []) : $type;
        }

        return implode(' or ', $words);
    }

    private function defaultOf(mixed $schema): ?string
    {
        $schema = $this->map($schema);
        if (!array_key_exists('default', $schema)) {
            return null;
        }

        return is_string($schema['default']) ? $schema['default'] : (string) json_encode($schema['default']);
    }

    /**
     * @return list<string>
     */
    private function enumOf(mixed $schema): array
    {
        $resolved = $this->map($this->resolve($schema));
        $values   = [];
        foreach ($this->list($resolved['enum'] ?? []) as $value) {
            if ($value !== null) {
                $values[] = $this->string($value);
            }
        }

        return $values;
    }

    /**
     * The codes the examples of a response carry, such as `forbidden` and `csrf_failed`.
     *
     * @param array<string, mixed> $content
     * @return list<string>
     */
    private function codes(string $pointer, array $content): array
    {
        $codes = [];
        foreach (array_keys($content) as $type) {
            foreach ($this->examples($pointer . '/content/' . $this->escape((string) $type)) as [, $value]) {
                if ($value instanceof \stdClass && is_string($value->code ?? null)) {
                    $codes[] = $value->code;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * @return list<array{status: int, code: string, descriptionHtml: string}>
     */
    private function errors(): array
    {
        $schema       = $this->map($this->map($this->map($this->spec['components'] ?? [])['schemas'] ?? [])['ErrorCode'] ?? []);
        $descriptions = $this->map($schema['x-enum-descriptions'] ?? []);
        $statuses     = $this->map($schema['x-enum-statuses'] ?? []);
        $errors       = [];
        foreach ($this->list($schema['enum'] ?? []) as $code) {
            $code     = $this->string($code);
            $errors[] = [
                'status'          => is_int($statuses[$code] ?? null) ? $statuses[$code] : 0,
                'code'            => $code,
                'descriptionHtml' => SpecMarkdown::html($this->string($descriptions[$code] ?? '')),
            ];
        }

        return $errors;
    }

    /**
     * Every example of the shared responses, for the Errors page.
     *
     * @return list<array{label: string, summary: string, json: string}>
     */
    private function errorExamples(): array
    {
        $examples = [];
        foreach ($this->map($this->map($this->spec['components'] ?? [])['responses'] ?? []) as $name => $response) {
            foreach (array_keys($this->map($this->map($response)['content'] ?? [])) as $type) {
                $pointer = '/components/responses/' . $this->escape((string) $name) . '/content/' . $this->escape((string) $type);
                foreach ($this->examples($pointer) as [$summary, $value]) {
                    if (!$value instanceof \stdClass) {
                        continue;
                    }
                    $examples[] = [
                        'label'   => $this->string($value->status ?? '') . ' ' . $this->string($value->code ?? ''),
                        'summary' => $summary,
                        'json'    => RequestSamples::json($value),
                    ];
                }
            }
        }

        return $examples;
    }

    /**
     * Every scope a token may hold, with its description and the operations that need it.
     *
     * @param array<string, array{slug: string, title: string, operations: list<OperationArray>}> $groups
     * @return list<array{scope: string, description: string, operations: list<array{summary: string, method: string, url: string}>}>
     */
    private function scopes(array $groups): array
    {
        $schema       = $this->map($this->map($this->map($this->spec['components'] ?? [])['schemas'] ?? [])['Scope'] ?? []);
        $descriptions = $this->map($schema['x-enum-descriptions'] ?? []);
        $scopes       = [];
        foreach ($this->list($schema['enum'] ?? []) as $scope) {
            $scope      = $this->string($scope);
            $operations = [];
            foreach ($groups as $group) {
                foreach ($group['operations'] as $operation) {
                    if ($operation['scope'] === $scope) {
                        $operations[] = [
                            'summary' => $operation['summary'],
                            'method'  => $operation['method'],
                            'url'     => '/api/' . $group['slug'] . '/' . $operation['slug'],
                        ];
                    }
                }
            }
            $scopes[] = ['scope' => $scope, 'description' => $this->string($descriptions[$scope] ?? ''), 'operations' => $operations];
        }

        return $scopes;
    }

    /**
     * The named examples of a media type, as summary and value decoded with objects.
     *
     * @return array<string, array{0: string, 1: mixed}>
     */
    private function examples(string $pointer): array
    {
        $node = $this->rawAt($pointer . '/examples');
        if (!$node instanceof \stdClass) {
            return [];
        }
        $examples = [];
        foreach (get_object_vars($node) as $name => $example) {
            if ($example instanceof \stdClass && property_exists($example, 'value')) {
                $examples[(string) $name] = [$this->string($example->summary ?? ''), $example->value];
            }
        }

        return $examples;
    }

    private function firstExample(string $pointer): mixed
    {
        $examples = $this->examples($pointer);

        return $examples === [] ? null : reset($examples)[1];
    }

    /**
     * @param array<string, mixed> $content
     */
    private function isCollection(array $content): bool
    {
        foreach ($content as $media) {
            $schema = $this->map($this->resolve($this->map($media)['schema'] ?? []));
            if (isset($this->map($schema['properties'] ?? [])['page'])) {
                return true;
            }
        }

        return false;
    }

    private function responsePointer(string $path, string $method, string $status, mixed $response): string
    {
        $ref = $this->map($response)['$ref'] ?? null;

        return is_string($ref)
            ? substr($ref, 1)
            : '/paths/' . $this->escape($path) . '/' . $method . '/responses/' . $status;
    }

    /** The first sentence of a description, without its Markdown, for a page's meta description. */
    private function lede(string $markdown): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', str_replace('`', '', $markdown)));
        if (preg_match('/^(.+?\.)(?:\s|$)/', $text, $m) === 1) {
            return $m[1];
        }

        return $text;
    }

    /** Follows one `$ref` into the description. */
    private function resolve(mixed $node): mixed
    {
        $ref = is_array($node) && is_string($node['$ref'] ?? null) ? $node['$ref'] : null;
        if ($ref === null || !str_starts_with($ref, '#/')) {
            return $node;
        }
        $current = $this->spec;
        foreach (explode('/', substr($ref, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return [];
            }
            $current = $current[$segment];
        }

        return $current;
    }

    private function rawAt(string $pointer): mixed
    {
        $node = $this->raw;
        foreach (array_slice(explode('/', $pointer), 1) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!$node instanceof \stdClass || !property_exists($node, $segment)) {
                return null;
            }
            $node = $node->{$segment};
        }

        return $node;
    }

    private function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    /**
     * @return array<string, mixed>
     */
    private function map(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
