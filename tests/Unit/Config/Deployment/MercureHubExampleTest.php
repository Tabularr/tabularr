<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The hub block in docs/MERCURE_HTMX.md §8 carries the directives `Caddyfile.template` ships.
 *
 * A reader copies that example into a hand-written Caddyfile. An `anonymous` there lets any
 * client that reaches the port subscribe to `/tasks`, which the template omits on purpose.
 */
final class MercureHubExampleTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../../..';

    public function testTheDocumentedHubBlockHasTheTemplatesDirectives(): void
    {
        self::assertSame($this->templateDirectives(), $this->documentedDirectives());
    }

    public function testTheDocumentedHubBlockAllowsNoAnonymousSubscriber(): void
    {
        self::assertNotContains('anonymous', $this->documentedDirectives());
        self::assertNotContains('anonymous', $this->templateDirectives());
    }

    /**
     * The first word of each directive in the template's `mercure` block.
     *
     * @return list<string>
     */
    private function templateDirectives(): array
    {
        $template = (string) file_get_contents(self::REPO_ROOT . '/Caddyfile.template');
        self::assertSame(1, preg_match('/^\tmercure \{\n(.*?)\n\t\}/ms', $template, $block), 'Caddyfile.template has no mercure block.');

        return $this->directives($block[1] ?? '');
    }

    /** @return list<string> */
    private function documentedDirectives(): array
    {
        $document = (string) file_get_contents(self::REPO_ROOT . '/docs/MERCURE_HTMX.md');
        self::assertSame(
            1,
            preg_match('/^## 8\. Caddyfile Mercure Block\n+```caddyfile\nmercure \{\n(.*?)\n\}\n```/ms', $document, $block),
            'docs/MERCURE_HTMX.md section 8 no longer opens with the hub block example.',
        );

        return $this->directives($block[1] ?? '');
    }

    /** @return list<string> */
    private function directives(string $body): array
    {
        $directives = [];
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $directives[] = explode(' ', $line)[0];
        }

        return $directives;
    }
}
