<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Nfo\Reading\NfoDecoder;
use App\Nfo\Reading\NfoElement;
use App\Nfo\Reading\NfoLimits;
use App\Nfo\Reading\NfoProblem;
use App\Nfo\Reading\NfoRoot;
use App\Nfo\Reading\NfoTokenizer;
use App\Nfo\Reading\NfoTokenKind;

/**
 * Reads every tag of an NFO file's blocks, those the app keeps nothing of too, so a rewrite can keep a
 * value and a person can see what one would change.
 */
final class NfoFieldReader
{
    /**
     * The fields of each block, or null for a file that cannot be read as one.
     *
     * @return list<array<string, NfoField>>|null By field name.
     */
    public static function blocks(string $bytes): ?array
    {
        $text = NfoDecoder::decode($bytes);
        if ($text instanceof NfoProblem) {
            return null;
        }
        $tokenizer = new NfoTokenizer($text);
        /** @var list<NfoElement> $open */
        $open = [];
        $blocks = [];
        $count = 0;
        while (($token = $tokenizer->next()) !== null) {
            $depth = count($open);
            if ($token->kind === NfoTokenKind::Text) {
                if ($depth > 1) {
                    $open[$depth - 1]->text .= $token->literal ? $token->value : NfoTokenizer::decode($token->value) ?? '';
                }
                continue;
            }
            if ($token->kind === NfoTokenKind::Open) {
                if (++$count > NfoLimits::ELEMENTS || $depth === NfoLimits::DEPTH || ($depth === 0 && NfoRoot::tryFrom($token->value) === null)) {
                    return null;
                }
                $element = new NfoElement($token->value, $token->attributes);
                if ($depth > 0) {
                    $open[$depth - 1]->children[] = $element;
                }
                $open[] = $element;
                if (!$token->selfClosing) {
                    continue;
                }
            }
            $closed = array_pop($open);
            if ($closed === null || ($token->kind === NfoTokenKind::Close && $closed->name !== $token->value)) {
                return null;
            }
            if ($open === []) {
                $blocks[] = self::fields($closed);
            }
        }

        return $tokenizer->problem === null && $open === [] && $blocks !== [] ? $blocks : null;
    }

    /** @return array<string, NfoField> */
    private static function fields(NfoElement $root): array
    {
        $elements = [];
        foreach ($root->children as $child) {
            // Each site's rating is a value of its own.
            foreach ($child->name === 'ratings' ? $child->children : [$child] as $element) {
                if ($element->children !== []) {
                    $element->text = '';
                }
                if ($element->children !== [] || trim($element->text) !== '') {
                    $elements[NfoFieldName::of($element)][] = $element;
                }
            }
        }

        $fields = [];
        foreach ($elements as $name => $list) {
            $fields[(string) $name] = new NfoField((string) $name, $list);
        }

        return $fields;
    }
}
