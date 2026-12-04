<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Adblock;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Adblock\AdblockRule;
use Tests\Support\Adblock\AdblockRuleSet;

/**
 * Mirrors: tests/Support/Adblock/AdblockRuleSet.php and tests/Support/Adblock/AdblockRule.php
 */
final class AdblockRuleSetTest extends TestCase
{
    private const string URL = 'http://127.0.0.1:7676/assets/js/app/log-view.js?v=1';

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}> */
    public static function matchingCases(): iterable
    {
        yield 'a plain path matches anywhere' => ['/log-view.js', self::URL, 'script', true];
        yield 'a plain path is case-insensitive' => ['/LOG-VIEW.js', self::URL, 'script', true];
        yield 'match-case keeps case' => ['/LOG-VIEW.js$match-case', self::URL, 'script', false];
        yield 'a wildcard spans characters' => ['/assets/*/log-*.js', self::URL, 'script', true];
        yield 'a separator matches a query mark' => ['/log-view.js^', self::URL, 'script', true];
        yield 'a separator does not match a letter' => ['/log-vie^', self::URL, 'script', false];
        yield 'an end anchor needs the end' => ['/log-view.js|', self::URL, 'script', false];
        yield 'a type option limits the type' => ['/log-view.js$image', self::URL, 'script', false];
        yield 'a matching type option applies' => ['/log-view.js$script,1p', self::URL, 'script', true];
        yield 'a negated type is skipped' => ['/log-view.js$~script', self::URL, 'script', false];
        yield 'a regular expression matches' => ['/\/log-v[a-z]+\.js/', self::URL, 'script', true];
        yield 'a regular expression with options' => ['/\/log-v[a-z]+\.js/$script', self::URL, 'stylesheet', false];
        yield 'excluded sites only still apply' => ['/log-view.js$domain=~example.com', self::URL, 'script', true];
    }

    #[DataProvider('matchingCases')]
    public function testMatching(string $line, string $url, string $type, bool $expected): void
    {
        $rule = AdblockRule::parse($line);

        self::assertNotNull($rule, $line . ' must parse');
        self::assertSame($expected, $rule->appliesTo($url, $type));
    }

    /** @return iterable<string, array{0: string}> */
    public static function ignoredLines(): iterable
    {
        yield 'a comment' => ['! /log-view.js'];
        yield 'a cosmetic filter' => ['##.log-pane'];
        yield 'a scriptlet' => ['example.com##+js(nowebrtc)'];
        yield 'a host anchor' => ['||127.0.0.1^'];
        yield 'a start anchor' => ['|http://127.0.0.1/log-view.js'];
        yield 'a third-party rule' => ['/log-view.js$third-party'];
        yield 'a rule for named sites' => ['/log-view.js$domain=example.com'];
        yield 'a parameter removal' => ['/log-view.js$removeparam=v'];
        yield 'an unknown option' => ['/log-view.js$someday'];
    }

    #[DataProvider('ignoredLines')]
    public function testLinesThatCannotBlockAFirstPartyRequestDoNotParse(string $line): void
    {
        self::assertNull(AdblockRule::parse($line));
    }

    public function testAnExceptionLetsTheRequestThrough(): void
    {
        $rules = AdblockRuleSet::fromLines(['/log-view.js', '@@/app/log-view.js']);

        self::assertNull($rules->blockingRule(self::URL, 'script'));
    }

    public function testAnImportantRuleWinsOverAnException(): void
    {
        $rules = AdblockRuleSet::fromLines(['/log-view.js$important', '@@/app/log-view.js']);

        self::assertSame('/log-view.js$important', $rules->blockingRule(self::URL, 'script')?->text);
    }

    public function testABadfilterLineDisablesItsRule(): void
    {
        $rules = AdblockRuleSet::fromLines(['/log-view.js$script', '/log-view.js$script,badfilter']);

        self::assertSame([], $rules->rules());
    }

    public function testUnknownOptionsAreNamedOnlyForNetworkFilters(): void
    {
        self::assertSame(['someday'], AdblockRule::unknownOptions('/log-view.js$script,someday'));
        self::assertSame([], AdblockRule::unknownOptions('example.com##.ad$someday'));
    }
}
