<?php

declare(strict_types=1);

namespace Site\Markdown\Renderer;

use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use Site\Api\ApiReference;
use Site\Markdown\CodeSpan;
use Site\Markdown\Highlighter;
use Site\Markdown\Node\SpecBlock;
use Site\View\Html;

/**
 * Renders a list of the API description where a page places it. Without the description,
 * as in the page check, it renders nothing.
 *
 * @phpstan-import-type FieldArray from ApiReference
 * @phpstan-import-type WebhookArray from ApiReference
 */
final readonly class SpecBlockRenderer implements NodeRendererInterface
{
    public function __construct(
        private ?ApiReference $api,
    ) {}

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        SpecBlock::assertInstanceOf($node);
        assert($node instanceof SpecBlock);

        if ($this->api === null) {
            return '';
        }
        $data = $this->api->data;

        return match ($node->name) {
            'description'    => '<div class="spec-text">' . $data['descriptionHtml'] . '</div>',
            'errors'         => $this->errors($data['errors']),
            'error-examples' => $this->errorExamples($data['errorExamples']),
            'scopes'         => $this->scopes($data['scopes']),
            'envelope'       => $this->fields(self::envelope($data['webhooks'][0]['fields'] ?? [])),
            'notifications'  => $this->notifications($data['webhooks']),
            default          => '',
        };
    }

    /**
     * Each notification type under its own heading, with what `data` holds and its example.
     *
     * @param list<WebhookArray> $webhooks
     */
    private function notifications(array $webhooks): string
    {
        $html = '';
        foreach ($webhooks as $webhook) {
            $html .= '<h3 id="' . Html::e($webhook['slug']) . '">' . Html::e($webhook['summary']) . ' ' . CodeSpan::spanHtml($webhook['type']) . '</h3>'
                . '<div class="spec-text">' . $webhook['descriptionHtml'] . '</div>'
                . $this->fields($webhook['dataFields']);
            foreach ($webhook['examples'] as $example) {
                $html .= '<div class="code"><div class="label"><span>' . Html::e($example['label']) . '</span>'
                    . '<span class="example-title">' . Html::e($example['summary']) . '</span></div>'
                    . '<pre data-lang="json">' . Highlighter::highlight('json', $example['json']) . '</pre></div>';
            }
        }

        return $html;
    }

    /**
     * The envelope's fields as one type reads them, with `data` shown as the object every type
     * narrows rather than the first type's own shape.
     *
     * @param list<FieldArray> $fields
     * @return list<FieldArray>
     */
    private static function envelope(array $fields): array
    {
        return array_map(static fn(array $field): array => $field['name'] === 'data' ? ['type' => 'object'] + $field : $field, $fields);
    }

    /**
     * @param list<FieldArray> $fields
     */
    private function fields(array $fields): string
    {
        $rows = '';
        foreach ($fields as $field) {
            $values = $field['values'] === [] ? '' : '<div class="def">One of ' . implode(', ', array_map(
                static fn(string $value): string => CodeSpan::spanHtml($value),
                $field['values'],
            )) . '</div>';
            $rows .= '<tr><td>' . CodeSpan::spanHtml($field['name']) . '</td><td>' . Html::e($field['type']) . '</td>'
                . '<td>' . $field['descriptionHtml'] . $values . '</td></tr>';
        }

        return '<div class="table-scroll"><table class="spec-table"><thead><tr><th scope="col" class="caps">Field</th><th scope="col" class="caps">Type</th><th scope="col" class="caps">Holds</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>';
    }

    /**
     * @param list<array{status: int, code: string, descriptionHtml: string}> $errors
     */
    private function errors(array $errors): string
    {
        $rows = '';
        foreach ($errors as $error) {
            $rows .= '<tr id="' . Html::e($error['code']) . '"><td>' . CodeSpan::spanHtml((string) $error['status']) . '</td>'
                . '<td>' . CodeSpan::spanHtml($error['code']) . '</td><td>' . $error['descriptionHtml'] . '</td></tr>';
        }

        return '<div class="table-scroll"><table class="spec-table"><thead><tr><th scope="col" class="caps">Status</th><th scope="col" class="caps">Code</th><th scope="col" class="caps">When</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>';
    }

    /**
     * @param list<array{label: string, summary: string, json: string}> $examples
     */
    private function errorExamples(array $examples): string
    {
        $html = '';
        foreach ($examples as $example) {
            $html .= '<div class="code"><div class="label"><span>' . Html::e($example['label']) . '</span>'
                . '<span class="example-title">' . Html::e($example['summary']) . '</span></div>'
                . '<pre data-lang="json">' . Highlighter::highlight('json', $example['json']) . '</pre></div>';
        }

        return $html;
    }

    /**
     * @param list<array{scope: string, description: string, operations: list<array{summary: string, method: string, url: string}>}> $scopes
     */
    private function scopes(array $scopes): string
    {
        $rows = '';
        foreach ($scopes as $scope) {
            $links = [];
            foreach ($scope['operations'] as $operation) {
                $links[] = '<a class="ep" href="' . Html::e($operation['url']) . '"><span class="verb '
                    . Html::e(strtolower($operation['method'])) . '">' . Html::e($operation['method']) . '</span>'
                    . Html::e($operation['summary']) . '</a>';
            }
            $rows .= '<tr id="' . Html::e(str_replace(':', '-', $scope['scope'])) . '"><td>' . CodeSpan::spanHtml($scope['scope']) . '</td>'
                . '<td>' . Html::e($scope['description']) . '</td>'
                . '<td class="ops">' . ($links === [] ? 'The trigger hooks under ' . CodeSpan::spanHtml('/hooks/') : implode('', $links)) . '</td></tr>';
        }

        return '<div class="table-scroll"><table class="spec-table"><thead><tr><th scope="col" class="caps">Scope</th><th scope="col" class="caps">Grants</th><th scope="col" class="caps">Operations</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>';
    }
}
