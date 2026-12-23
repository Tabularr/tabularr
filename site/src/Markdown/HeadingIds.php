<?php

declare(strict_types=1);

namespace Site\Markdown;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Normalizer\SlugNormalizer;
use League\CommonMark\Parser\MarkdownParser;

/**
 * The ids of one page's headings, which their addresses end in, as in `/manual/settings/scanning#safety`.
 *
 * An id comes from the heading's text, and a second heading of the same text takes the next number.
 * A heading that was renamed carries the names it had in `<!-- earlier name: Metadata Enrichment -->`
 * on a line of its own under it, one line for each, so an address with one of them still goes there.
 */
final class HeadingIds
{
    /** The comment that gives a heading an earlier name, as its text or as the id it had. */
    public const string EARLIER_NAME = '~^<!--\s*earlier name:\s*(\S.*?)\s*-->$~';

    private readonly SlugNormalizer $slugs;

    /** @var array<string, true> */
    private array $used = [];

    public function __construct()
    {
        $this->slugs = new SlugNormalizer();
    }

    /** The id of the page's next heading. */
    public function next(string $text): string
    {
        $base = $this->slug($text);
        $id   = $base;
        for ($n = 1; isset($this->used[$id]); $n++) {
            $id = $base . '-' . $n;
        }
        $this->used[$id] = true;

        return $id;
    }

    /** The id an earlier name stands for, or null when another heading or earlier name of the page has it. */
    public function earlier(string $name): ?string
    {
        $id = $this->slug($name);
        if (isset($this->used[$id])) {
            return null;
        }
        $this->used[$id] = true;

        return $id;
    }

    private function slug(string $text): string
    {
        $slug = $this->slugs->normalize($text);

        return $slug === '' ? 'section' : $slug;
    }

    /**
     * The ids of a page's own file, without rendering it: those of its headings, and with them those
     * of their earlier names. No heading holds a `{kind:key}` reference, so the text is all it takes.
     *
     * @return list<string>
     */
    public static function ofFile(string $markdown): array
    {
        $body        = (string) preg_replace('/\A---\n.*?\n---\n/s', '', str_replace("\r\n", "\n", $markdown));
        $environment = new Environment();
        $environment->addExtension(new CommonMarkCoreExtension());
        $ids     = new self();
        $earlier = [];
        $walker  = (new MarkdownParser($environment))->parse($body)->walker();
        while (($event = $walker->next()) !== null) {
            $node = $event->getNode();
            if (!$event->isEntering()) {
                continue;
            }
            if ($node instanceof Heading) {
                $ids->next(trim(StringContainerHelper::getChildText($node)));
            } elseif ($node instanceof HtmlBlock && preg_match(self::EARLIER_NAME, trim($node->getLiteral()), $m) === 1) {
                $earlier[] = $m[1];
            }
        }
        array_map($ids->earlier(...), $earlier);

        return array_map(strval(...), array_keys($ids->used));
    }
}
