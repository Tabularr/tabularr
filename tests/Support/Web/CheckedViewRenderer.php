<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Web\Presenters\ValueTitle;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The view renderer the view tests render through, which fails a test whose view draws a
 * native title outside a clipped value.
 *
 * Help is a `data-tooltip` or a help icon, and a native `title` is only for a value a reader
 * sees clipped, written through `ValueTitle`, which marks the element with `data-title-value`.
 * NativeTitleGuardTest reads the source, and cannot read a title a view builds at render time
 * from a message or a provider's text, so this reads the HTML each render returns. It reads
 * where a title sits and never what it says. An SVG `<title>` is an element, not an attribute,
 * and passes. ViewTestsRenderThroughTheCheckTest holds every test to this class.
 */
final class CheckedViewRenderer extends ViewRenderer
{
    /** Comments and the elements whose body is text, where a `title=` is not an attribute. */
    private const string TEXT_BODIES = '~<!--.*?-->|<(script|style|textarea)\b[^>]*>.*?</\1\s*>~is';

    /** One opening tag with its attributes. */
    private const string OPENING_TAG = '~<[a-zA-Z][\w:-]*(?:\s+[^\s"\'>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*\s*/?>~';

    /** The name of one attribute of an opening tag. */
    private const string ATTRIBUTE_NAME = '~\s([^\s"\'>/=]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?~';

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $html = parent::render($template, $data);
        $found = self::unmarkedTitles($html);
        if ($found !== []) {
            throw new AssertionFailedError(sprintf(
                "%s renders a native title outside a clipped value. Move help to a data-tooltip, and write a clipped value's title through ValueTitle:\n  %s",
                $template,
                implode("\n  ", $found),
            ));
        }

        return $html;
    }

    /**
     * The opening tag of each element in the HTML that carries a title without the value mark.
     *
     * The tags are read one by one rather than parsed into a tree, because a view test renders
     * a fragment as often as a page, and a parser drops a row, a cell, or an option it finds
     * outside its table or its list.
     *
     * @return list<string>
     */
    public static function unmarkedTitles(string $html): array
    {
        if (stripos($html, 'title') === false) {
            return [];
        }
        $html = (string) preg_replace(self::TEXT_BODIES, '', $html);
        preg_match_all(self::OPENING_TAG, $html, $tags);
        $found = [];
        foreach ($tags[0] as $opening) {
            preg_match_all(self::ATTRIBUTE_NAME, $opening, $names);
            $names = array_map(strtolower(...), $names[1]);
            if (in_array('title', $names, true) && !in_array(ValueTitle::MARK, $names, true)) {
                $found[] = $opening;
            }
        }

        return $found;
    }
}
