<?php

declare(strict_types=1);

namespace Freedback\Validation;

/**
 * Reads the part of the Turtle language that `ontology/shapes.ttl` uses:
 * prefixes, `a`, `;` and `,`, blank nodes `[…]`, lists `(…)`, plain strings and
 * numbers. Anything else is an error, never silently skipped.
 */
final class Turtle
{
    private const TOKENS = '~\G(?:\s+|\#[^\n]*)*(?:
        (?<iri><[^<>"{}|^`\\\\\s]*>)
      | (?<string>"(?:[^"\\\\\n]|\\\\["\\\\nrt])*")
      | (?<number>[+-]?\d+(?:\.\d+)?(?![\w.]*\w))
      | (?<prefix>@prefix\b)
      | (?<name>[A-Za-z][\w-]*)?:(?<local>[A-Za-z][\w-]*)?
      | (?<a>a)(?=\s)
      | (?<mark>[][();,.])
      | (?<end>\z)
    )~xA';

    /** @var list<array{0:string,1:string}> [kind, text] */
    private array $tokens = [];
    private int $at = 0;
    private int $blanks = 0;
    /** @var array<string,string> */
    private array $prefixes = [];
    private Graph $graph;

    /** @throws ValidatorException */
    public static function parse(string $turtle): Graph
    {
        $parser = new self();
        $parser->graph = new Graph();
        $parser->tokenize($turtle);
        while ($parser->peek() !== 'end') {
            $parser->statement();
        }
        return $parser->graph;
    }

    private function tokenize(string $turtle): void
    {
        $offset = 0;
        do {
            if (preg_match(self::TOKENS, $turtle, $m, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                $line = substr_count($turtle, "\n", 0, $offset) + 1;
                throw new ValidatorException("cannot read the shapes file near line {$line}");
            }
            $offset += \strlen($m[0]);
            $this->tokens[] = match (true) {
                $m['iri'] !== null => ['iri', substr($m['iri'], 1, -1)],
                $m['string'] !== null => ['string', strtr(
                    substr($m['string'], 1, -1),
                    ['\\\\' => '\\', '\\"' => '"', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t"]
                )],
                $m['number'] !== null => ['number', $m['number']],
                $m['prefix'] !== null => ['prefix', ''],
                $m['a'] !== null => ['a', ''],
                $m['mark'] !== null => [$m['mark'], ''],
                $m['end'] !== null => ['end', ''],
                default => ['name', $m['name'] . ':' . $m['local']],
            };
        } while (end($this->tokens)[0] !== 'end');
    }

    private function peek(): string
    {
        return $this->tokens[$this->at][0];
    }

    private function accept(string $kind): bool
    {
        if ($this->peek() !== $kind) {
            return false;
        }
        $this->at++;
        return true;
    }

    private function expect(string $kind): string
    {
        [$actual, $text] = $this->tokens[$this->at];
        if ($actual !== $kind) {
            throw new ValidatorException("cannot read the shapes file: expected '{$kind}', found '{$actual}' {$text}");
        }
        $this->at++;
        return $text;
    }

    private function statement(): void
    {
        if ($this->accept('prefix')) {
            $name = $this->expect('name');
            $this->prefixes[$name] = $this->expect('iri');
        } else {
            $this->properties($this->resource(), '.');
        }
        $this->expect('.');
    }

    /** `predicate object, object; predicate object`, up to (not including) $end. */
    private function properties(string $subject, string $end): void
    {
        while ($this->peek() !== $end) {
            $predicate = $this->accept('a') ? Graph::RDF . 'type' : $this->resource();
            do {
                $this->graph->add($subject, $predicate, $this->object());
            } while ($this->accept(','));
            if (!$this->accept(';')) {
                return;
            }
        }
    }

    private function resource(): string
    {
        if ($this->peek() === 'iri') {
            return $this->expect('iri');
        }
        [$prefix, $local] = explode(':', $this->expect('name'), 2);
        $namespace = $this->prefixes["{$prefix}:"]
            ?? throw new ValidatorException("cannot read the shapes file: unknown prefix '{$prefix}:'");
        return $namespace . $local;
    }

    /** @return string|array{0:string,1:string} */
    private function object(): string|array
    {
        if ($this->accept('[')) {
            $node = '_:b' . $this->blanks++;
            $this->properties($node, ']');
            $this->expect(']');
            return $node;
        }
        if ($this->accept('(')) {
            $members = [];
            while (!$this->accept(')')) {
                $members[] = $this->object();
            }
            $head = Graph::RDF . 'nil';
            foreach (array_reverse($members) as $member) {
                $node = '_:b' . $this->blanks++;
                $this->graph->add($node, Graph::RDF . 'first', $member);
                $this->graph->add($node, Graph::RDF . 'rest', $head);
                $head = $node;
            }
            return $head;
        }
        if ($this->peek() === 'string') {
            return [$this->expect('string'), Graph::XSD . 'string'];
        }
        if ($this->peek() === 'number') {
            $number = $this->expect('number');
            return [$number, Graph::XSD . (str_contains($number, '.') ? 'decimal' : 'integer')];
        }
        return $this->resource();
    }
}
