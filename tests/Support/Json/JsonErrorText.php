<?php

declare(strict_types=1);

namespace Tests\Support\Json;

use PHPUnit\Framework\Assert;

/**
 * The text the running PHP gives for the error of a JSON document that does not decode.
 *
 * A test that pins the message Tabularr writes for a broken document reads the error part from
 * here, because PHP words it differently from version to version: PHP 8.5 says "Syntax error",
 * and PHP 8.6 adds where the error is, as in "Syntax error near location 1:3". A test that spells
 * the words out fails on one version or the other, although Tabularr passes on the text PHP gave.
 */
final class JsonErrorText
{
    /**
     * Decodes the document as Tabularr does and returns PHP's text for its error.
     *
     * @param int<1, max> $depth the most levels of nesting the decode allows
     */
    public static function of(string $document, int $depth = 512): string
    {
        json_decode($document, true, $depth);
        Assert::assertNotSame(JSON_ERROR_NONE, json_last_error(), 'The document decodes, so it has no error text.');

        return json_last_error_msg();
    }
}
