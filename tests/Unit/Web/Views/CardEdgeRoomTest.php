<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * A card's padding is thin at the top and the bottom, because each settings row brings its own
 * room, so a callout or a status box that stands first or last in a card would lie on the card's
 * edge. card.css gives a callout and a status box marked `card__status` the room from the card's
 * edge that the card keeps at its sides, and no screen's own stylesheet places one at a card's edge
 * itself, so the one rule places them all. This test reads every view for a status box first in a
 * card that carries no `card__status`, card.css for the rule at both edges, and every stylesheet
 * for a screen's own rule that places a callout or a status box.
 */
final class CardEdgeRoomTest extends TestCase
{
    /** The boxes a script or a response fills, which take no room while they are empty, by their screens' own classes. */
    private const array STATUS_BOXES = ['settings-save-status', 'database-action-status', 'status-measure-status'];

    /** What card.css places at a card's edges: a callout, and a status box that opts in with the card's own class. */
    private const array PLACED = ['callout', 'card__status'];

    /** The room the card keeps at its sides less its own thin padding at the top and the bottom. */
    private const string EDGE_ROOM = 'calc(var(--space-10) - var(--space-1))';

    /** The cards whose padding is not the thin one of a settings card, which place their content themselves. */
    private const array OTHER_PADDINGS = ['card--flush', 'card--sm', 'card--xs', 'card--lg'];

    public function testACalloutOrAStatusBoxFirstOrLastInACardStandsAsFarFromTheEdgeAsFromTheSides(): void
    {
        $missing = [];
        foreach (self::cardEdges() as [$view, $edge, $classes]) {
            $boxes = array_values(array_filter($classes, static fn(string $class): bool => in_array($class, ['callout', ...self::STATUS_BOXES], true) || str_ends_with($class, '-status')));
            if ($boxes !== [] && array_intersect($classes, self::PLACED) === []) {
                $missing[] = $view . ': the ' . $edge . ' child of a card, ' . implode(' ', $boxes);
            }
        }

        self::assertNotSame([], self::cardEdges(), 'The scan finds the first children of the cards.');
        self::assertSame([], $missing, 'Each of these status boxes carries card__status, so card.css gives it the room from the card\'s edge that the card keeps at its sides.');
        self::assertSame(self::PLACED, self::edgeClasses('first-child', 'margin-top'), 'A callout and a status box first in a card take the room.');
        self::assertSame(self::PLACED, self::edgeClasses('last-child', 'margin-bottom'), 'A callout and a status box last in a card take the room.');
    }

    public function testNoScreenPlacesACalloutOrAStatusBoxAtACardsEdgeItself(): void
    {
        $placed = [];
        foreach (glob(dirname(__DIR__, 4) . '/web/assets/css/app/*.css') ?: [] as $sheet) {
            if (in_array(basename($sheet), ['card.css', 'base.css'], true)) {
                continue;
            }
            foreach (self::rulesOf($sheet) as [$selectors, $body]) {
                if (preg_match('~(?<![\w-])(margin|padding)(-top|-bottom|-block(-start|-end)?)?\s*:~', $body) !== 1) {
                    continue;
                }
                foreach ($selectors as $selector) {
                    if (self::placesABoxAtACardsEdge($selector)) {
                        $placed[] = basename($sheet) . ': ' . $selector;
                    }
                }
            }
        }

        self::assertSame([], $placed, 'card.css places a callout or a status box at a card\'s edge, so a screen\'s stylesheet does not place one there itself.');
    }

