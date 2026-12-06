<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A flex or a grid container sets its gap between the things it stacks, but a block sets none, so
 * a callout that stands among the text and the controls of a block touches them unless a rule
 * gives it a margin. base.css gives one to a callout in the blocks every feature shares, a dialog's
 * body and value cell, a card, and a wrapper with no class of its own, and a feature's own block places its callouts in the feature's stylesheet. This test reads every
 * view, finds each callout that has a visible sibling in a block, and fails when no rule spaces it.
 */
final class CalloutsKeepTheirGapTest extends TestCase
{
    private const string MARGIN = '~(?<![\w-])margin(-top|-bottom|-block(-start|-end)?)?:[^;]*(var\(--space-|[1-9])~';

    /**
     * Blocks whose callout stands where a neighbor's own margin already sets it apart, by the view
     * that draws the block: the Title Tags pane's error follows the pane's head, which keeps
     * `--space-7` under it, and nothing follows the error.
     */
    private const array SPACED_BY_A_NEIGHBOR = [
        'partials/settings/tags/pane.php' => 'ttag-pane',
    ];

    private const array VOID = ['br', 'img', 'input', 'hr', 'meta', 'link', 'source', 'wbr', 'col'];

    /** @var list<array{selectors: list<string>, body: string}>|null */
    private static ?array $rules = null;

    public function testEveryCalloutAmongTheTextAndControlsOfABlockKeepsAGapFromThem(): void
    {
        $root = dirname(__DIR__, 4);
        $views = $root . '/src/Web/Views';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $view = str_replace('\\', '/', substr($file->getPathname(), strlen($views) + 1));
            foreach (self::calloutsWithSiblings($source) as [$offset, $parentClasses, $hooks]) {
                if (in_array(self::SPACED_BY_A_NEIGHBOR[$view] ?? '', $parentClasses, true)) {
                    continue;
                }
                if (!self::spaced($parentClasses, $hooks)) {
                    $found[] = $view . ':' . (substr_count($source, "\n", 0, $offset) + 1)
                        . ' in <' . ($parentClasses === [] ? 'a block with no class' : implode(' ', $parentClasses)) . '>';
                }
            }
        }

