<?php

declare(strict_types=1);

namespace Freedback\Validation;

/**
 * A small RDF graph. Subjects and predicates are strings: an IRI, or `_:name`
 * for a blank node. An object is such a string, or a literal written as
 * `[value, datatype IRI]`.
 */
final class Graph
{
    public const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    public const XSD = 'http://www.w3.org/2001/XMLSchema#';

    /** @var array<string,array<string,list<string|array{0:string,1:string}>>> */
    private array $triples = [];

    /** @param string|array{0:string,1:string} $object */
    public function add(string $subject, string $predicate, string|array $object): void
    {
        $this->triples[$subject][$predicate][] = $object;
    }

    /** @return list<string|array{0:string,1:string}> */
    public function objects(string $subject, string $predicate): array
    {
        return $this->triples[$subject][$predicate] ?? [];
    }

    /** @return string|array{0:string,1:string}|null */
    public function first(string $subject, string $predicate): string|array|null
    {
        return $this->objects($subject, $predicate)[0] ?? null;
    }

    /** @return list<string> */
    public function predicates(string $subject): array
    {
        return array_keys($this->triples[$subject] ?? []);
    }

    /** @return list<string> sorted, so that reports are in a stable order */
    public function subjectsOfType(string $class): array
    {
        $found = [];
        foreach (array_keys($this->triples) as $subject) {
            if (\in_array($class, $this->objects($subject, self::RDF . 'type'), true)) {
                $found[] = $subject;
            }
        }
        sort($found, SORT_STRING);
        return $found;
    }

    /** @return list<string|array{0:string,1:string}> the members of an RDF list */
    public function list(string $head): array
    {
        $members = [];
        while ($head !== self::RDF . 'nil') {
            $members[] = $this->first($head, self::RDF . 'first');
            $head = $this->first($head, self::RDF . 'rest');
        }
        return $members;
    }
}
