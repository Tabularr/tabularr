<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use CommentDiff;
use CommentDiffParseError;
use CommentDiffToolError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../tools/comment-diff.php';

/**
 * The guard on the comment sweep's guard.
 *
 * `tools/comment-only-diff.php` is what makes a 1,400-file prose diff reviewable: it says
 * the rewrite changed no code. A guard that answers "comments only" for a changed literal
 * is worse than no guard, because the sweep is then reviewed for prose alone on a promise
 * nothing checked. Half the cases below assert a failure for that reason.
 *
 * Each pair is one before and one after of the same file. The rules they encode are those
 * of docs/CODING_STANDARDS.md "Prose — comments, docblocks and docs", and the lines a
 * comment rewrite must leave alone.
 */
final class CommentOnlyDiffTest extends TestCase
{
    /**
     * The baseline: prose is rewritten, the code is untouched.
     */
    public function testARewrittenCommentIsNoDifference(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Loads the thing.
             *
             * Why this exists: the **whole point** is that a caller used to get null here,
             * which was reported by the nightly run on 2026-04-02 and took a day to find.
             */
            function load(int $id): ?string
            {
                return $id > 0 ? 'x' : null;
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Loads the thing.
             *
             * Returns null for an id that is not positive.
             */
            function load(int $id): ?string
            {
                return $id > 0 ? 'x' : null;
            }
            PHP;

        self::assertSame([], CommentDiff::compare($before, $after));
    }

    /**
     * A file header cut from a narrative to two sentences is the sweep's main move.
     */
    public function testAFileHeaderCutToTwoSentencesIsNoDifference(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * ★ Decodes a JSON **array** from a stream, one element at a time — so that
             * neither the body *nor* the decoded map is ever whole in the heap.
             *
             * Why: measured against production Radarr (37,441 movies) the body was 165.9 MB
             * and the projected map 223.9 MB, a 389.9 MB peak inside a 1024 MB worker. This
             * is the fix for that. NEVER call json_decode() on a bulk response again.
             */
            final class Reader
            {
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Decodes a JSON array from a stream one top-level element at a time.
             *
             * Resident bytes are bounded by one element plus one read chunk, whatever the
             * array's size.
             */
            final class Reader
            {
            }
            PHP;

        self::assertSame([], CommentDiff::compare($before, $after));
    }

    /**
     * The failure the sweep exists to make visible.
     */
    public function testAChangedStringLiteralIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            // Reads the settings row.
            function key(): string
            {
                return 'library.scan.mode';
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Reads the settings row.
             */
            function key(): string
            {
                return 'library.scan_mode';
            }
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertCount(1, $problems);
        self::assertStringContainsString('code changed', $problems[0]);
        self::assertStringContainsString('library.scan_mode', $problems[0]);
    }

    /**
     * A statement that moved changes the token order even when every token survives.
     */
    public function testAMovedStatementIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            function order(): int
            {
                $a = first();
                $b = second();

                return $a + $b;
            }
            PHP;

        $after = <<<'PHP'
            <?php

            function order(): int
            {
                $b = second();
                $a = first();

                return $a + $b;
            }
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertCount(1, $problems);
        self::assertStringContainsString('code changed', $problems[0]);
    }

    /**
     * A deleted statement is a token count difference rather than a mismatch in place.
     */
    public function testADeletedStatementIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            function guard(int $id): int
            {
                assert($id > 0);

                return $id;
            }
            PHP;

        $after = <<<'PHP'
            <?php

            function guard(int $id): int
            {
                return $id;
            }
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertCount(1, $problems);
        self::assertStringContainsString('code changed', $problems[0]);
    }

    /**
     * PHPStan reads the tag lines, so a lost one is a type lost.
     */
    public function testARemovedParamTagIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Merges the rows.
             *
             * @param list<int> $ids the identifiers to merge
             * @return int the number merged
             */
            function merge(array $ids): int
            {
                return count($ids);
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Merges the rows.
             *
             * @return int the number merged
             */
            function merge(array $ids): int
            {
                return count($ids);
            }
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertSame(['doc tag removed: @param list<int> $ids'], $problems);
    }

