<?php

declare(strict_types=1);

namespace Tests\Unit\Support\ExtensionUse;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ExtensionUse\ExtensionUseScanner;

final class ExtensionUseScannerTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function uses(): iterable
    {
        yield 'a global function call' => ['<?php namespace A; $h = curl_init();', ['curl']];
        yield 'a fully qualified call' => ['<?php namespace A; \\gzopen("f", "r");', ['zlib']];
        yield 'an imported class' => ['<?php namespace A; use DOMDocument; class B {}', ['dom']];
        yield 'a group import' => ['<?php namespace A; use Pdo\\{Sqlite}; class B {}', ['pdo_sqlite']];
        yield 'a fully qualified class' => ['<?php namespace A; $d = new \\DOMDocument();', ['dom']];
        yield 'a class in a script with no namespace' => ['<?php $d = new DOMDocument();', ['dom']];
        yield 'a global constant' => ['<?php namespace A; $x = CURLOPT_URL;', ['curl']];
        yield 'a guarded function' => ["<?php namespace A; if (function_exists('posix_kill')) {}", ['posix']];
        yield 'a named extension' => ["<?php namespace A; if (extension_loaded('ffi')) {}", ['ffi']];
        yield 'a stream wrapper' => ["<?php namespace A; \$f = fopen('compress.zlib://x.gz', 'r');", ['zlib']];
    }

    /** @param list<string> $expected */
    #[DataProvider('uses')]
    public function testScanFindsAUse(string $source, array $expected): void
    {
        self::assertSame($expected, array_keys($this->scanner()->scan($source)));
    }

    /** @return iterable<string, array{string}> */
    public static function nonUses(): iterable
    {
        yield 'a method of the same name' => ['<?php namespace A; $c->curl_init();'];
        yield 'a static method of the same name' => ['<?php namespace A; C::curl_init();'];
        yield 'a declared function' => ['<?php namespace A; function curl_init() {}'];
        yield 'a typed class constant' => ['<?php namespace A; class B { private const int CURLOPT_URL = 2; }'];
        yield 'a namespace-relative class' => ['<?php namespace A; $d = new DOMDocument();'];
        yield 'a named argument' => ['<?php namespace A; f(CURLOPT_URL: 1);'];
        yield 'a comment' => ['<?php namespace A; // curl_init() and new \\DOMDocument()'];
        yield 'a closure use clause' => ['<?php $f = function () use ($x) { return 1; };'];
    }

    #[DataProvider('nonUses')]
    public function testScanIgnoresANonUse(string $source): void
    {
        self::assertSame([], $this->scanner()->scan($source));
    }

    private function scanner(): ExtensionUseScanner
    {
        return new ExtensionUseScanner([
            'curl' => ['name' => 'curl', 'functions' => ['curl_init'], 'classes' => [], 'constants' => ['CURLOPT_URL']],
            'zlib' => ['name' => 'zlib', 'functions' => ['gzopen'], 'classes' => [], 'constants' => []],
            'dom' => ['name' => 'dom', 'functions' => [], 'classes' => ['DOMDocument'], 'constants' => []],
            'pdo_sqlite' => ['name' => 'pdo_sqlite', 'functions' => [], 'classes' => ['Pdo\\Sqlite'], 'constants' => []],
            'posix' => ['name' => 'posix', 'functions' => ['posix_kill'], 'classes' => [], 'constants' => []],
            'ffi' => ['name' => 'FFI', 'functions' => [], 'classes' => ['FFI'], 'constants' => []],
        ]);
    }
}
