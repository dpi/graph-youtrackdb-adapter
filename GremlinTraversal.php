<?php

/*
 * This file is part of dpi/graph-youtrackdb-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\YouTrackDb;

/**
 * A Gremlin traversal, built as bytecode.
 *
 * Each method call adds a step. For example,
 * `GremlinTraversal::g()->V()->has('Node', '_qualifiedId', $id)` is
 * `g.V().has('Node', '_qualifiedId', id)`, and `AnonymousTraversal::out()` is
 * `__.out()`.
 *
 * An argument is any value that GraphBinary writes. The server parses no
 * script, so values are never escaped.
 *
 * @phpstan-type GremlinStep array{0: string, 1: list<mixed>}
 *
 * @method self V(mixed ...$ids)
 * @method self E(mixed ...$ids)
 * @method self addE(string $label)
 * @method self aggregate(string $key)
 * @method self as(string $label)
 * @method self barrier()
 * @method self by(mixed ...$args)
 * @method self call(string $service, array<string, mixed> $params)
 * @method self choose(self $predicate, self $true, self $false)
 * @method self coalesce(self ...$traversals)
 * @method self constant(mixed $value)
 * @method self count(Token ...$scope)
 * @method self dedup(string ...$labels)
 * @method self emit()
 * @method self drop()
 * @method self elementMap(string ...$keys)
 * @method self fold()
 * @method self from(mixed $from)
 * @method self group()
 * @method self has(mixed ...$args)
 * @method self hasLabel(string ...$labels)
 * @method self id()
 * @method self identity()
 * @method self in(string ...$labels)
 * @method self inE(string ...$labels)
 * @method self inV()
 * @method self inject(mixed ...$values)
 * @method self is(mixed $value)
 * @method self limit(int $limit)
 * @method self local(self $traversal)
 * @method self mergeE(mixed $match)
 * @method self mergeV(mixed $match)
 * @method self none()
 * @method self option(mixed $token, mixed $value)
 * @method self order()
 * @method self out(string ...$labels)
 * @method self outE(string ...$labels)
 * @method self outV()
 * @method self project(string ...$keys)
 * @method self property(mixed ...$args)
 * @method self range(int $low, int $high)
 * @method self repeat(self $traversal)
 * @method self select(mixed ...$keys)
 * @method self sideEffect(self $traversal)
 * @method self skip(int $skip)
 * @method self times(Int32 $times)
 * @method self to(mixed $to)
 * @method self unfold()
 * @method self union(self ...$traversals)
 * @method self valueMap(mixed ...$keys)
 * @method self values(string ...$keys)
 * @method self where(mixed ...$args)
 */
final class GremlinTraversal
{
    /**
     * @var list<GremlinStep>
     *   the name and arguments of each step
     */
    private array $steps = [];

    private function __construct()
    {
    }

    /**
     * Starts a traversal from the traversal source, `g`.
     *
     * The first step must be a start step: V(), E(), inject(), mergeV() or
     * call().
     */
    public static function g(): self
    {
        return new self();
    }

    /**
     * Starts an anonymous traversal, `__`, for AnonymousTraversal.
     */
    public static function anonymous(): self
    {
        return new self();
    }

    /**
     * @param list<mixed> $args
     */
    public function __call(string $step, array $args): self
    {
        $this->steps[] = [$step, $args];

        return $this;
    }

    /**
     * @return list<GremlinStep>
     */
    public function steps(): array
    {
        return $this->steps;
    }
}