    /**
     * Shortening the prose after a tag is the sweep's work and must pass.
     */
    public function testAShortenedParamDescriptionIsNoDifference(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Recomputes the canonical columns.
             *
             * @param (callable(int, int): void)|null $onChunk Called after each chunk with
             *        (chunks done, chunks total). A whole-library merge is minutes of
             *        uncounted work at library scale, so a caller that owns a progress
             *        line must be able to say where it is.
             * @return int number of titles whose canonical row changed, which the caller
             *         reports in the task summary
             * @throws \RuntimeException when the connection was lost mid-merge, which the
             *         nightly run hit twice
             */
            function mergeAll(?callable $onChunk): int
            {
                return 0;
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Recomputes the canonical columns.
             *
             * @param (callable(int, int): void)|null $onChunk Called after each chunk with
             *        (chunks done, chunks total).
             * @return int number of titles whose canonical row changed
             * @throws \RuntimeException when the connection is lost mid-merge
             */
            function mergeAll(?callable $onChunk): int
            {
                return 0;
            }
            PHP;

        self::assertSame([], CommentDiff::compare($before, $after));
    }

    /**
     * The type and the variable name are the part of a tag line that is not prose.
     */
    public function testAWidenedParamTypeIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            /** @param int $limit the row cap */
            function take(int $limit): void
            {
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /** @param int|null $limit the row cap */
            function take(int $limit): void
            {
            }
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertContains('doc tag removed: @param int $limit', $problems);
        self::assertContains('doc tag added: @param int|null $limit', $problems);
    }

    /**
     * A variable ending in `Html` on a tag line is what `ViewEchoScanner` accepts a raw
     * echo on, so renaming one silently reopens an escaping hole.
     */
    public function testARenamedVarNameIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            /** @var string $rowHtml the rendered row */
            $rowHtml = render();
            PHP;

        $after = <<<'PHP'
            <?php

            /** @var string $row the rendered row */
            $rowHtml = render();
            PHP;

        $problems = CommentDiff::compare($before, $after);

        self::assertContains('doc tag removed: @var string $rowHtml', $problems);
    }

    /**
     * Markers live in line comments too, where the tag comparison never looks.
     */
    public function testADeletedMarkerCommentIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            function scan(): void
            {
                // @phpstan-ignore-line
                walk();
            }
            PHP;

        $after = <<<'PHP'
            <?php

            function scan(): void
            {
                walk();
            }
            PHP;