    /** Whether a screen's selector places a callout or a status box that stands in a card, or a status box anywhere. */
    private static function placesABoxAtACardsEdge(string $selector): bool
    {
        $parts = preg_split('~\s*>\s*|\s+~', trim($selector)) ?: [];
        $subject = (string) end($parts);
        $status = '~\.(' . implode('|', array_map(static fn(string $class): string => preg_quote($class, '~'), self::STATUS_BOXES)) . ')(?![\w-])~';
        if (preg_match($status, $subject) === 1 && !str_contains($subject, ':empty') || str_contains($subject, ':not(:empty)') && preg_match($status, $subject) === 1) {
            return !str_contains($selector, 'settings-action-bar');
        }
        if (preg_match('~\.callout(?![\w-])~', $subject) !== 1 || count($parts) < 2) {
            return false;
        }

        return preg_match('~\.[\w-]*card(?![\w-])|\.card[\w-]*~', $parts[count($parts) - 2]) === 1;
    }

    /**
     * The classes card.css gives the edge room at one edge, read from its rule's `:is()` list.
     *
     * @return list<string>
     */
    private static function edgeClasses(string $position, string $property): array
    {
        $found = [];
        foreach (self::rulesOf(dirname(__DIR__, 4) . '/web/assets/css/app/card.css') as [$selectors, $body]) {
            if (!str_contains($body, $property . ': ' . self::EDGE_ROOM)) {
                continue;
            }
            foreach ($selectors as $selector) {
                if (preg_match('~^\.card:where\(:not\([^)]*\)\) > :is\(([^)]*)\):not\(:empty\):' . $position . '$~', $selector, $match) === 1) {
                    foreach (explode(',', $match[1]) as $class) {
                        $found[] = ltrim(trim($class), '.');
                    }
                }
            }
        }

        return $found;
    }

    /**
     * The first child of each card of the thin padding the views draw, by the view, the edge, and
     * the child's classes. A callout drawn by `Callout::open()` or `Callout::html()` counts
     * as a callout.
     *
     * @return list<array{string, string, list<string>}>
     */
    private static function cardEdges(): array
    {
        $views = dirname(__DIR__, 4) . '/src/Web/Views';
        $edges = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $view = str_replace('\\', '/', substr($file->getPathname(), strlen($views) + 1));
            preg_match_all('~<div class="(card(?: [\w-]+)*)"[^>]*>\s*(.*?)\s*</div>\s*(?:</section>|<\?php endif)~s', $source, $cards, PREG_SET_ORDER);
            foreach ($cards as $card) {
                if (array_intersect(explode(' ', $card[1]), self::OTHER_PADDINGS) !== []) {
                    continue;
                }
                $first = self::classesOfTheFirstElement($card[2]);
                if ($first !== null) {
                    $edges[] = [$view, 'first', $first];
                }
            }
        }

        return $edges;
    }

    /** @return list<string>|null the classes of the first element in `$markup`, with a callout drawn by the presenter as `callout` */
    private static function classesOfTheFirstElement(string $markup): ?array
    {
        if (preg_match('~^<\?=\s*Callout::(open|html)\(~', $markup) === 1) {
            return ['callout'];
        }
        if (preg_match('~^<\w+\b[^>]*?\bclass="([^"]*)"~', $markup, $match) === 1) {
            return array_values(array_filter(explode(' ', $match[1])));
        }

        return null;
    }

    /** @return list<array{list<string>, string}> each rule of a stylesheet, its selectors and its body */
    private static function rulesOf(string $sheet): array
    {
        $css = (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($sheet));
        preg_match_all('~([^{}@;]+)\{([^{}]*)\}~', $css, $matches, PREG_SET_ORDER);
        $rules = [];
        foreach ($matches as $match) {
            $selectors = [];
            $depth = 0;
            $current = '';
            foreach (str_split($match[1]) as $char) {
                $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
                if ($char === ',' && $depth === 0) {
                    $selectors[] = trim((string) preg_replace('~\s+~', ' ', $current));
                    $current = '';
                    continue;
                }
                $current .= $char;
            }
            $selectors[] = trim((string) preg_replace('~\s+~', ' ', $current));
            $rules[] = [$selectors, $match[2]];
        }

        return $rules;
    }
}