        self::assertSame([], $found, 'Each of these callouts stands among other things in a block, which sets no gap, so base.css or its feature\'s stylesheet gives it a margin.');
    }

    public function testTheTitleTagsNamePreviewSpacesItsCalloutFromTheTextAndTheButton(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/tags/sync-live.php');
        self::assertStringContainsString("\$html = '<div><p class=\"ttag-sync-hint\">'", $source, 'The Name Preview hint, its callout, and Read Tags Now stand in a wrapper with no class.');
        self::assertTrue(self::spaced([], []), 'A callout in a wrapper with no class keeps a gap from the text and the button beside it.');
    }

    public function testACalloutInAFlushCardStandsInsideTheCardsEdges(): void
    {
        $inset = array_filter(self::rules(), static fn(array $rule): bool => in_array(':where(.card--flush) > :where(.callout)', $rule['selectors'], true)
            && preg_match('~(?<![\w-])margin:\s*var\(--space-\d+\);~', $rule['body']) === 1);

        self::assertNotSame([], $inset, 'A flush card has no padding, so a callout in one, such as the error above Work Folders\' table, takes a margin on every side.');
    }

    /**
     * The callouts in one view's markup that have a visible sibling and stand in a block, each with
     * its offset, the classes of the element it stands in, and the classes the view adds to it.
     *
     * @return list<array{int, list<string>, list<string>}>
     */
    private static function calloutsWithSiblings(string $source): array
    {
        $markup = (string) preg_replace_callback('~<\?(?:php|=)?.*?\?>~s', static function (array $match): string {
            $code = $match[0];
            $length = strlen($code);
            if (preg_match('~Callout::(html|open)\(|->tipHtml\(|LibraryAccessLink::callout\(~', $code) === 1) {
                preg_match_all('~extra:\s*[\'"]([\w -]+)[\'"]~', $code, $extras);
                $tag = '<callout data-extra="' . implode(' ', $extras[1]) . '"' . (str_contains($code, 'Callout::open(') ? '>' : '/>');

                return str_pad($tag, $length);
            }
            if (preg_match('~^<\?php\s+(if\s*\(.*\)\s*:|elseif\s*\(.*\)\s*:|else\s*:|endif\s*;?)\s*\?>$~s', $code, $flow) === 1) {
                return str_pad(match (true) {
                    str_starts_with($flow[1], 'if') => '<pi><pb>',
                    str_starts_with($flow[1], 'endif') => '</pb></pi>',
                    default => '</pb><pb>',
                }, $length);
            }

            return str_contains($code, 'Callout::close(') ? str_pad('</callout>', $length) : str_repeat(' ', $length);
        }, $source);
        $markup = (string) preg_replace_callback('~<(\w+)([^>]*?)\bclass="callout(?=[\s"])([^"]*)"~', static fn(array $m): string => str_pad('<callout data-extra="' . trim($m[3]) . '"' . $m[2], strlen($m[0])), $markup);

        // Each element is a row that names its parent's row, the first row being the view itself.
        $nodes = [['name' => '', 'attributes' => '', 'offset' => -1, 'parent' => -1]];
        $stack = [0];
        preg_match_all('~<(/?)([a-zA-Z][\w-]*)([^>]*?)(/?)>~', $markup, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            $name = strtolower($tag[2][0]);
            if ($tag[1][0] === '/') {
                for ($i = count($stack) - 1; $i > 0; $i--) {
                    if ($nodes[$stack[$i]]['name'] === $name) {
                        array_splice($stack, $i);
                        break;
                    }
                }
                continue;
            }
            $nodes[] = ['name' => $name, 'attributes' => $tag[3][0], 'offset' => $tag[0][1], 'parent' => $stack[count($stack) - 1]];
            if (!in_array($name, self::VOID, true) && $tag[4][0] !== '/') {
                $stack[] = count($nodes) - 1;
            }
        }

        $found = [];
        foreach ($nodes as $id => $node) {
            if ($id === 0 || in_array($node['name'], ['pi', 'pb'], true)) {
                continue;
            }
            $parentClasses = self::classes($node['attributes']);
            foreach (self::members($nodes, $id, null) as $child) {
                if ($nodes[$child]['name'] !== 'callout' || self::laysOut($parentClasses)) {
                    continue;
                }
                $siblings = array_filter(self::members($nodes, $id, $child), static fn(int $other): bool => $other !== $child
                    && preg_match('~type="hidden"|\shidden(?=[\s=>/]|$)~', $nodes[$other]['attributes']) !== 1
                    && !in_array($nodes[$other]['name'], ['template', 'script', 'style'], true));
                if ($siblings !== []) {
                    preg_match('~data-extra="([^"]*)"~', $nodes[$child]['attributes'], $extra);
                    $found[] = [$nodes[$child]['offset'], $parentClasses, array_values(array_filter(explode(' ', $extra[1] ?? '')))];
                }
            }
        }

        return $found;
    }

    /**
     * The elements that stand side by side in a node, through the `if` blocks of its markup. Of an
     * `if` whose branch holds the given element only that branch counts, because the others are
     * drawn in its place, and of any other `if` every branch counts, because any of them can be
     * drawn beside it.
     *
     * @param list<array{name: string, attributes: string, offset: int, parent: int}> $nodes
     *
     * @return list<int>
     */
    private static function members(array $nodes, int $id, ?int $element): array
    {
        $members = [];
        foreach ($nodes as $child => $node) {
            if ($node['parent'] !== $id) {
                continue;
            }
            if ($node['name'] === 'pi') {
                $branches = array_keys(array_filter($nodes, static fn(array $branch): bool => $branch['parent'] === $child));
                $holding = $element === null ? [] : array_filter($branches, static fn(int $branch): bool => in_array($element, self::members($nodes, $branch, null), true));
                foreach ($holding !== [] ? $holding : $branches as $branch) {
                    array_push($members, ...self::members($nodes, $branch, $element));
                }
            } elseif ($node['name'] === 'pb') {
                array_push($members, ...self::members($nodes, $child, $element));
            } else {
                $members[] = $child;
            }
        }

        return $members;
    }

    /**
     * Whether a rule gives a callout a margin: base.css's for the shared blocks and for a wrapper
     * with no class, a rule of the block's own on its callouts, or a rule on a class the view adds.
     *
     * @param list<string> $parentClasses
     * @param list<string> $hooks
     */
    private static function spaced(array $parentClasses, array $hooks): bool
    {
        foreach (self::rules() as $rule) {
            if (preg_match(self::MARGIN, $rule['body']) !== 1) {
                continue;
            }
            foreach ($rule['selectors'] as $selector) {
                $subject = self::subject($selector);
                foreach ($hooks as $hook) {
                    if (preg_match('~\.' . preg_quote($hook, '~') . '(?![\w-])~', $subject) === 1) {
                        return true;
                    }
                }
                if (preg_match('~\.callout(?![\w-])~', $subject) !== 1) {
                    continue;
                }
                $context = substr($selector, 0, (int) strrpos($selector, $subject));
                if ($parentClasses === [] && str_contains($context, 'div:not([class])')) {
                    return true;
                }
                foreach ($parentClasses as $class) {
                    if (preg_match('~\.' . preg_quote($class, '~') . '(?![\w-])~', $context) === 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @param list<string> $classes */
    private static function laysOut(array $classes): bool
    {
        foreach (self::rules() as $rule) {
            if (preg_match('~(?<![\w-])display:\s*(flex|grid|inline-flex|inline-grid|contents)\b~', $rule['body']) !== 1) {
                continue;
            }
            foreach ($rule['selectors'] as $selector) {
                foreach ($classes as $class) {
                    if (preg_match('~\.' . preg_quote($class, '~') . '(?![\w-])~', self::subject($selector)) === 1) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** The last compound of a selector, with the spaces inside its parentheses kept. */
    private static function subject(string $selector): string
    {
        $depth = 0;
        $start = 0;
        $length = strlen($selector);
        for ($i = 0; $i < $length; $i++) {
            $char = $selector[$i];
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($depth === 0 && in_array($char, [' ', '>', '+', '~'], true)) {
                $start = $i + 1;
            }
        }

        return substr($selector, $start);
    }

    /** @return list<string> */
    private static function classes(string $attributes): array
    {
        return preg_match('~\bclass="([^"]*)"~', $attributes, $match) === 1 ? array_values(array_filter(preg_split('~\s+~', $match[1]) ?: [])) : [];
    }

    /** @return list<array{selectors: list<string>, body: string}> */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        $rules = [];
        foreach (glob(dirname(__DIR__, 4) . '/web/assets/css/app/*.css') ?: [] as $sheet) {
            $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($sheet));
            preg_match_all('~([^{}@;]+)\{([^{}]*)\}~', $css, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $selectors = array_map(static fn(string $s): string => trim((string) preg_replace('~\s+~', ' ', $s)), self::splitSelectors($match[1]));
                $rules[] = ['selectors' => $selectors, 'body' => $match[2]];
            }
        }

        return self::$rules = $rules;
    }

    /** @return list<string> */
    private static function splitSelectors(string $list): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($list) as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            if ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;

        return $parts;
    }
}
