<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** Why an NFO file is {@see NfoState::Unreadable}. */
enum NfoProblem: string
{
    case Empty = 'empty';
    case Encoding = 'encoding';
    case Doctype = 'doctype';
    case Entity = 'entity';
    case Markup = 'markup';
    case Nesting = 'nesting';
    case Unfinished = 'unfinished';
    case SeveralBlocks = 'several_blocks';
    case TooDeep = 'too_deep';
    case TooManyElements = 'too_many_elements';
    case TooManyBlocks = 'too_many_blocks';
    case TooManyAttributes = 'too_many_attributes';

    /** The problem as a sentence a person reads. */
    public function sentence(): string
    {
        return match ($this) {
            self::Empty => 'The file is empty.',
            self::Encoding => 'The text is not in the encoding the file declares, or the encoding is not supported.',
            self::Doctype => 'The file holds a document type declaration, which is not read.',
            self::Entity => 'The text names a character that XML forbids.',
            self::Markup => 'A tag is not written as XML writes one.',
            self::Nesting => 'A closing tag does not match the tag it closes.',
            self::Unfinished => 'The file ends before its last tag is closed.',
            self::SeveralBlocks => 'The file holds more than one movie, show, season, album, or artist.',
            self::TooDeep => 'The tags are nested too deeply.',
            self::TooManyElements => 'The file holds too many tags.',
            self::TooManyBlocks => 'The file holds too many episodes.',
            self::TooManyAttributes => 'A tag holds too many attributes.',
        };
    }
}
