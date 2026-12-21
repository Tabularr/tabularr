<?php

declare(strict_types=1);

namespace Tests\Support\Deployment;

use App\Config\AppDataRoot;

/**
 * Fills a data root with a file or a folder of every name in the list of the data root's names,
 * AppDataRoot::NAMES, for the tests of the scripts that delete what Tabularr stored there.
 */
trait FillsDataRoots
{
    /**
     * Writes a file of every name a kind of folder holds and a folder of every folder it holds, and
     * fills those in turn. A kind that is already being filled further up is left empty, so a tree
     * of unpacked files ends.
     *
     * @param list<string> $above the kinds being filled further up
     */
    private function fillKind(string $folder, string $kind, array $above): void
    {
        $rule = AppDataRoot::kind($kind);
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $files = [];
        foreach ($rule['files'] as $pattern) {
            array_push($files, ...self::samples($pattern));
        }
        foreach ($rule['siblings'] as $sibling) {
            foreach (self::samples($sibling) as $ending) {
                $files[] = ($files[0] ?? '') . $ending;
            }
        }
        // A tree of unpacked files names a file and a folder by the same pattern, so the folder keeps the name.
        $folders = [];
        foreach (array_keys($rule['folders']) as $pattern) {
            array_push($folders, ...self::samples($pattern));
        }
        foreach (array_unique($files) as $file) {
            $this->file($folder . '/' . $file . (in_array($file, $folders, true) ? '.file' : ''), "tabularr\n");
        }
        if ($rule['record'] !== '') {
            $this->file($folder . '/' . $rule['record'], '{}');
        }
        if (in_array($kind, $above, true)) {
            return;
        }
        foreach ($rule['folders'] as $pattern => $folderKind) {
            foreach (self::samples($pattern) as $sample) {
                $this->fillKind($folder . '/' . $sample, $folderKind, [...$above, $kind]);
            }
        }
    }

    /**
     * Names a pattern of AppDataRoot::NAMES gives: one that leaves every optional part out and takes
     * the first choice, and one for each further choice that takes every optional part.
     *
     * @return list<string>
     */
    private static function samples(string $pattern): array
    {
        // No group has more choices than the pattern has bars, so this many variants take each choice once.
        $most = substr_count($pattern, '|') + 1;
        $names = [];
        for ($variant = 0; $variant <= $most; $variant++) {
            $names[] = self::sample($pattern, $variant);
        }

        return array_values(array_unique($names));
    }

    /** The name a pattern gives in one variant, see {@see samples()}. */
    private static function sample(string $pattern, int $variant): string
    {
        $values = [
            'number' => '4120', 'number:8' => '20261123', 'number:6' => '101112', 'number:1-12' => '1796275918', 'number:1-3' => '2',
            'hex' => 'ab12', 'name' => '12-abc', 'word' => 'ffmpeg', 'word_' => 'eng', 'numbers' => '2026-11-23', 'any' => 'unpacked',
            'alnum' => 'srt', 'alnumdash' => 'themoviedb', 'alnumdots' => 'a1.b2', 'hexdots' => '6a1b2c.123', 'lower' => 'save',
            'lowerunder' => 'plex_scope', 'lowernum' => 'bin', 'lowernumdots' => 'tar.xz', 'version' => '0.1.0.1234-beta',
            'session' => '0bd38c9486e76d29b9e3eefa076dc35c',
        ];
        $name = '';
        // For each group that is open, whether its text is left out, which of its choices is read, and which one is taken.
        $skip = [];
        $choice = [];
        $take = [];
        $length = strlen($pattern);
        for ($at = 0; $at < $length; $at++) {
            $character = $pattern[$at];
            $skipping = in_array(true, $skip, true);
            if ($character === '\\') {
                $name .= $skipping ? '' : $pattern[++$at];
            } elseif ($character === '{') {
                $close = (int) strpos($pattern, '}', $at);
                $part = substr($pattern, $at + 1, $close - $at - 1);
                $at = $close;
                if (!$skipping) {
                    $name .= $values[$part] ?? (str_starts_with($part, 'hex:') ? str_repeat('a1', intdiv((int) substr($part, 4), 2)) : $part);
                }
            } elseif ($character === '[' || $character === '(') {
                $count = substr_count(self::groupAt($pattern, $at + 1), '|') + 1;
                $take[] = max(0, $variant - 1) % $count;
                $choice[] = 0;
                $skip[] = ($character === '[' && $variant === 0) || end($take) !== 0;
            } elseif ($character === ']' || $character === ')') {
                array_pop($skip);
                array_pop($choice);
                array_pop($take);
            } elseif ($character === '|' && $skip !== []) {
                $top = count($skip) - 1;
                $choice[$top]++;
                $skip[$top] = $choice[$top] !== $take[$top];
            } elseif (!$skipping) {
                $name .= $character;
            }
        }

        return $name;
    }

    /** The text of the group that holds a place in a pattern, without the groups inside it. */
    private static function groupAt(string $pattern, int $at): string
    {
        $depth = 0;
        $start = $at;
        while ($start > 0) {
            $character = $pattern[$start - 1];
            if ($character === ')' || $character === ']') {
                $depth++;
            } elseif ($character === '(' || $character === '[') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
            $start--;
        }
        $text = '';
        $depth = 0;
        for ($i = $start; $i < strlen($pattern); $i++) {
            $character = $pattern[$i];
            if ($character === '(' || $character === '[') {
                $depth++;
            } elseif ($character === ')' || $character === ']') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0) {
                $text .= $character;
            }
        }

        return $text;
    }

    private function file(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }
}
