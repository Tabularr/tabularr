<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A table, column, alias or index name, quoted for interpolation into SQL.
 *
 * A value is bound through a placeholder and never quoted into a statement, which is what
 * {@see SqlFragment} is for. An identifier cannot be bound: SQLite has no placeholder for a
 * table or a column name, so the name is interpolated and the only defense is that it is a
 * name and nothing else. This class is that defense, in one place, so a reader of any
 * statement can see which of the two a hole holds.
 *
 * A valid name is a letter or an underscore followed by letters, digits and underscores,
 * with an optional single `schema.` or `alias.` prefix of the same shape. That covers every
 * identifier this schema has and every alias its queries use, and it admits nothing that
 * could close a quote, end a statement or open a comment.
 *
 * A name that does not match is refused, and the refusal is {@see self::REFUSED}, which is a
 * syntactically valid quoted identifier that no schema can hold, because a name with spaces
 * is unreachable without quoting it the same way. The statement then fails at `prepare()`
 * with `no such table: sql identifier refused`, which names its own cause in the log.
 * Refusing in the returned value rather than in a `Result` keeps a caller that is
 * interpolating into a string from having to branch, and a refusal a caller could ignore
 * would be worse than one the database itself rejects.
 *
 * It is an object rather than a bare string so that the quoting travels. A local, a property
 * or a parameter typed `SqlIdentifier` carries the guarantee to wherever the SQL is
 * assembled, and `SqlInterpolationMustBeIdentifierOrFragmentRule` reads the type rather than
 * a comment saying the name was checked somewhere else.
 */
final readonly class SqlIdentifier implements \Stringable
{
    /**
     * The quoted form of a name no schema can hold, returned instead of an invalid one.
     *
     * A quoted identifier is not a string literal in SQLite, so this cannot be read as a
     * value, and the space makes it unmatchable by any real table or column.
     */
    public const string REFUSED = '"sql identifier refused"';

    private const string NAME = '[A-Za-z_][A-Za-z0-9_]*';

    private function __construct(
        /** The double-quoted name, ready to interpolate. */
        public string $quoted,
    ) {}

    /**
     * The name, double-quoted, with a `schema.name` or `alias.column` prefix quoted in its
     * own right so the dot stays a separator rather than becoming part of a name.
     */
    public static function quote(string $name): self
    {
        if (!self::isValid($name)) {
            return new self(self::REFUSED);
        }

        return new self('"' . \implode('"."', \explode('.', $name)) . '"');
    }

    /**
     * Whether the name is one this class will quote, for a caller that has somewhere to
     * report a refusal rather than letting the statement carry it.
     */
    public static function isValid(string $name): bool
    {
        return \preg_match('/^' . self::NAME . '(\.' . self::NAME . ')?$/', $name) === 1;
    }

    public function __toString(): string
    {
        return $this->quoted;
    }
}
