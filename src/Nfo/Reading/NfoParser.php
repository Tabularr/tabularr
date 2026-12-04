<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * Reads an NFO file's bytes in one pass, within {@see NfoLimits}.
 *
 * It takes one root, or several `episodedetails` in a row, and the addresses some tools write
 * after the XML or in place of it. It builds a tree of one kept tag at a time, so a tag the app
 * keeps nothing of costs its bytes alone.
 */
final class NfoParser
{
    /** Addresses read from one file. */
    private const int ADDRESSES = 20;

    private readonly NfoTokenizer $tokenizer;

    private readonly NfoSkippedTags $skipped;

    /** @var list<string> the names of the open tags, outermost first */
    private array $open = [];

    /** @var list<NfoElement> the open tags from the kept one inwards */
    private array $kept = [];

    /** @var list<NfoBlock> */
    private array $blocks = [];

    private ?NfoRoot $root = null;

    private ?NfoBlockReader $block = null;

    private string $outside = '';

    private int $elements = 0;

    private function __construct(string $text)
    {
        $this->tokenizer = new NfoTokenizer($text);
        $this->skipped = new NfoSkippedTags();
    }

    public static function parse(string $bytes): NfoDocument
    {
        if (strlen($bytes) > NfoLimits::FILE_BYTES) {
            return NfoDocument::tooLarge();
        }
        // Text art names no encoding, so it is told by its first character and never decoded.
        if (!str_starts_with($bytes, "\xFF\xFE") && !str_starts_with($bytes, "\xFE\xFF")) {
            $known = self::withoutMarkup($bytes);
            if ($known !== null) {
                return $known;
            }
        }

        $text = NfoDecoder::decode($bytes);
        if ($text instanceof NfoProblem) {
            return NfoDocument::unreadable($text);
        }

        return self::withoutMarkup($text) ?? new self($text)->run();
    }

    /** What a file that holds no tag is, or null for one that may be XML. */
    private static function withoutMarkup(string $bytes): ?NfoDocument
    {
        $body = preg_replace('/^(?:\s|\xEF\xBB\xBF|\x00)++/', '', $bytes) ?? '';

        return match (true) {
            $body === '' => NfoDocument::unreadable(NfoProblem::Empty),
            preg_match('/^<[A-Za-z?!_]/', $body) === 1 => null,
            default => self::addressesAlone($body) ?? NfoDocument::notNfo(),
        };
    }

    private function run(): NfoDocument
    {
        while (($part = $this->tokenizer->next()) !== null) {
            $stopped = match ($part->kind) {
                NfoTokenKind::Text => $this->text($part),
                NfoTokenKind::Open => $this->open($part),
                NfoTokenKind::Close => $this->close($part->value),
            };
            if ($stopped !== null) {
                return $stopped;
            }
        }

        $problem = $this->tokenizer->problem ?? ($this->open === [] ? null : NfoProblem::Unfinished);
        if ($problem !== null) {
            return $this->unreadable($problem);
        }

        return $this->blocks === [] || $this->root === null
            ? NfoDocument::notNfo()
            : NfoDocument::read($this->blocks, self::addressIds($this->outside, $this->root), $this->skipped->counts());
    }

    private function text(NfoToken $part): ?NfoDocument
    {
        if ($this->open === []) {
            $this->outside .= $part->value;

            return null;
        }
        $text = $part->literal ? $part->value : NfoTokenizer::decode($part->value);
        if ($text === null) {
            return $this->unreadable(NfoProblem::Entity);
        }
        if ($this->kept !== []) {
            $this->kept[count($this->kept) - 1]->text .= $text;
        }

        return null;
    }

    private function open(NfoToken $part): ?NfoDocument
    {
        $depth = count($this->open);
        if (++$this->elements > NfoLimits::ELEMENTS) {
            return $this->unreadable(NfoProblem::TooManyElements);
        }
        if ($depth === NfoLimits::DEPTH) {
            return $this->unreadable(NfoProblem::TooDeep);
        }

        $stopped = $depth === 0 ? $this->openRoot($part->value) : null;
        if ($stopped !== null) {
            return $stopped;
        }
        if ($depth > 0) {
            $this->openInside($part, $depth);
        }
        $this->open[] = $part->value;

        return $part->selfClosing ? $this->close($part->value) : null;
    }

    private function openRoot(string $name): ?NfoDocument
    {
        $root = NfoRoot::tryFrom($name);
        if ($root === null || ($this->root !== null && $root !== $this->root)) {
            return NfoDocument::wrongRoot($name);
        }
        if ($this->blocks !== [] && $root !== NfoRoot::Episode) {
            return $this->unreadable(NfoProblem::SeveralBlocks);
        }
        if (count($this->blocks) === NfoLimits::BLOCKS) {
            return $this->unreadable(NfoProblem::TooManyBlocks);
        }
        $this->root = $root;
        $this->block = new NfoBlockReader($root);

        return null;
    }

    private function openInside(NfoToken $part, int $depth): void
    {
        if ($this->kept === [] && ($depth > 1 || $this->root === null || !NfoBlockReader::keeps($part->value, $this->root))) {
            if ($depth === 1) {
                $this->skipped->add($part->value);
            }

            return;
        }

        $element = new NfoElement($part->value, $part->attributes);
        if ($this->kept !== []) {
            $this->kept[count($this->kept) - 1]->children[] = $element;
        }
        $this->kept[] = $element;
    }

    private function close(string $name): ?NfoDocument
    {
        if (array_pop($this->open) !== $name) {
            return $this->unreadable(NfoProblem::Nesting);
        }
        $closed = array_pop($this->kept);
        if ($closed !== null && $this->kept === []) {
            $this->block?->add($closed);
        }
        if ($this->open === [] && $this->block !== null) {
            $this->blocks[] = $this->block->block();
            $this->block = null;
        }

        return null;
    }

    private function unreadable(NfoProblem $problem): NfoDocument
    {
        return NfoDocument::unreadable($problem, $this->tokenizer->line());
    }

    /** The ids of a file of nothing but addresses, or null for any other file. */
    private static function addressesAlone(string $text): ?NfoDocument
    {
        $words = self::words($text);
        if (count($words) > self::ADDRESSES) {
            return null;
        }
        $roots = [];
        foreach ($words as $word) {
            if (preg_match('~^https?://[\x21-\x7E]{1,500}$~iD', $word) !== 1) {
                return null;
            }
            $root = NfoIdCollector::rootOfAddress($word);
            if ($root !== null) {
                $roots[$root->value] = $root;
            }
        }
        // Addresses of a movie and of a show in one file say nothing of which it is.
        if (count($roots) > 1) {
            return null;
        }
        $root = array_first($roots);
        $ids = self::addressIds($text, $root ?? NfoRoot::Movie);

        return $ids->isEmpty() ? null : NfoDocument::addresses($ids, $root);
    }

    private static function addressIds(string $text, NfoRoot $root): NfoIds
    {
        $collector = new NfoIdCollector();
        // An episode's or a season's file does not say whose id an address holds.
        if ($root === NfoRoot::Movie || $root === NfoRoot::Show) {
            foreach (array_slice(self::words($text), 0, self::ADDRESSES) as $word) {
                $collector->addAddress($word, $root);
            }
        }

        return $collector->ids();
    }

    /**
     * The words of a text, and the rest of it in one piece past the most that are read.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $words = preg_split('/(?:\s|\xEF\xBB\xBF)++/', $text, self::ADDRESSES + 1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }
}
