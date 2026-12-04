<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Node\Inline\Text;
use Site\Markdown\Node\AppName;

/**
 * Holds each Settings path in a page's text on one line, such as "Settings → Media Table", so a
 * narrow column never ends a line at "Settings →" and puts the page's name on the next line.
 *
 * A page writes its paths with plain spaces, and this pass, which runs on every page the website
 * and the app's help render, joins "Settings", the arrow, and the page's name with no-break
 * spaces. A later step, such as a section, may start a new line before its own arrow but never
 * after it, and a step longer than `HELD_LENGTH` characters keeps its own spaces, so a name too
 * long for a line wraps inside itself. A page reference such as `{page:Settings.General}` is held
 * the same way, and code spans are not text, so a path in backticks stays as written. The rule is the app's `App\Core\Utils\SettingsPath`, which the website cannot load,
 * and `SiteNavigationPathsTest` holds the two to the same text.
 */
final class NavigationPaths
{
    /** The longest step, in characters, whose words stay on one line. */
    public const int HELD_LENGTH = 24;

    /** The arrow after the first step, which no line ends before or after. */
    private const string FIRST_ARROW = "\u{00A0}→\u{00A0}";

    /** The arrow before each later step, where a line may end before the arrow but not after it. */
    private const string LATER_ARROW = " →\u{00A0}";

    /** A step: words that start with a capital or a digit, with an ampersand between two of them. */
    private const string STEP = "[A-Z0-9][\\w'’.-]*(?: (?:&|[A-Z0-9][\\w'’.-]*))*";

    /** A path that starts at Settings, or at System Settings, with one step or more after it. */
    private const string PATH = '/(?:System )?Settings(?: → ' . self::STEP . ')+/u';

    public function __invoke(DocumentParsedEvent $event): void
    {
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof Text || $node instanceof AppName) {
                $node->setLiteral(self::held($node->getLiteral()));
            }
        }
    }

    /** The text with each Settings path in it held on one line. */
    public static function held(string $text): string
    {
        if (!str_contains($text, 'Settings →')) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::PATH,
            static fn(array $match): string => self::of(...explode(' → ', $match[0])),
            $text,
        );
    }

    /** The path through the steps, held on one line, for a template that names a page itself. */
    public static function of(string $first, string $second, string ...$steps): string
    {
        $path = self::step($first) . self::FIRST_ARROW . self::step($second);
        foreach ($steps as $next) {
            $path .= self::LATER_ARROW . self::step($next);
        }

        return $path;
    }

    private static function step(string $step): string
    {
        return mb_strlen($step) > self::HELD_LENGTH ? $step : str_replace(' ', "\u{00A0}", $step);
    }
}
