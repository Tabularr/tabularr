<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\PathNormalizer;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Finds every form in the server-rendered views that holds a password, a key, or a token and
 * does not post.
 *
 * A form without `method="post"` is sent as a GET when a person submits it and the page's own
 * script does not take the submit, for example because the script has not loaded yet. The
 * browser then writes every named field into the address of the page, so the password lands in
 * the browser's history and in the request log of every proxy and of the server. The script of
 * such a form sends the fields itself, so the form only looks right until the script is missing.
 *
 * A view is read as its text with every `include` or `require` of `__DIR__` and a literal path
 * put in place, because a form often wraps sections that live in other partials, and Settings,
 * Security holds its password fields in such a section. Every other PHP block is replaced by the
 * word `PHP`, so a `?>` inside a tag cannot end the tag early, and a field whose name is printed
 * by PHP still has a name.
 *
 * A field is sensitive when it is a named `type="password"` field, or when its name holds
 * `password`, `secret`, `token`, `api_key`, `apikey`, or `csrf`. The form token is in that list
 * because a token in the address is readable by every page the browser opens next.
 */
final class SecretFormScanner
{
    private const string SENSITIVE_NAME = '~(password|secret|token|api_?key|csrf)~i';

    private const int INCLUDE_DEPTH = 6;

    /**
     * Each form that holds a sensitive field and does not post, as its file, the opening tag
     * with PHP replaced, and the name of the first sensitive field it holds.
     *
     * @return list<array{file: string, form: string, field: string}>
     */
    public static function scan(string $viewsDir): array
    {
        $findings = [];
        $root = PathNormalizer::normalize($viewsDir) . '/';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = $file->getPathname();
            foreach (self::scanText(self::expand($path, 0)) as $finding) {
                $findings[] = ['file' => str_replace($root, '', PathNormalizer::normalize($path))] + $finding;
            }
        }
        sort($findings);

        return $findings;
    }

    /**
     * The forms of one expanded view that hold a sensitive field and do not post.
     *
     * @return list<array{form: string, field: string}>
     */
    public static function scanText(string $html): array
    {
        $findings = [];
        preg_match_all('~<form\b([^>]*)>(.*?)</form\s*>~is', $html, $forms, PREG_SET_ORDER);
        foreach ($forms as $form) {
            if (preg_match('~\bmethod\s*=\s*["\']?post\b~i', $form[1]) === 1) {
                continue;
            }
            $field = self::firstSensitiveField($form[2]);
            if ($field !== null) {
                $findings[] = ['form' => '<form' . preg_replace('~\s+~', ' ', $form[1]) . '>', 'field' => $field];
            }
        }

        return $findings;
    }

    /** The name of the first field of a form's body that a GET would put into the address. */
    private static function firstSensitiveField(string $body): ?string
    {
        preg_match_all('~<(?:input|textarea|select)\b[^>]*>~i', $body, $fields);
        foreach ($fields[0] as $field) {
            if (preg_match('~\bname\s*=\s*["\']([^"\']*)["\']~i', $field, $name) !== 1 || $name[1] === '') {
                continue;
            }
            if (preg_match('~\btype\s*=\s*["\']?password\b~i', $field) === 1 || preg_match(self::SENSITIVE_NAME, $name[1]) === 1) {
                return $name[1];
            }
        }

        return null;
    }

    /**
     * The text of a view with its literal includes put in place and every other PHP block
     * replaced, read through PHP's own tokenizer, so a comment or a string in the code that
     * names a form or a `?>` is never taken for markup.
     */
    private static function expand(string $path, int $depth): string
    {
        $dir = dirname($path);
        $out = '';
        $code = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            $id = is_array($token) ? $token[0] : null;
            if ($id === T_INLINE_HTML) {
                $out .= self::block($code, $dir, $depth) . $token[1];
                $code = '';
                continue;
            }
            if ($id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $code .= is_array($token) ? $token[1] : $token;
            }
        }

        return $out . self::block($code, $dir, $depth);
    }

    /** One block of PHP code as the markup it stands for: its literal includes, or the word PHP. */
    private static function block(string $code, string $dir, int $depth): string
    {
        if ($code === '') {
            return '';
        }
        preg_match_all('~\b(?:include|require)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*\'([^\']+\.php)\'~', $code, $includes);
        $inlined = '';
        foreach ($depth < self::INCLUDE_DEPTH ? $includes[1] : [] as $relative) {
            if (is_file($dir . $relative)) {
                $inlined .= self::expand($dir . $relative, $depth + 1);
            }
        }

        return $inlined === '' ? ' PHP ' : $inlined;
    }
}
