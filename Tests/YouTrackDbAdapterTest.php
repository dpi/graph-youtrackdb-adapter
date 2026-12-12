<?php

/*
 * This file is part of dpi/graph-youtrackdb-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\YouTrackDb\Tests;

use Dpi\Graph\Adapter;
use Dpi\Graph\Adapter\Bridge\YouTrackDb;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Tests;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs the contract against the YouTrackDB server at YOUTRACKDB_TEST_URL, with a database per namespace.
 */
#[Group('youtrackdb')]
final class YouTrackDbAdapterTest extends Tests\Contract\AbstractGraphAdapterContract
{
    #[\Override]
    protected function createAdapter(): Adapter\GraphAdapterInterface
    {
        return self::adapter();
    }

    #[\Override]
    protected static function unsupportedPropertyNames(): array
    {
        return ['a b', '1a', 'a`b', 'a}) DETACH DELETE n //'];
    }

    public static function adapter(): Adapter\GraphAdapterInterface
    {
        return new YouTrackDb\YouTrackDbAdapterFactory()->create(new Adapter\Factory\Dsn(Tests\Env::require('YOUTRACKDB_TEST_URL')));
    }

    /**
     * Import keeps value types.
     *
     * GraphBinary sends every value with the type: ints as longs, and floats as
     * doubles, including NAN and INF.
     */
    public function testImportValueTypes(): void
    {
        $props = ['i' => 3, 'f' => 12.0, 'tenth' => 0.1, 'big' => \PHP_INT_MAX, 'b' => false, 's' => 'é/"x', 'l' => [1, 2], 'inf' => \INF];
        $this->store->import(Node\Nodes::fromArray(['T1' => $props + ['nan' => \NAN], 'T2' => []]), Tests\Fixture\Edges::of([['T1', 'T2', ['w' => 1.0]]]));

        $path = $this->store->algorithm(Algorithm\FewestHops\FewestHops::class)->find(new Algorithm\FewestHops\FewestHopsQuery(
            from: Id\NodeId::of('T1'),
            to: Id\NodeId::of('T2'),
        ));
        self::assertNotNull($path);
        $stored = array_intersect_key($path->nodes[0]->props->toArray(), $props);
        ksort($props);
        // YouTrackDB keeps no property order.
        ksort($stored);
        self::assertSame($props, $stored);
        self::assertNan($path->nodes[0]->props['nan']);
        self::assertSame(1.0, $path->edges[0]->props['w']);
    }

    /**
     * Requests while a stream is open.
     *
     * nodes() streams. A request made while a stream is open, or after a stream
     * was left part-way, first reads the rest of the stream. The stream then
     * yields the rest from memory.
     */
    public function testRequestDuringStream(): void
    {
        $this->store->import(Node\Nodes::fromArray(array_fill_keys(array_map(static fn (int $i): string => "S{$i}", range(1, 300)), [])), []);
        $all = array_map(strval(...), Node\Nodes::of($this->store->nodes())->ids());

        $seen = [];
        foreach ($this->store->nodes() as $node => $props) {
            $seen[] = (string) $node->id();
            // Makes another request mid-stream.
            self::assertNotNull($this->store->loadNode(Id\NodeId::of('LON')));
        }
        sort($all);
        sort($seen);
        self::assertSame($all, $seen);

        foreach ($this->store->nodes() as $ignored) {
            // Leaves the stream part-way.
            break;
        }
        self::assertCount(count($all), Node\Nodes::of($this->store->nodes())->ids());
    }
}
