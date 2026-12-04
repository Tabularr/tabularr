<?php

declare(strict_types=1);

namespace Site\Markdown\Ports;

use Site\Content\UiNameKind;

/**
 * Renders the page format's own elements in the markup of the reader's copy.
 *
 * Every argument that holds HTML is rendered and escaped already, and a name is plain text.
 *
 * @phpstan-import-type PageListGroup from \Site\Markdown\Node\PageList
 */
interface BlockMarkup
{
    /**
     * A `> [!NOTE]` or `> [!CAUTION]` quote, with `$kind` one of `Callout::KINDS`.
     */
    public function callout(string $kind, string $bodyHtml): string;

    /**
     * A code block, with the language its fence names and the title a `title="…"` gives it.
     */
    public function code(string $language, string $title, string $codeHtml): string;

    /**
     * The list of the pages under a page, with a run of pages for each heading.
     *
     * @param string $summary One plain sentence that counts the pages, or empty.
     * @param list<PageListGroup> $groups Plain text, with no group heading when its title is empty.
     * @param int $level The level of a group's heading: 3 under a `##` heading, and 2 under the page's title.
     */
    public function pageList(string $summary, array $groups, int $level): string;

    /**
     * Tabs showing one of several versions of a step, the first one to start with.
     *
     * @param int $number The block's place on its page, for ids that differ from another block's.
     * @param list<array{slug: string, label: string, bodyHtml: string}> $tabs
     */
    public function tabs(int $number, array $tabs): string;

    /**
     * An explanation that stays closed until the reader clicks its label.
     *
     * @param string $id The anchor the website's search links to, unique on the page.
     */
    public function fold(string $id, string $labelHtml, string $bodyHtml): string;

    /**
     * A code span written in backticks, its text escaped already.
     */
    public function inlineCode(string $codeHtml): string;

    /**
     * A part of a code span that stays on one line, its text escaped already.
     */
    public function inlineCodeKept(string $codeHtml): string;

    /**
     * A table, given its head and body sections with the line breaks around them.
     */
    public function table(string $sectionsHtml): string;

    /**
     * A part of a page that is not a step: the text before the first `##` heading, which has
     * no heading, or a `##` heading and everything up to the next one.
     */
    public function section(?SectionHeading $heading, string $bodyHtml): string;

    /**
     * The numbered steps of a `steps: true` page.
     */
    public function steps(string $itemsHtml): string;

    /**
     * One numbered step, counted from 1: its `##` heading and what follows it.
     */
    public function step(int $number, SectionHeading $heading, string $bodyHtml): string;

    /**
     * A UI name written as `*Run Task*`, drawn as the kind of control it names.
     */
    public function uiName(string $html, UiNameKind $kind, ?string $glyph = null): string;

    /**
     * The warning icon before the caveat it marks, written as `{warning}`.
     */
    public function caveat(): string;

    /**
     * A reference such as `{setting:library_read_only}`, as its name, its address, and the
     * glyph of its icon when the page shows one there, such as `fa-plug`.
     */
    public function reference(string $name, ?string $href, ?string $glyph): string;
}
