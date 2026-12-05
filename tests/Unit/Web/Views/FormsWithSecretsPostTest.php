<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;
use Tests\Support\Web\SecretFormScanner;

/**
 * Every form of the views that holds a password, a key, or a token posts.
 *
 * A form without `method="post"` is sent as a GET when its script does not take the submit, so
 * the browser writes the password into the address of the page, its history, and the request
 * log. Setup's Security step, Settings, Security, and the settings file import each had that
 * shape, and so did a found row of Setup's Connections step. {@see SecretFormScanner} says how a
 * view is read.
 */
#[ReadsFolders('src/Web/Views')]
final class FormsWithSecretsPostTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /** Fix a failure by giving the form `method="post"`, never by renaming the field. */
    public function testEveryFormThatHoldsASecretPosts(): void
    {
        $lines = array_map(
            static fn(array $f): string => $f['file'] . ' [' . $f['field'] . '] ' . $f['form'],
            SecretFormScanner::scan(self::VIEWS_DIR),
        );

        self::assertSame([], $lines, "A form holds a password, a key, or a token and does not post:\n" . implode("\n", $lines));
    }

    /** The scanner reports each sensitive field shape, so a clean scan means something. */
    public function testTheScannerReportsAFormThatDoesNotPost(): void
    {
        $fields = [
            '<input type="password" name="pin">' => 'pin',
            '<input type="text" name="api_key">' => 'api_key',
            '<input type="hidden" name="_csrf" value="x">' => '_csrf',
            '<textarea name="bundle_password"></textarea>' => 'bundle_password',
            '<input type="password" name=" PHP ">' => ' PHP ',
        ];
        foreach ($fields as $field => $name) {
            foreach (['<form class="a">', '<form method="get">', '<form hx-post="/save">'] as $open) {
                self::assertSame(
                    [['form' => $open, 'field' => $name]],
                    SecretFormScanner::scanText($open . '<div>' . $field . '</div></form>'),
                    $open . $field,
                );
            }
            self::assertSame([], SecretFormScanner::scanText('<form class="a" method="post">' . $field . '</form>'));
            self::assertSame([], SecretFormScanner::scanText("<form method='POST' class=\"a\">" . $field . '</form>'));
        }
    }

    /** A form of plain fields, and a password field with no name, which no submit sends, are left alone. */
    public function testTheScannerLeavesFormsWithoutASentSecretAlone(): void
    {
        self::assertSame([], SecretFormScanner::scanText('<form method="get"><input type="search" name="q"><input name="connection_key"></form>'));
        self::assertSame([], SecretFormScanner::scanText('<form><input type="password" id="secret"></form>'));
    }
}
