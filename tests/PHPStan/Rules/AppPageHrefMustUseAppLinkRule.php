<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Core\Utils\PathNormalizer;
use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use PhpParser\Node;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Literal page hrefs in Web markup must use AppLink for consistent destinations and reference text.
 * Dynamic hrefs are outside this syntax rule; endpoint URLs and HTML comments are excluded.
 * @implements Rule<FileNode>
 */
final class AppPageHrefMustUseAppLinkRule implements Rule
{
    public const string MESSAGE = 'App page hrefs must use AppLink::html() for inline references or an escaped AppLink::url() for navigation controls.';

    private readonly ?string $root;

    /** @param string|null $root The repository root whose source folder the rule checks, the real one when null. */
    public function __construct(?string $root = null)
    {
        $this->root = $root === null ? null : PathNormalizer::normalize(realpath($root) ?: $root);
    }

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $relative = SourceTree::relativePath($scope->getFile(), $this->root);
        if ($relative === null || !str_starts_with($relative, 'Web/')) {
            return [];
        }
        \assert($node instanceof FileNode);

        $paths = array_map(static fn(AppDestination $page): string => preg_quote($page->value, '~'), AppDestination::cases());
        foreach (SettingsDestination::cases() as $page) {
            $paths[] = preg_quote('/settings' . ($page->value === '' ? '' : '/' . $page->value), '~');
        }
        $errors = [];
        $literals = (new NodeFinder())->find($node->getNodes(), static fn(Node $part): bool => $part instanceof InlineHTML || $part instanceof String_ || $part instanceof InterpolatedStringPart || $part instanceof ArrayItem);
        foreach ($literals as $literal) {
            if ($literal instanceof String_ && str_starts_with($relative, 'Web/Views/')
                && preg_match('~^(' . implode('|', $paths) . ')(?=[?#]|$)~', $literal->value) === 1) {
                $line = $literal->getStartLine();
                $errors[$line] = RuleErrorBuilder::message(self::MESSAGE)->identifier('ui.appPageHref')->line($line)->build();
                continue;
            }
            if ($literal instanceof ArrayItem && $literal->key instanceof String_ && strtolower($literal->key->value) === 'href' && $literal->value instanceof String_) {
                $value = 'href="' . $literal->value->value . '"';
            } elseif ($literal instanceof InlineHTML || $literal instanceof String_ || $literal instanceof InterpolatedStringPart) {
                $value = $literal->value;
            } else {
                continue;
            }
            $markup = preg_replace_callback('~<!--.*?-->~s', static fn(array $match): string => str_repeat("\n", substr_count($match[0], "\n")), $value) ?? $value;
            preg_match_all('~(?<![\w-])href\s*=\s*["\']?(' . implode('|', $paths) . ')(?=[?#"\'\s>]|$)~i', $markup, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [$match, $offset]) {
                $line = $literal->getStartLine() + substr_count(substr($markup, 0, $offset), "\n");
                $errors[$line] = RuleErrorBuilder::message(self::MESSAGE)->identifier('ui.appPageHref')->line($line)->build();
            }
        }

        return array_values($errors);
    }
}
