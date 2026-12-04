<?php

declare(strict_types=1);

namespace App\Library\References;

use App\Core\RowReference;
use App\Core\Utils\VisibleText;

/**
 * The libraries, connections, and rename presets of this installation, by id, config key, and name.
 * It is the one rule for what a file's reference means here.
 *
 * A key decides where the file gives one. A name decides otherwise: the exact one first, then one
 * that differs in letter case alone. A name two rows have names neither. A key and a name that
 * belong to two different rows here name neither.
 *
 * @phpstan-type ReferenceRow array{id: int, key: string, name: string, type: string}
 */
final readonly class ReferenceIndex
{
    /**
     * @param array<string, array<int, ReferenceRow>> $rows by {@see RowReference} value, then by id
     * @param array<string, list<string>> $leftOut the loose names an import left out, by kind
     */
    private function __construct(private array $rows, private array $leftOut = []) {}

    /** @param array<string, list<ReferenceRow>> $rows by {@see RowReference} value */
    public static function of(array $rows): self
    {
        $byId = [];
        foreach ($rows as $kind => $list) {
            foreach ($list as $row) {
                $byId[$kind][$row['id']] = $row;
            }
        }

        return new self($byId);
    }

    /**
     * The index of an import that left out rows of these names, which then name nothing here.
     *
     * @param list<string> $names
     */
    public function withLeftOut(RowReference $kind, array $names): self
    {
        return new self($this->rows, [$kind->value => array_map(self::loose(...), $names)] + $this->leftOut);
    }

    /**
     * The names here of one kind, by row id.
     *
     * @return array<int, string>
     */
    public function names(RowReference $kind): array
    {
        return array_map(static fn(array $row): string => $row['name'], $this->rows[$kind->value] ?? []);
    }

    /** What a page shows for a row id, also for one whose row was removed. */
    public function label(RowReference $kind, int $id): string
    {
        $name = $this->rows[$kind->value][$id]['name'] ?? '';

        return $name !== '' ? $name : $kind->goneLabel();
    }

    /** What a settings file says for a row id. */
    public function describe(RowReference $kind, int $id): PortableReference
    {
        $row = $this->rows[$kind->value][$id] ?? null;
        if ($row === null) {
            return new PortableReference($kind, '', '');
        }
        // A key names one row, so a name two rows have matters only where there is none.
        $shared = $row['key'] === '' && count($this->namedInAnyCase($kind, $row['name'], $row['type'])) > 1;

        return new PortableReference($kind, $row['key'], $row['name'], $row['type'], $shared);
    }

    /** What a file that leaves the installation on its own says for a row id. */
    public function describeByName(RowReference $kind, int $id): PortableReference
    {
        $reference = $this->describe($kind, $id);
        $shared = $reference->name !== '' && count($this->named($kind, $reference->name, $reference->type)) > 1;

        return new PortableReference($kind, '', $reference->name, $reference->type, $reference->isShared || $shared);
    }

    /** The row here that a file's reference names. */
    public function find(PortableReference $reference): ReferenceMatch
    {
        $label = $reference->label();
        if ($reference->kind === RowReference::Record) {
            return ReferenceMatch::none($label . ', which only the installation that wrote the file has');
        }
        if ($reference->isShared) {
            return ReferenceMatch::none($label . ', and two had that name where the file was written');
        }
        if (in_array(self::loose($reference->name), $this->leftOut[$reference->kind->value] ?? [], true)) {
            return ReferenceMatch::none($label . ', which was left out');
        }
        if ($reference->key !== '') {
            return $this->byKey($reference);
        }
        if ($reference->name === '') {
            return ReferenceMatch::none($label);
        }
        $named = $this->named($reference->kind, $reference->name, $reference->type);

        return match (count($named)) {
            0       => ReferenceMatch::none($label . ', which is not here'),
            1       => ReferenceMatch::of($named[0]['id']),
            default => ReferenceMatch::none($label . ', and two here have that name'),
        };
    }

    private function byKey(PortableReference $reference): ReferenceMatch
    {
        $row = array_find($this->rows[$reference->kind->value] ?? [], static fn(array $row): bool => $row['key'] === $reference->key);
        if ($row === null || ($reference->type !== '' && $row['type'] !== $reference->type)) {
            return ReferenceMatch::none($reference->label() . ', which is not here');
        }
        // A renamed row keeps its key. A name that is another row's here says the key was reused.
        $named = $reference->name === '' ? [] : $this->named($reference->kind, $reference->name, $reference->type);
        if ($named !== [] && !in_array($row['id'], array_column($named, 'id'), true)) {
            return ReferenceMatch::none($reference->label() . ', whose ID “' . $reference->key . '” belongs to “' . $row['name'] . '” here');
        }

        return ReferenceMatch::of($row['id']);
    }

    /**
     * The rows with exactly this name, or those that differ in letter case when none has it.
     *
     * @return list<ReferenceRow>
     */
    private function named(RowReference $kind, string $name, string $type): array
    {
        $close = $this->namedInAnyCase($kind, $name, $type);
        $exact = array_values(array_filter($close, static fn(array $row): bool => $row['name'] === $name));

        return $exact === [] ? $close : $exact;
    }

    /** @return list<ReferenceRow> */
    private function namedInAnyCase(RowReference $kind, string $name, string $type): array
    {
        $loose = self::loose($name);

        return array_values(array_filter(
            $this->rows[$kind->value] ?? [],
            static fn(array $row): bool => ($type === '' || $row['type'] === $type) && self::loose($row['name']) === $loose,
        ));
    }

    private static function loose(string $name): string
    {
        return mb_strtolower(trim(VisibleText::clean($name)));
    }
}
