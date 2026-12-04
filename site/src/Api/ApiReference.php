<?php

declare(strict_types=1);

namespace Site\Api;

use Site\Menu\MenuPage;

/**
 * The API reference as prepared data: one group per tag of the description, each with its
 * operations, the lists the Start here pages show, and the notifications the app sends.
 *
 * @phpstan-type FieldArray array{name: string, type: string, required: bool, descriptionHtml: string, default: ?string, values: list<string>}
 * @phpstan-type ResponseArray array{status: int, ok: bool, html: string, codes: list<string>}
 * @phpstan-type ExampleArray array{label: string, name: string, summary: string, json: string}
 * @phpstan-type OperationArray array{id: string, slug: string, group: string, method: string, path: string, summary: string, descriptionHtml: string, lede: string, scope: string, open: bool, idempotent: bool, success: int, headers: list<FieldArray>, parameters: list<FieldArray>, body: array{mediaType: string, required: bool, descriptionHtml: string, fields: list<FieldArray>}, responses: list<ResponseArray>, examples: list<ExampleArray>, curl: string, python: string}
 * @phpstan-type GroupArray array{slug: string, title: string, operations: list<OperationArray>}
 * @phpstan-type ErrorArray array{status: int, code: string, descriptionHtml: string}
 * @phpstan-type ErrorExampleArray array{label: string, summary: string, json: string}
 * @phpstan-type ScopeArray array{scope: string, description: string, operations: list<array{summary: string, method: string, url: string}>}
 * @phpstan-type WebhookArray array{type: string, slug: string, summary: string, descriptionHtml: string, lede: string, fields: list<FieldArray>, dataFields: list<FieldArray>, examples: list<ExampleArray>}
 * @phpstan-type ReferenceArray array{title: string, descriptionHtml: string, groups: list<GroupArray>, errors: list<ErrorArray>, errorExamples: list<ErrorExampleArray>, scopes: list<ScopeArray>, webhooks: list<WebhookArray>}
 */
final readonly class ApiReference
{
    /** Where the generated groups start in the menu, after every written group. */
    public const int GROUP_ORDER = 1000;

    /** The page that documents every error code, which a response's codes link to. */
    public const string ERRORS_URL = '/api/start-here/errors';

    /**
     * @param ReferenceArray $data
     */
    public function __construct(
        public array $data,
    ) {}

    /**
     * The generated groups as menu groups, each operation a page named by its file `openapi:<id>`.
     *
     * @return list<array{slug: string, title: string, order: int, pages: list<array{slug: string, title: string, description: string, order: int, steps: bool, where: list<string>, file: string, method: string}>}>
     */
    public function menuGroups(): array
    {
        $groups = [];
        foreach ($this->data['groups'] as $index => $group) {
            $pages = [];
            foreach ($group['operations'] as $order => $operation) {
                $pages[] = [
                    'slug'        => $operation['slug'],
                    'title'       => $operation['summary'],
                    'description' => $operation['lede'],
                    'order'       => $order + 1,
                    'steps'       => false,
                    'where'       => [],
                    'file'        => self::file($operation['id']),
                    'method'      => $operation['method'],
                ];
            }
            $groups[] = ['slug' => $group['slug'], 'title' => $group['title'], 'order' => self::GROUP_ORDER + $index, 'pages' => $pages];
        }

        return $groups;
    }

    /** The menu file name an operation's page carries in place of a content file. */
    public static function file(string $operationId): string
    {
        return 'openapi:' . $operationId;
    }

    /**
     * @return OperationArray|null
     */
    public function operation(MenuPage $page): ?array
    {
        foreach ($this->data['groups'] as $group) {
            foreach ($group['operations'] as $operation) {
                if (self::file($operation['id']) === $page->file) {
                    return $operation;
                }
            }
        }

        return null;
    }
}