        self::assertSame(['marker removed: @phpstan-ignore-line'], CommentDiff::compare($before, $after));
    }

    /**
     * The explanation beside a marker is prose, and the error identifier is not.
     */
    public function testAnIgnoreMarkerKeepsItsIdentifierAndDropsItsExplanation(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * @phpstan-ignore argument.type (the vendor stub is wrong here, as reported
             *      upstream in 2026-03 and still open)
             */
            function call(): void
            {
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * @phpstan-ignore argument.type (the vendor stub types this parameter wrongly)
             */
            function call(): void
            {
            }
            PHP;

        self::assertSame([], CommentDiff::compare($before, $after));

        $narrowed = str_replace('argument.type', 'return.type', $after);
        $problems = CommentDiff::compare($before, $narrowed);

        self::assertContains('doc tag removed: @phpstan-ignore argument.type', $problems);
        self::assertContains('marker removed: @phpstan-ignore argument.type', $problems);
    }

    /**
     * An allow marker sits inside an SQL literal, where the token stream already holds it.
     */
    public function testARemovedAllowMarkerInsideAnSqlLiteralIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            // Reads every id.
            function sql(): string
            {
                return 'SELECT /* bulk-read-allow */ id FROM media_files';
            }
            PHP;

        $after = str_replace('/* bulk-read-allow */ ', '', $before);

        $problems = CommentDiff::compare($before, $after);

        self::assertNotSame([], $problems);
        self::assertStringContainsString('code changed', $problems[0]);
    }

    /**
     * A tag whose text is an identifier rather than prose is compared whole.
     */
    public function testAChangedSeeTargetIsReported(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Does the thing.
             *
             * @see MergeService::mergeAll()
             */
            function thing(): void
            {
            }
            PHP;

        $after = str_replace('mergeAll', 'mergeTitles', $before);

        self::assertSame(
            [
                'doc tag removed: @see MergeService::mergeAll()',
                'doc tag added: @see MergeService::mergeTitles()',
            ],
            CommentDiff::compare($before, $after),
        );
    }

    /**
     * The words after a `@see` target say why to look, and the sweep rewrites them.
     */
    public function testRewordedSeeProseIsNoDifference(): void
    {
        self::assertSame([], self::compareFixture('see-prose', 'after.php'));
    }

    /**
     * The target is what an IDE and a reader follow, so it survives the rewrite.
     */
    public function testAChangedSeeTargetInAFixtureIsReported(): void
    {
        self::assertSame([], self::compareFixture('see-target', 'allowed.php'));

        self::assertSame(
            [
                'doc tag added: @see MetadataMergeService::mergeChunk()',
                'doc tag removed: @see MetadataMergeService::mergeTitles()',
            ],
            self::compareFixture('see-target', 'after.php'),
        );
    }

    /**
     * Nothing resolves the text after `@internal`, so all of it is prose.
     */
    public function testRewordedInternalProseIsNoDifference(): void
    {
        self::assertSame([], self::compareFixture('internal-prose', 'after.php'));
    }

    /**
     * `@internal` marks the thing it sits on, so the line itself must still be there.
     */
    public function testARemovedInternalTagIsReported(): void
    {
        self::assertSame([], self::compareFixture('internal-removed', 'allowed.php'));

        self::assertSame(
            ['doc tag removed: @internal'],
            self::compareFixture('internal-removed', 'after.php'),
        );
    }

    /**
     * The words after an inspection's name say why it is silenced, and the sweep joins them
     * into a sentence like any other prose, but the name is what the IDE reads.
     */
    public function testANoinspectionKeepsItsNameAndDropsItsExplanation(): void
    {
        $before = <<<'PHP'
            <?php

            /** @noinspection PhpMissingParentConstructorInspection deliberate: no database here. */
            function thing(): void
            {
            }
            PHP;

        $joined = str_replace('deliberate: no database here.', 'on purpose, because nothing here opens a database.', $before);
        self::assertSame([], CommentDiff::compare($before, $joined));

        $renamed = str_replace('PhpMissingParentConstructorInspection', 'PhpUnusedParameterInspection', $before);
        self::assertSame(
            [
                'doc tag removed: @noinspection PhpMissingParentConstructorInspection',
                'doc tag added: @noinspection PhpUnusedParameterInspection',
            ],
            CommentDiff::compare($before, $renamed),
        );
    }

    /**
     * A JSDoc `@throws` keeps its type, and the condition after it is prose that the sweep
     * joins to its reason, as a `@returns` description is.
     */
    public function testAJsDocThrowsKeepsItsTypeAndDropsItsDescription(): void
    {
        $before = <<<'JS'
            /**
             * Returns the icon.
             *
             * @param {string} key The icon's key.
             * @returns {string}
             * @throws {Error} If the key is not in the catalog. A typo must not render a blank icon.
             */
            export function icon(key) {
                return key;
            }
            JS;

        $joined = str_replace(
            'If the key is not in the catalog. A typo must not render a blank icon.',
            'When the key is not in the catalog, because a typo must not render a blank icon.',
            $before,
        );
        self::assertSame([], CommentDiff::compareJavaScript($before, $joined));

        $retyped = str_replace('{Error}', '{TypeError}', $before);
        self::assertSame(
            ['JSDoc tag removed: @throws {Error}', 'JSDoc tag added: @throws {TypeError}'],
            CommentDiff::compareJavaScript($before, $retyped),
        );
    }

    /**
     * A JSDoc `@see` keeps its target, as a PHP one does, and the words after it are prose.
     */
    public function testAJsDocSeeKeepsItsTargetAndDropsItsProse(): void
    {
        $before = <<<'JS'
            /**
             * The builder's actions.
             *
             * @see app/actions for the dispatcher and the attribute table.
             */
            export const actions = {};
            JS;

        $joined = str_replace('for the dispatcher and the attribute table.', 'because the dispatcher and its attribute table live there.', $before);
        self::assertSame([], CommentDiff::compareJavaScript($before, $joined));

        $moved = str_replace('app/actions', 'app/dispatch', $before);
        self::assertSame(
            ['JSDoc tag removed: @see app/actions', 'JSDoc tag added: @see app/dispatch'],
            CommentDiff::compareJavaScript($before, $moved),
        );
    }

    /**
     * A `//` comment in a script block is inline HTML to PHP and a comment to the guard.
     */
    public function testARewordedScriptBlockCommentIsNoDifference(): void
    {
        self::assertSame([], self::compareFixture('script-comment', 'after.php'));
    }

    /**
     * The code around the comment is still compared, token by token.
     */
    public function testAChangedStatementInAScriptBlockIsReported(): void
    {
        self::assertSame([], self::compareFixture('script-statement', 'allowed.php'));

        $problems = self::compareFixture('script-statement', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('script block', $problems[0]);
        self::assertStringContainsString("'done'", $problems[0]);
    }

    /**
     * A `//` inside a string literal is content, and the guard must not read it as a
     * comment and stop comparing the rest of the line.
     */
    public function testAChangedStringHoldingSlashesIsReported(): void
    {
        self::assertSame([], self::compareFixture('script-string', 'allowed.php'));

        $problems = self::compareFixture('script-string', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('script block', $problems[0]);
        self::assertStringContainsString('api/v2/status', $problems[0]);
    }

    /**
     * A regular expression holding `/*` is one token, so a rewrite beside it passes and a
     * rewrite inside it does not.
     */
    public function testARegularExpressionHoldingACommentOpenerIsOneToken(): void
    {
        self::assertSame([], self::compareFixture('script-regex', 'allowed.php'));

        $problems = self::compareFixture('script-regex', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('RegularExpressionLiteral', $problems[0]);
    }

    /**
     * A script block holding data is compared byte for byte, and one holding a module is
     * compared by token.
     */
    public function testOnlyAScriptBlockOfJavaScriptIsTokenized(): void
    {
        self::assertSame([], self::compareFixture('script-types', 'allowed.php'));

        $problems = self::compareFixture('script-types', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('inline HTML', $problems[0]);
        self::assertStringContainsString('still-not-a-comment', $problems[0]);
    }

    /**
     * A `/* *​/` comment in a style block is prose the sweep rewrites.
     */
    public function testARewordedStyleBlockCommentIsNoDifference(): void
    {
        self::assertSame([], self::compareFixture('style-comment', 'after.php'));
    }

    /**
     * The declarations around the comment are still compared.
     */
    public function testAChangedDeclarationInAStyleBlockIsReported(): void
    {
        self::assertSame([], self::compareFixture('style-declaration', 'allowed.php'));

        $problems = self::compareFixture('style-declaration', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('style block', $problems[0]);
        self::assertStringContainsString('calc(', $problems[0]);
    }

    /**
     * A `/*` inside a CSS string is content, and the guard must not read it as a comment
     * and stop comparing what follows.
     */
    public function testAChangedStyleStringHoldingACommentOpenerIsReported(): void
    {
        self::assertSame([], self::compareFixture('style-string', 'allowed.php'));

        $problems = self::compareFixture('style-string', 'after.php');

        self::assertCount(1, $problems);
        self::assertStringContainsString('style block', $problems[0]);
        self::assertStringContainsString('still not a comment', $problems[0]);
    }

    /**
     * A `.js` file is compared as its token list, which is the JavaScript variant of the
     * guard.
     */
    public function testAJavaScriptFileIsComparedByToken(): void
    {
        self::assertSame(
            [],
            CommentDiff::compareJavaScript(
                self::readFixture('js-module', 'before.js'),
                self::readFixture('js-module', 'allowed.js'),
            ),
        );

        $problems = CommentDiff::compareJavaScript(
            self::readFixture('js-module', 'before.js'),
            self::readFixture('js-module', 'after.js'),
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('"2"', $problems[0]);
    }

    /**
     * A source with no token list has nothing to compare, and reporting it as unchanged
     * would pass every real difference in it.
     */
    public function testAJavaScriptFileThatDoesNotTokenizeIsAnError(): void
    {
        $this->expectException(CommentDiffToolError::class);

        CommentDiff::compareJavaScript(
            self::readFixture('js-unparsable', 'before.js'),
            self::readFixture('js-unparsable', 'after.js'),
        );
    }

    /**
     * A JSDoc tag lives in a comment, so the token comparison cannot see it at all.
     *
     * TypeScript checks these modules from their tags, so a shortened description is the
     * sweep's and a deleted tag is not. `@returns` names nothing, so the first word after
     * its type is description like the rest of the line.
     */
    public function testAShortenedJsDocDescriptionIsNoDifference(): void
    {
        self::assertSame([], self::compareJsFixture('js-doc-tags', 'allowed.js'));
    }

    /**
     * The parameter loses its type and its name when the line goes, and nothing else in
     * the file moves.
     */
    public function testARemovedJsDocParamIsReported(): void
    {
        $problems = self::compareJsFixture('js-doc-tags', 'param-removed.js');

        self::assertCount(1, $problems);
        self::assertStringContainsString('JSDoc tag removed', $problems[0]);
        self::assertStringContainsString('@param {boolean} [replace=false]', $problems[0]);
    }

    /**
     * `@type` is compared whole, because every word of it names something.
     */
    public function testAChangedJsDocTypeIsReported(): void
    {
        $problems = self::compareJsFixture('js-doc-tags', 'type-changed.js');

        self::assertCount(2, $problems);
        self::assertStringContainsString('@type {Map<number, Row>}', $problems[0]);
        self::assertStringContainsString('@type {Map<string, Row>}', $problems[1]);
    }

    /**
     * A `@typedef` property is compared by its type and its name, which is what lets the
     * sweep reword the description beside it.
     */
    public function testAChangedTypedefPropertyTypeIsReported(): void
    {
        $problems = self::compareJsFixture('js-doc-tags', 'property-type-changed.js');

        self::assertCount(2, $problems);
        self::assertStringContainsString('@property {number} id', $problems[0]);
        self::assertStringContainsString('@property {string} id', $problems[1]);
    }

    /**
     * A machine with no Node cannot say whether a script block's code moved, and the guard
     * has to report that rather than pass the file.
     */
    public function testAnUnrunnableTokenizerIsAnError(): void
    {
        $previous = getenv('COMMENT_DIFF_NODE');
        putenv('COMMENT_DIFF_NODE=comment-diff-node-that-is-not-installed');

        try {
            $this->expectException(CommentDiffToolError::class);

            CommentDiff::compare(
                self::readFixture('script-comment', 'before.php'),
                self::readFixture('script-comment', 'after.php'),
            );
        } finally {
            putenv($previous === false ? 'COMMENT_DIFF_NODE' : 'COMMENT_DIFF_NODE=' . $previous);
        }
    }

    /**
     * A `.css` file is compared the way a `<style>` body is, with its comments stripped.
     */
    public function testAStylesheetCommentIsRewrittenAndADeclarationIsNot(): void
    {
        self::assertSame(
            [],
            CommentDiff::compareStyleSheet(
                self::readFixture('stylesheet', 'before.css'),
                self::readFixture('stylesheet', 'allowed.css'),
            ),
        );

        $problems = CommentDiff::compareStyleSheet(
            self::readFixture('stylesheet', 'before.css'),
            self::readFixture('stylesheet', 'after.css'),
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('stylesheet', $problems[0]);
        self::assertStringContainsString('2px', $problems[0]);
    }

    /**
     * A whole comment line is the sweep's to rewrite, and the code beside it is not.
     */
    public function testAShellCommentIsRewrittenAndACodeLineIsNot(): void
    {
        self::assertSame(
            [],
            CommentDiff::compareLines(
                self::readFixture('shell', 'before.sh'),
                self::readFixture('shell', 'allowed.sh'),
                'sh',
            ),
        );

        $problems = CommentDiff::compareLines(
            self::readFixture('shell', 'before.sh'),
            self::readFixture('shell', 'after.sh'),
            'sh',
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('--delete', $problems[0]);
    }

    /**
     * A trailing comment sits on a line the whole-line rule compares, so it is pinned.
     *
     * The rule is stricter than tokenizing on purpose, and a session that wanted to
     * rewrite one reports it rather than having the guard decide.
     */
    public function testAChangedTrailingCommentIsReported(): void
    {
        $problems = CommentDiff::compareLines(
            self::readFixture('shell', 'before.sh'),
            self::readFixture('shell', 'trailing.sh'),
            'sh',
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('the install directory', $problems[0]);
    }

    /**
     * A shebang opens with the comment marker and is not a comment, so it is compared.
     */
    public function testAChangedShebangIsReported(): void
    {
        $problems = CommentDiff::compareLines(
            self::readFixture('shell', 'before.sh'),
            self::readFixture('shell', 'shebang.sh'),
            'sh',
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('/bin/bash', $problems[0]);
    }

    /**
     * A Rust attribute opens with `#` and declares behavior, so it is compared.
     */
    public function testARustCommentIsRewrittenAndAnAttributeIsNot(): void
    {
        self::assertSame(
            [],
            CommentDiff::compareLines(
                self::readFixture('rust', 'before.rs'),
                self::readFixture('rust', 'allowed.rs'),
                'rs',
            ),
        );

        $problems = CommentDiff::compareLines(
            self::readFixture('rust', 'before.rs'),
            self::readFixture('rust', 'after.rs'),
            'rs',
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('derive(Debug)', $problems[0]);
    }

    /**
     * The lines inside a PowerShell block comment are the sweep's, and the code is not.
     */
    public function testAPowerShellBlockCommentIsRewrittenAndAParameterIsNot(): void
    {
        self::assertSame(
            [],
            CommentDiff::compareLines(
                self::readFixture('powershell', 'before.ps1'),
                self::readFixture('powershell', 'allowed.ps1'),
                'ps1',
            ),
        );

        $problems = CommentDiff::compareLines(
            self::readFixture('powershell', 'before.ps1'),
            self::readFixture('powershell', 'after.ps1'),
            'ps1',
        );

        self::assertCount(1, $problems);
        self::assertStringContainsString('LibraryService', $problems[0]);
    }

    /**
     * A block comment that never closes would swallow the rest of the file, and a
     * comparison that read no code lines would pass every change below it.
     */
    public function testAnUnclosedBlockCommentIsAnError(): void
    {
        $this->expectException(CommentDiffParseError::class);

        CommentDiff::compareLines("<#\n  opened\nWrite-Host 'x'\n", "<#\n  reworded\nWrite-Host 'y'\n", 'ps1');
    }

    /**
     * A language the guard has no comment syntax for cannot be compared, and answering
     * "no difference" for it would pass a whole file kind unseen.
     */
    public function testAnUnknownLanguageIsAnError(): void
    {
        $this->expectException(CommentDiffToolError::class);

        CommentDiff::compareLines("a\n", "b\n", 'cobol');
    }

    /**
     * The path decides the comment syntax, including for a file that has no extension.
     */
    #[DataProvider('pathLanguages')]
    public function testThePathNamesTheCommentSyntax(string $path, ?string $language): void
    {
        self::assertSame($language, CommentDiff::lineLanguage($path), $path);
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function pathLanguages(): array
    {
        return [
            'shell' => ['deploy/package.sh', 'sh'],
            'powershell' => ['deploy/windows/install.ps1', 'ps1'],
            'rust' => ['desktop/src/tray.rs', 'rs'],
            'unit file' => ['deploy/tabularr.service', 'service'],
            'quadlet' => ['deploy/tabularr.container', 'container'],
            'dockerfile' => ['deploy/Dockerfile', 'dockerfile'],
            'yaml' => ['deploy/compose.yaml', 'yaml'],
            'php is not one' => ['src/Demo.php', null],
            'css is not one' => ['web/assets/css/app.css', null],
        ];
    }

    /**
     * A tag line that only moved within its docblock is not a change.
     */
    public function testReorderedTagLinesAreNoDifference(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Does the thing.
             *
             * @param int $a first
             * @param int $b second
             */
            function thing(int $a, int $b): void
            {
            }
            PHP;

        $after = <<<'PHP'
            <?php

            /**
             * Does the thing.
             *
             * @param int $b second
             * @param int $a first
             */
            function thing(int $a, int $b): void
            {
            }
            PHP;

        self::assertSame([], CommentDiff::compare($before, $after));
    }

    /**
     * A whole docblock deleted takes its tags with it.
     */
    public function testADeletedDocblockLosesItsTags(): void
    {
        $before = <<<'PHP'
            <?php

            /**
             * Counts them.
             *
             * @return int the count
             */
            function total(): int
            {
                return 1;
            }
            PHP;

        $after = <<<'PHP'
            <?php

            function total(): int
            {
                return 1;
            }
            PHP;

        self::assertSame(['doc tag removed: @return int'], CommentDiff::compare($before, $after));
    }

    /**
     * A source that does not parse has no token stream, and reporting it as unchanged
     * would pass every real difference in the file.
     */
    public function testAnUnparsableVersionIsAnError(): void
    {
        $this->expectException(CommentDiffParseError::class);

        CommentDiff::compare('<?php function broken(: void {}', '<?php function broken(): void {}');
    }

    /**
     * A type carrying spaces stays one type, so a shape is not read as a description.
     */
    #[DataProvider('typesWithSpaces')]
    public function testATypeWithSpacesSurvivesAsOneType(string $type): void
    {
        $before = sprintf("<?php\n\n/** @param %s \$value the input, at length */\nfunction f(\$value): void\n{\n}\n", $type);
        $after = sprintf("<?php\n\n/** @param %s \$value the input */\nfunction f(\$value): void\n{\n}\n", $type);

        self::assertSame([], CommentDiff::compare($before, $after), $type);

        $changed = str_replace('int', 'string', $before);

        if ($changed !== $before) {
            self::assertNotSame([], CommentDiff::compare($before, $changed), $type);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function typesWithSpaces(): array
    {
        return [
            'array shape' => ['array{a: int, b: string}'],
            'generic' => ['array<int, string>'],
            'closure' => ['(callable(int, int): void)|null'],
            'spaced union' => ['int | null'],
            'plain' => ['int'],
        ];
    }

    /**
     * Compares a fixture case's `before` against one of its other versions.
     *
     * A case that must fail also carries an `allowed` version, so the test says that the
     * edit it targets passes when it lands on the prose instead. A guard that failed
     * everything would satisfy the failing assertion on its own.
     *
     * @return list<string>
     */
    private static function compareFixture(string $case, string $version): array
    {
        return CommentDiff::compare(
            self::readFixture($case, 'before.php'),
            self::readFixture($case, $version),
        );
    }

    /**
     * Compares a JavaScript fixture case's `before` against one of its other versions.
     *
     * @return list<string>
     */
    private static function compareJsFixture(string $case, string $version): array
    {
        return CommentDiff::compareJavaScript(
            self::readFixture($case, 'before.js'),
            self::readFixture($case, $version),
        );
    }

    /**
     * Reads one fixture version with the line endings the comparison sees.
     */
    private static function readFixture(string $case, string $version): string
    {
        $path = __DIR__ . '/../../Fixtures/CommentOnlyDiff/' . $case . '/' . $version;
        $source = file_get_contents($path);

        self::assertIsString($source, $path);

        return str_replace("\r\n", "\n", $source);
    }
}
