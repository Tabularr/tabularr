<?php

declare(strict_types=1);

namespace Site\View;

use Site\Api\ApiReference;
use Site\Markdown\Highlighter;
use Site\Menu\Menu;
use Site\Menu\MenuGroup;
use Site\Menu\MenuPage;

/**
 * What `api-operation.php` shows: the section menu, one operation of the API description, and
 * its request and response examples in a third column.
 *
 * @phpstan-import-type OperationArray from ApiReference
 * @phpstan-import-type FieldArray from ApiReference
 * @phpstan-import-type ResponseArray from ApiReference
 */
final readonly class ApiOperationView
{
    public ?MenuPage $previous;

    public ?MenuPage $next;

    /**
     * @param OperationArray $operation
     */
    public function __construct(
        public Menu $menu,
        public MenuPage $page,
        public MenuGroup $group,
        public array $operation,
    ) {
        [$this->previous, $this->next] = $menu->neighbors($page);
    }

    public function sectionTitle(): string
    {
        return Menu::SECTIONS[$this->page->section] ?? '';
    }

    /**
     * The groups the menu shows: those with at least one page.
     *
     * @return list<MenuGroup>
     */
    public function groups(): array
    {
        return array_values(array_filter(
            $this->menu->groups($this->page->section),
            static fn(MenuGroup $group): bool => $group->pages !== [],
        ));
    }

    public function curlHtml(): string
    {
        return Highlighter::highlight('shell', $this->operation['curl']);
    }

    public function pythonHtml(): string
    {
        return Highlighter::highlight('python', $this->operation['python']);
    }

    /** The operation's description, rendered from the API description's Markdown. */
    public function descriptionHtml(): string
    {
        return $this->operation['descriptionHtml'];
    }

    /** The request body's description, or nothing for the other field sections. */
    public function sectionHtml(string $section): string
    {
        return $section === 'body' ? $this->operation['body']['descriptionHtml'] : '';
    }

    /**
     * @param FieldArray $field
     */
    public function fieldHtml(array $field): string
    {
        return $field['descriptionHtml'];
    }

    /**
     * @param ResponseArray $response
     */
    public function responseHtml(array $response): string
    {
        return $response['html'];
    }

    public function jsonHtml(string $json): string
    {
        return Highlighter::highlight('json', $json);
    }

    /** The link a response's error code opens: its row on the Errors page. */
    public function errorUrl(string $code): string
    {
        return ApiReference::ERRORS_URL . '#' . $code;
    }
}
