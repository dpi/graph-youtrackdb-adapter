<?php

/*
 * This file is part of dpi/graph-youtrackdb-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\YouTrackDb;

use Dpi\Graph\Adapter;
use Dpi\Graph\Algorithm;
use Dpi\Graph\Filter;
use Dpi\Graph\Id;
use Dpi\Graph\Node;
use Dpi\Graph\Props;
use Dpi\Graph\Support;
use Dpi\Graph\Traversal;

/**
 * A GraphAdapterInterface backed by YouTrackDB.
 *
 * Queries go to the Gremlin Server of YouTrackDB (GremlinClient). Every query
 * is a Gremlin traversal, sent as bytecode. Searches read the graph two hops
 * per request (explore()), and the default algorithms search in PHP.
 *
 * @phpstan-import-type EdgeRow from Adapter\Query\EdgeQuery
 */
final class YouTrackDbAdapter implements Adapter\GraphAdapterInterface, Adapter\Storage\NodeFactoryAwareInterface, Adapter\Storage\PropsFactoryAwareInterface, Algorithm\Search\Source\SearchSourceInterface
{
    use Adapter\Storage\IdPropertyTrait;
    use Adapter\Storage\NodeFactoryAwareTrait;
    use Adapter\Storage\PropsFactoryAwareTrait;
    use Algorithm\AlgorithmProviderTrait;

    /**
     * The pattern for a namespace.
     *
     * The namespace ends the database name: <database>__<namespace>.
     */
    private const NAMESPACE_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    private const NAMESPACE_RULE = 'up to 64 letters, digits, "_" or "-"';

    /**
     * The pattern for a property name that the server stores and queries.
     *
     * The server refuses a name that does not start with a letter or `_`, or
     * that has a space, `,`, `:`, `;` or `=`. The server stores a name with a
     * backtick, but a has() step on the name breaks the SQL that the server
     * writes for the step.
     */
    private const PROPERTY_PATTERN = '/^[\p{L}_][^ ,:;=`]*$/u';
    private const PROPERTY_RULE = 'a name starts with a letter or "_", and has no space, ",", ":", ";", "=" or backtick';

    /**
     * The most rows per write request.
     *
     * A request contains fewer rows when the rows would exceed REQUEST_BYTES.
     */
    private const IMPORT_CHUNK = 500;

    /**
     * The most bytes of rows per write request.
     *
     * The value is below GremlinClient::MAX_REQUEST_BYTES, to leave room for
     * the traversal.
     */
    private const REQUEST_BYTES = 48_000;

    /**
     * The most node ids per read request, in a has(..., within()).
     */
    private const READ_CHUNK = 1000;

    /**
     * The schema: classes, properties and indexes.
     *
     * `EDGE` is quoted because EDGE is a YQL keyword.
     */
    private const SCHEMA = [
        'CREATE CLASS Node IF NOT EXISTS EXTENDS V',
        'CREATE PROPERTY Node._qualifiedId IF NOT EXISTS STRING',
        'CREATE INDEX Node._qualifiedId IF NOT EXISTS ON Node (_qualifiedId) UNIQUE',
        'CREATE CLASS `EDGE` IF NOT EXISTS EXTENDS E',
        'CREATE CLASS SavedPath IF NOT EXISTS EXTENDS V',
        'CREATE PROPERTY SavedPath.id IF NOT EXISTS STRING',
        'CREATE INDEX SavedPath.id IF NOT EXISTS ON SavedPath (id) UNIQUE',
        'CREATE CLASS STEP IF NOT EXISTS EXTENDS E',
    ];

    /**
     * @param string $database
     *   the database for the default namespace. A namespace uses
     *   <database>__<namespace>.
     * @param string|null $namespace
     *   see withNamespace()
     */
    public function __construct(
        private readonly GremlinClient $client,
        private readonly string $database = 'graph',
        private readonly ?string $namespace = null,
    ) {
        Adapter\Storage\GraphNamespace::check($namespace, self::NAMESPACE_PATTERN, self::NAMESPACE_RULE);
    }

    /**
     * Creates the database when the database is missing, then the schema.
     *
     * The schema commands skip classes, properties and indexes that exist.
     */
    public function ensureSchema(): void
    {
        if (!$this->client->exists($this->name())) {
            $this->client->create($this->name());
        }
        foreach (self::SCHEMA as $command) {
            $this->query(GremlinTraversal::g()->call('command', ['command' => $command, 'args' => new \stdClass()]));
        }
    }

    public function reset(): void
    {
        $this->query(GremlinTraversal::g()->V()->drop());
    }

    /**
     * Gets an adapter for the namespace.
     *
     * Each namespace is a separate database on the server:
     * <database>__<namespace>.
     */
    #[\NoDiscard]
    public function withNamespace(?string $namespace): static
    {
        return new self(
            client: $this->client,
            database: $this->database,
            namespace: $namespace,
        )
            |> $this->keepPropsFactory(...)
            |> $this->keepNodeFactory(...)
            |> $this->keepIdProperty(...);
    }

    public function acceptsNamespace(string $namespace): bool
    {
        return 1 === preg_match(self::NAMESPACE_PATTERN, $namespace);
    }

    /**
     * Lists the namespaces that have a database on the server.
     */
    public function namespaces(): array
    {
        return Adapter\Storage\GraphNamespace::extract($this->client->databases(), '/^' . preg_quote($this->database, '/') . '__(.+)$/', self::NAMESPACE_PATTERN);
    }

    /**
     * Counts the nodes and edges in the namespace database.
     *
     * Both counts are zero when the database does not exist.
     */
    public function counts(): Adapter\GraphCounts
    {
        return Adapter\GraphCounts::lazy(
            fn (): int => $this->client->exists($this->name()) ? max(0, Support\Value::int($this->query(GremlinTraversal::g()->V()->hasLabel('Node')->count())[0] ?? 0)) : 0,
            fn (): int => $this->client->exists($this->name()) ? max(0, Support\Value::int($this->query(GremlinTraversal::g()->E()->hasLabel('EDGE')->count())[0] ?? 0)) : 0,
        );
    }

    public function drop(): void
    {
        if ($this->client->exists($this->name())) {
            $this->client->drop($this->name());
        }
    }

    public function upsertNode(Id\NodeId $nodeId, Props\NodePropsInterface $props): void
    {
        $id = $this->storageIds()->qualified($nodeId);
        $this->mergeNodes([$id => $props->toArray()]);
    }

    public function loadNode(Id\NodeId $nodeId): ?Node\NodeWithProps
    {
        $id = $this->storageIds()->qualified($nodeId);
        foreach ($this->nodeMaps([$id]) as $map) {
            return $this->nodeOfMap($map);
        }

        return null;
    }

    /**
     * Streams the nodes for the ids (one chunk at a time), or every node.
     *
     * Tests and paging run in PHP (NodeQuery::select()), and edge tests use
     * edges(). The server does not sort strings by bytes, so ordered results
     * are read whole and sorted in PHP. An ordered page of every node reads
     * only the ids first, then the nodes on the page.
     */
    public function nodes(?Filter\Criteria\NodeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\NodeQuery::of($criteria, $this->storageIds());
        self::assertTestNames($query->tests->conditions, $query->tests->text, ...array_map(static fn (Filter\EdgeExists $test): array => $test->conditions, $query->edges));
        if ([] === $query->ids) {
            return;
        }

        $paged = $query->pagedInStorage();
        if (null === $query->ids && $paged && $query->ordered()) {
            $ids = array_map(Support\Value::string(...), $this->query(GremlinTraversal::g()->V()->hasLabel('Node')->values(Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY)));
            usort($ids, strcmp(...));
            $rows = self::rows($this->nodeMaps(array_slice($ids, $query->offset ?? 0, $query->limit)));
        } elseif (null === $query->ids) {
            $all = self::narrowed(GremlinTraversal::g()->V()->hasLabel('Node'), $query->tests->conditions);
            if ($paged && !$query->ordered() && null !== $query->limit) {
                $all->limit($query->limit);
            } else {
                $paged = false;
            }
            $rows = self::rows($this->nodeMapsOf($all));
        } else {
            $paged = false;
            $rows = self::rows($this->nodeMaps($query->ids));
        }
        if ($query->ordered()) {
            $rows = iterator_to_array($rows);
            // A qualified id contains a colon, so PHP never turns the key into
            // an int.
            uksort($rows, strcmp(...));
        }

        foreach ($query->select($rows, $paged, $this->edges(...)) as $id => $props) {
            $node = $this->nodeOf($id, $props, $query->class);

            yield $node->node => $node->props;
        }
    }

    /**
     * Drops the node in one request, unless a saved path goes through the node.
     */
    public function deleteNode(Id\NodeId $nodeId): bool
    {
        $id = $this->storageIds()->qualified($nodeId);
        // Dropping the node would drop the STEP edges of a saved path through
        // the node, which would leave a shorter path.
        $result = $this->query(GremlinTraversal::g()->V()->has('Node', Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY, $id)->choose(
            AnonymousTraversal::in('STEP'),
            AnonymousTraversal::in('STEP')->limit(1)->values('id'),
            AnonymousTraversal::sideEffect(AnonymousTraversal::drop())->constant(''),
        ));
        if ('' !== ($result[0] ?? '')) {
            throw new \InvalidArgumentException("Node '{$nodeId}' is on saved path '" . Support\Value::string($result[0]) . "'");
        }

        return [] !== $result;
    }

    /**
     * Finds or creates the edge from $fromId to $toId in one request.
     *
     * The edge properties are set in the same request.
     */
    public function connect(Id\NodeId $fromId, Id\NodeId $toId, Props\EdgePropsInterface $props): void
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);
        $q = Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY;
        self::assertPropertyNames(array_keys($props->toArray()));
        $edge = GremlinTraversal::g()->V()->has('Node', $q, $from)->as('from')->V()->has('Node', $q, $to)
            ->coalesce(AnonymousTraversal::inE('EDGE')->where(AnonymousTraversal::outV()->as('from')), AnonymousTraversal::addE('EDGE')->from('from'));
        foreach ($props->toArray() as $key => $value) {
            $edge->property($key, $value);
        }
        if (0 === Support\Value::int($this->query($edge->count())[0] ?? 0)) {
            throw new \InvalidArgumentException("Unknown node: {$fromId} or {$toId}");
        }
    }

    /**
     * Streams the edges that match the criteria, one chunk of nodes at a time.
     *
     * The edges are read from the start nodes of the edge ids, from the start
     * nodes, into the end nodes, or from every node. Tests and paging run in
     * PHP (EdgeQuery::select()). The server applies a plain limit on unordered
     * edges. Ordered edges are read whole and sorted in PHP.
     */
    public function edges(?Filter\Criteria\EdgeCriteriaInterface $criteria = null): iterable
    {
        $query = Adapter\Query\EdgeQuery::of($criteria, $this->storageIds(), $this->propsFactory());
        self::assertTestNames($query->tests->conditions, $query->tests->text);
        if ($query->none()) {
            return;
        }

        $paged = $query->pagedInStorage() && !$query->ordered();
        $tests = $query->tests->conditions;
        $rows = match (true) {
            null !== $query->ids => $this->edgeRows(array_values(array_unique(array_column($query->ids, 0))), tests: $tests),
            null !== $query->from => $this->edgeRows($query->from, tests: $tests),
            null !== $query->to => $this->edgeRows($query->to, Traversal\Direction::In, tests: $tests),
            $paged && null !== $query->limit => $this->someEdgeRows($query->limit),
            default => $this->edgeRows(null, tests: $tests),
        };
        if ($query->ordered()) {
            $rows = $query->sort(iterator_to_array($rows, false));
        }

        yield from $query->select($rows, $paged);
    }

    public function disconnect(Id\NodeId $fromId, Id\NodeId $toId): bool
    {
        [$from, $to] = $this->storageIds()->qualifiedList($fromId, $toId);

        return self::dropped($this->query(
            GremlinTraversal::g()->V()->has('Node', Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY, $from)->outE('EDGE')->where(AnonymousTraversal::inV()->has(Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY, $to))
                ->fold()->sideEffect(AnonymousTraversal::unfold()->drop())->count(Token::local()),
        ));
    }

    /**
     * Merges the SavedPath vertex, drops the old STEP edges, then adds a STEP
     * edge to each node.
     */
    public function savePath(Id\PathId $pathId, array $nodeIds, Props\Props $props): void
    {
        self::assertPropertyNames(array_keys($props->toArray()));
        $ids = $this->storageIds()->qualifiedList(...$nodeIds);
        $records = $this->recordIds(array_values(array_unique($ids)));
        if (count($records) !== count(array_unique($ids))) {
            throw new \InvalidArgumentException('Unknown node in path');
        }

        $this->query(
            GremlinTraversal::g()->mergeV(MergeMatch::node('SavedPath', ['id' => $pathId->value]))
                ->option(Token::onCreate(), MergeMatch::node('SavedPath', ['id' => $pathId->value, ...$props->toArray()]))
                ->option(Token::onMatch(), (object) $props->toArray())
                ->sideEffect(AnonymousTraversal::outE('STEP')->drop())
                ->count(),
        );
        // A vertex created in a request has a temporary id until the request
        // commits, so the id is read in a separate request.
        $path = $this->query(GremlinTraversal::g()->V()->has('SavedPath', 'id', $pathId->value)->id())[0] ?? null;
        if (!$path instanceof RecordId) {
            throw new \UnexpectedValueException("Saved path '{$pathId}' was not stored");
        }

        $steps = [];
        foreach ($ids as $seq => $id) {
            $steps[] = ['match' => MergeMatch::edge('STEP', $path, $records[$id], ['seq' => $seq])];
        }
        foreach ($this->chunks($steps) as $chunk) {
            $this->query(GremlinTraversal::g()->inject(...$chunk)->mergeE(AnonymousTraversal::select('match'))->count());
        }
    }

    public function loadPath(Id\PathId $pathId): ?Traversal\SavedPath
    {
        $rows = $this->query(
            GremlinTraversal::g()->V()->has('SavedPath', 'id', $pathId->value)
                ->project('path', 'steps')
                ->by(AnonymousTraversal::elementMap())
                ->by(AnonymousTraversal::outE('STEP')->project('seq', 'node')->by('seq')->by(AnonymousTraversal::inV()->elementMap())->fold()),
        );
        if ([] === $rows) {
            return null;
        }

        $row = Support\Value::map($rows[0]);
        $steps = Support\Value::maps($row['steps'] ?? null);
        usort($steps, static fn (array $a, array $b): int => Support\Value::int($a['seq'] ?? null) <=> Support\Value::int($b['seq'] ?? null));
        $nodes = array_map(static fn (array $step): array => self::props(Support\Value::map($step['node'] ?? null)), $steps);
        $ids = array_map(static fn (array $n): string => Support\Value::string($n[Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY] ?? null), $nodes);
        if ([] === $ids) {
            return null;
        }

        $edges = [];
        $within = array_values(array_unique($ids));
        foreach ($this->edgeRows($within) as [$from, $to, $props]) {
            if (in_array($to, $within, true)) {
                $edges["{$from}\0{$to}"] = $props;
            }
        }

        return new Traversal\SavedPath($pathId, Props\Props::of(array_diff_key(self::props(Support\Value::map($row['path'] ?? null)), ['id' => true])), array_map($this->nodeOfMap(...), $nodes), $this->pathEdges($ids, $edges));
    }

    public function paths(): iterable
    {
        $steps = [];
        foreach ($this->query(GremlinTraversal::g()->E()->hasLabel('STEP')->project('path', 'seq', 'node')->by(AnonymousTraversal::outV()->values('id'))->by('seq')->by(AnonymousTraversal::inV()->values(Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY))) as $step) {
            $step = Support\Value::map($step);
            $steps[Support\Value::string($step['path'] ?? null)][Support\Value::int($step['seq'] ?? null)] = Support\Value::string($step['node'] ?? null);
        }
        foreach ($this->query(GremlinTraversal::g()->V()->hasLabel('SavedPath')->elementMap()) as $path) {
            $props = self::props(Support\Value::map($path));
            $id = Support\Value::string($props['id'] ?? null);
            $nodes = $steps[$id] ?? [];
            ksort($nodes);
            unset($props['id']);

            yield $this->storageIds()->path($id, array_values($nodes), $props);
        }
    }

    public function deletePath(Id\PathId $id): bool
    {
        return self::dropped($this->query(GremlinTraversal::g()->V()->has('SavedPath', 'id', $id->value)->fold()->sideEffect(AnonymousTraversal::unfold()->drop())->count(Token::local())));
    }

    /**
     * Merges duplicates before a batch is sent, and the last copy wins.
     *
     * Duplicates are merged the same way as in AbstractCypherAdapter::import().
     */
    public function import(iterable $nodes, iterable $edges): void
    {
        $rows = [];
        foreach ($this->storageIds()->nodes($nodes) as $id => $props) {
            $rows[$id] = array_replace($rows[$id] ?? [], $props);
            if (count($rows) >= self::IMPORT_CHUNK) {
                $this->mergeNodes($rows);
                $rows = [];
            }
        }
        $this->mergeNodes($rows);

        $rows = [];
        foreach ($this->storageIds()->edges($edges) as [$from, $to, $props]) {
            $key = "{$from}\0{$to}";
            $rows[$key] = [$from, $to, array_replace($rows[$key][2] ?? [], $props)];
            if (count($rows) >= self::IMPORT_CHUNK) {
                $this->importEdges($rows);
                $rows = [];
            }
        }
        $this->importEdges($rows);
    }

    /**
     * Reads the graph two hops per request.
     *
     * Each request reads the edges of the frontier nodes, and the edges of the
     * neighbours, which are kept for the next hop. Only the data the search
     * needs is read: the end node of each edge, the edge properties the scope
     * reads, and the node properties that the filter and the terminals test.
     * The first request also reads the start node, to check the node exists
     * and to test the node against the filter.
     */
    public function explore(string $from, int $maxHops, Algorithm\Search\SearchScope $scope): Algorithm\Search\Exploration\ExplorationInterface
    {
        self::assertPropertyNames([...$scope->edgeFields(), ...$scope->nodeFields()]);
        $nodeKeys = $scope->nodeFields();
        $endKeys = [] === $nodeKeys ? null : $nodeKeys;
        // Node id => [node properties, node edges], read ahead of the hop from
        // the node.
        $read = [];
        // Node id => the properties the filter tests, read with the edges into
        // the node.
        $endProps = [];
        $depth = 0;

        return new Algorithm\Search\Exploration\FrontierExploration(
            $from,
            $maxHops,
            $scope,
            function (string $id, Algorithm\Search\SearchScope $scope) use (&$read, $nodeKeys, $endKeys, $maxHops): ?array {
                foreach ($this->adjacency([$id], $scope->direction, $scope->edgeFields(), $endKeys, [] === $nodeKeys ? false : $nodeKeys, $maxHops > 1) as [$node, $props, $ends]) {
                    $read[$node] = [$props, $ends];
                }

                return isset($read[$id]) ? $read[$id][0] ?? [] : null;
            },
            function (array $ids, Algorithm\Search\SearchScope $scope) use (&$read, &$endProps, &$depth, $endKeys, $maxHops): array {
                $unread = array_values(array_filter($ids, static fn (string $id): bool => !isset($read[$id])));
                if ([] !== $unread) {
                    foreach ($this->adjacency($unread, $scope->direction, $scope->edgeFields(), $endKeys, false, $depth + 1 < $maxHops) as [$node, $props, $ends]) {
                        $read[$node] = [$props, $ends];
                    }
                }
                $depth++;

                $rows = [];
                foreach ($ids as $near) {
                    foreach ($read[$near][1] ?? [] as [$far, $edgeProps, $farProps]) {
                        $rows[] = [$near, $far, $edgeProps];
                        if (null !== $endKeys) {
                            $endProps[$far] = $farProps;
                        }
                    }
                    unset($read[$near]);
                }

                return $rows;
            },
            // Every node passes with no properties when there are no properties
            // to test, for example with terminals that pass no node.
            static function (array $ids) use (&$endProps, $endKeys): array {
                return null === $endKeys ? array_fill_keys($ids, []) : array_intersect_key($endProps, array_flip($ids));
            },
            $this->routeData(...),
        );
    }

    protected function algorithms(): Algorithm\Algorithms
    {
        return new Algorithm\DefaultAlgorithms($this, $this, $this->storageIds())->all();
    }

    /**
     * Checks that the server can store and query each property name.
     *
     * @param iterable<array-key> $names
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when the server cannot use a name
     */
    private static function assertPropertyNames(iterable $names): void
    {
        foreach ($names as $name) {
            if (1 !== preg_match(self::PROPERTY_PATTERN, (string) $name)) {
                throw new Props\UnsupportedPropertyNameException((string) $name, self::class, self::PROPERTY_RULE);
            }
        }
    }

    /**
     * Checks the property name of each condition and text match.
     *
     * Every name is checked, including the names that only PHP tests, so a
     * query fails the same way as a write.
     *
     * @param list<Filter\Condition|Filter\TextMatch> ...$tests
     *
     * @throws Props\UnsupportedPropertyNameException
     *   when the server cannot use a name
     */
    private static function assertTestNames(array ...$tests): void
    {
        self::assertPropertyNames(array_map(static fn (Filter\Condition|Filter\TextMatch $test): string => $test->prop, array_merge(...$tests)));
    }

    /**
     * Adds a has() step for each condition that the server can apply.
     *
     * The server applies a condition the same way as PHP, or more loosely, for
     * these conditions:
     * - Equality with a scalar.
     * - Membership in a list of scalars.
     * - Comparison with a number.
     *
     * PHP tests every condition again, so the server only has to keep every row
     * that passes. PHP alone tests `!=`, which a missing property passes, and
     * string comparisons, because the server orders strings differently.
     *
     * @param list<Filter\Condition> $conditions
     */
    private static function narrowed(GremlinTraversal $traversal, array $conditions): GremlinTraversal
    {
        $scalar = static fn (mixed $value): bool => is_string($value) || is_bool($value) || is_int($value) || (is_float($value) && !is_nan($value));
        foreach ($conditions as $condition) {
            $value = $condition->value;
            $test = match ($condition->op) {
                Filter\Op::Eq => $scalar($value) ? $value : null,
                Filter\Op::In => is_array($value) && [] !== $value && $value === array_filter($value, $scalar) ? P::within($value) : null,
                Filter\Op::Lt, Filter\Op::Lte, Filter\Op::Gt, Filter\Op::Gte => is_int($value) || (is_float($value) && !is_nan($value)) ? P::compare(strtolower($condition->op->name), $value) : null,
                Filter\Op::Ne => null,
            };
            if (null !== $test) {
                $traversal->has($condition->prop, $test);
            }
        }

        return $traversal;
    }

    /**
     * Loads the full data of the nodes and edges that a search found.
     *
     * One request reads every node, with the edges out of the node.
     *
     * @param list<string> $ids
     * @param list<array{0: string, 1: string}> $edges
     */
    private function routeData(array $ids, array $edges): Algorithm\Search\Route\RouteData
    {
        $sources = array_fill_keys(array_column($edges, 0), true);
        $wanted = array_fill_keys($ids, true);
        $nodes = $out = [];
        foreach ($this->adjacency($ids, nodeProps: true) as [$node, $props, $ends]) {
            $nodes[$node] = $this->nodeOf($node, self::propsOf($node, $props ?? []));
            if (isset($sources[$node])) {
                foreach ($ends as [$to, $edgeProps]) {
                    if (isset($wanted[$to])) {
                        $out["{$node}\0{$to}"] = $edgeProps;
                    }
                }
            }
        }
        $found = [];
        foreach ($edges as [$from, $to]) {
            $found["{$from}\0{$to}"] = $this->edgeOf($from, $to, $out["{$from}\0{$to}"] ?? []);
        }

        return new Algorithm\Search\Route\RouteData($nodes, $found);
    }

    /**
     * Runs a traversal in the namespace database.
     *
     * @return list<mixed>
     */
    private function query(GremlinTraversal $traversal): array
    {
        return $this->client->traverse($this->name(), $traversal);
    }

    /**
     * Gets the database name for the namespace.
     */
    private function name(): string
    {
        return null === $this->namespace ? $this->database : "{$this->database}__{$this->namespace}";
    }

    /**
     * Runs a traversal in the namespace database and streams the results.
     *
     * See GremlinClient::stream().
     *
     * @return \Generator<int, mixed>
     */
    private function stream(GremlinTraversal $traversal): \Generator
    {
        return $this->client->stream($this->name(), $traversal);
    }

    /**
     * Streams the stored properties of each id in $ids that is a node.
     *
     * The ids are read one chunk at a time.
     *
     * @param list<string> $ids
     *   qualified ids
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function nodeMaps(array $ids): \Generator
    {
        foreach (array_chunk($ids, self::READ_CHUNK) as $chunk) {
            yield from $this->nodeMapsOf(GremlinTraversal::g()->V()->has('Node', Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY, P::within($chunk)));
        }
    }

    /**
     * Streams the stored properties of the nodes in the traversal.
     *
     * @return \Generator<int, array<string,mixed>>
     */
    private function nodeMapsOf(GremlinTraversal $nodes): \Generator
    {
        foreach ($this->stream($nodes->elementMap()) as $map) {
            yield self::props(Support\Value::map($map));
        }
    }

    /**
     * Turns node maps into rows for NodeQuery::select().
     *
     * Each row is qualified id => properties without the qualified id
     * (propsOf()).
     *
     * @param iterable<array<string,mixed>> $maps
     *
     * @return \Generator<string, array<string,mixed>>
     */
    private static function rows(iterable $maps): \Generator
    {
        foreach ($maps as $map) {
            $id = Support\Value::string($map[Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY] ?? null);

            yield $id => self::propsOf($id, $map);
        }
    }

    /**
     * Gets the record ids of the ids in $ids that are nodes.
     *
     * @param list<string> $ids
     *   qualified ids
     *
     * @return array<string, RecordId>
     *   qualified id => record id
     */
    private function recordIds(array $ids): array
    {
        $records = [];
        foreach (array_chunk($ids, self::READ_CHUNK) as $chunk) {
            foreach ($this->query(GremlinTraversal::g()->V()->has('Node', Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY, P::within($chunk))->elementMap(Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY)) as $map) {
                $map = Support\Value::map($map);
                if (($map['T.id'] ?? null) instanceof RecordId) {
                    $records[Support\Value::string($map[Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY] ?? null)] = $map['T.id'];
                }
            }
        }

        return $records;
    }

    /**
     * Streams the edges out of the nodes in $ids, one chunk of nodes at a time.
     *
     * With Direction::In, the edges into the nodes are streamed instead. When
     * $ids is null, the edges of every node are streamed. See adjacency().
     *
     * @param list<string>|null $ids
     *   qualified ids
     * @param list<string>|null $keys
     * @param list<string>|null $endKeys
     * @param list<Filter\Condition> $tests
     *   see narrowed()
     *
     * @return \Generator<int, array{0: string, 1: string, 2: array<string,mixed>, 3: array<string,mixed>}>
     *   [from, to, edge properties, properties of the other end]
     */
    private function edgeRows(?array $ids, Traversal\Direction $direction = Traversal\Direction::Out, ?array $keys = null, ?array $endKeys = null, array $tests = []): \Generator
    {
        $in = Traversal\Direction::In === $direction;
        foreach ($this->adjacency($ids, $direction, $keys, $endKeys, tests: $tests) as [$node, , $ends]) {
            foreach ($ends as [$other, $props, $endProps]) {
                yield $in ? [$other, $node, $props, $endProps] : [$node, $other, $props, $endProps];
            }
        }
    }

    /**
     * Streams each node in $ids with the node edges, one chunk of nodes at a
     * time.
     *
     * When $ids is null, every node is streamed. Grouping edges by node means
     * each node id is read once.
     *
     * For each edge, the edge properties in $keys are read. When $keys is
     * null, all edge properties are read. When $keys is empty, no edge
     * properties are read, only the other node of the edge. The properties of
     * the other node in $endKeys are read too, or none when $endKeys is null.
     * $nodeProps also reads the properties of the node itself: all (true), or
     * the given keys.
     *
     * @param list<string>|null $ids
     *   qualified ids
     * @param list<string>|null $keys
     * @param list<string>|null $endKeys
     * @param list<string>|bool $nodeProps
     * @param bool $neighbours
     *   whether to also read the nodes the edges reach, with the edges of those
     *   nodes, in the same request. This is the next hop of a search.
     * @param list<Filter\Condition> $tests
     *   edge conditions. The server applies the conditions it supports
     *   (narrowed()).
     *
     * @return \Generator<int, array{0: string, 1: array<string,mixed>|null, 2: list<array{0: string, 1: array<string,mixed>, 2: array<string,mixed>}>}>
     *   [node, node properties, [other end, edge properties, properties of the
     *   other end]...]
     */
    private function adjacency(?array $ids, Traversal\Direction $direction = Traversal\Direction::Out, ?array $keys = null, ?array $endKeys = null, array|bool $nodeProps = false, bool $neighbours = false, array $tests = []): \Generator
    {
        $in = Traversal\Direction::In === $direction;
        $q = Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY;
        $narrowed = [] !== self::narrowed(AnonymousTraversal::identity(), $tests)->steps();
        if ([] === $keys && null === $endKeys && !$narrowed) {
            $ends = ($in ? AnonymousTraversal::in('EDGE') : AnonymousTraversal::out('EDGE'))->values($q)->fold();
        } else {
            $other = static fn (): GremlinTraversal => $in ? AnonymousTraversal::outV() : AnonymousTraversal::inV();
            $projection = self::narrowed($in ? AnonymousTraversal::inE('EDGE') : AnonymousTraversal::outE('EDGE'), $tests)->project('end', ...([] === $keys ? [] : ['props']), ...(null === $endKeys ? [] : ['node']))
                ->by($other()->values($q));
            if ([] !== $keys) {
                $projection->by(AnonymousTraversal::valueMap(...$keys ?? []));
            }
            if (null !== $endKeys) {
                $projection->by($other()->valueMap(...$endKeys)->by(AnonymousTraversal::unfold()));
            }
            $ends = $projection->fold();
        }
        foreach (null === $ids ? [null] : array_chunk($ids, self::READ_CHUNK) as $chunk) {
            $nodes = null === $chunk ? GremlinTraversal::g()->V()->hasLabel('Node') : GremlinTraversal::g()->V()->has('Node', $q, P::within($chunk));
            if ($neighbours) {
                $nodes->union(AnonymousTraversal::identity(), $in ? AnonymousTraversal::in('EDGE') : AnonymousTraversal::out('EDGE'))->dedup();
            }
            $nodes->project('node', 'ends', ...(false === $nodeProps ? [] : ['props']))->by($q)->by($ends);
            if (true === $nodeProps) {
                $nodes->by(AnonymousTraversal::elementMap());
            } elseif (false !== $nodeProps) {
                $nodes->by(AnonymousTraversal::valueMap(...$nodeProps)->by(AnonymousTraversal::unfold()));
            }
            foreach ($this->stream($nodes) as $row) {
                $row = Support\Value::map($row);
                $list = [];
                foreach (is_array($row['ends'] ?? null) ? $row['ends'] : [] as $end) {
                    if (is_string($end)) {
                        $list[] = [$end, [], []];
                    } else {
                        $end = Support\Value::map($end);
                        $list[] = [Support\Value::string($end['end'] ?? null), Support\Value::map($end['props'] ?? []), Support\Value::map($end['node'] ?? [])];
                    }
                }

                yield [Support\Value::string($row['node'] ?? null), false === $nodeProps ? null : self::props(Support\Value::map($row['props'] ?? [])), $list];
            }
        }
    }

    /**
     * Streams up to $limit edges, from any nodes, in no order.
     *
     * @return \Generator<int, EdgeRow>
     */
    private function someEdgeRows(int $limit): \Generator
    {
        $q = Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY;
        foreach ($this->stream(GremlinTraversal::g()->V()->hasLabel('Node')->outE('EDGE')->limit($limit)->project('from', 'to', 'props')->by(AnonymousTraversal::outV()->values($q))->by(AnonymousTraversal::inV()->values($q))->by(AnonymousTraversal::valueMap())) as $row) {
            $row = Support\Value::map($row);

            yield [Support\Value::string($row['from'] ?? null), Support\Value::string($row['to'] ?? null), Support\Value::map($row['props'] ?? null)];
        }
    }

    /**
     * Upserts nodes with mergeV() by qualified id, and sets the properties.
     *
     * The properties include the id (StorageIds::idProps()).
     *
     * @param array<string, array<string,mixed>> $nodes
     *   qualified id => properties
     */
    private function mergeNodes(array $nodes): void
    {
        $rows = [];
        foreach ($nodes as $id => $props) {
            self::assertPropertyNames(array_keys($props));
            $props = [...$props, ...Adapter\Storage\StorageIds::idProps($id)];
            $rows[] = [
                'match' => MergeMatch::node('Node', [Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY => $id]),
                'create' => MergeMatch::node('Node', [Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY => $id, ...$props]),
                'props' => (object) $props,
            ];
        }
        foreach ($this->chunks($rows) as $chunk) {
            $this->query(self::merge(GremlinTraversal::g()->inject(...$chunk)->as('row')->mergeV(AnonymousTraversal::select('match'))));
        }
    }

    /**
     * Looks up the record ids of the edge nodes, then upserts the edges.
     *
     * @param array<string, EdgeRow> $edges
     *   unique edges
     */
    private function importEdges(array $edges): void
    {
        if ([] === $edges) {
            return;
        }
        foreach ($edges as [, , $props]) {
            self::assertPropertyNames(array_keys($props));
        }
        $ends = array_values(array_unique([...array_column($edges, 0), ...array_column($edges, 1)]));
        $records = $this->recordIds($ends);
        if (count($records) !== count($ends)) {
            throw new \InvalidArgumentException('Unknown node in edges');
        }
        $this->mergeEdges(array_values($edges), $records);
    }

    /**
     * Upserts edges with mergeE() by the record ids of both nodes, and sets the properties.
     *
     * @param list<EdgeRow> $edges
     * @param array<string, RecordId> $records
     *   the record id of every node at either end
     */
    private function mergeEdges(array $edges, array $records): void
    {
        $rows = [];
        foreach ($edges as [$from, $to, $props]) {
            $rows[] = [
                'match' => MergeMatch::edge('EDGE', $records[$from], $records[$to]),
                'create' => MergeMatch::edge('EDGE', $records[$from], $records[$to], $props),
                'props' => (object) $props,
            ];
        }
        foreach ($this->chunks($rows) as $chunk) {
            $this->query(self::merge(GremlinTraversal::g()->inject(...$chunk)->as('row')->mergeE(AnonymousTraversal::select('match'))));
        }
    }

    /**
     * Adds the options to a mergeV() or mergeE() over rows of {match, create,
     * props}.
     *
     * `create` makes a missing element, and `props` is set on an existing
     * element. The option traversals start from the element, so each option
     * traversal reads the row by label.
     */
    private static function merge(GremlinTraversal $traversal): GremlinTraversal
    {
        return $traversal
            ->option(Token::onCreate(), AnonymousTraversal::select('row')->select('create'))
            ->option(Token::onMatch(), AnonymousTraversal::select('row')->select('props'))
            ->count();
    }

    /**
     * Splits rows into chunks of at most IMPORT_CHUNK rows and REQUEST_BYTES
     * bytes.
     *
     * The bytes are counted as GraphBinary writes the rows.
     *
     * @template R
     *
     * @param list<R> $rows
     *
     * @return \Generator<list<R>>
     */
    private function chunks(array $rows): \Generator
    {
        $chunk = [];
        $bytes = 0;
        foreach ($rows as $row) {
            $size = strlen(GraphBinary::write($row));
            if ([] !== $chunk && (count($chunk) >= self::IMPORT_CHUNK || $bytes + $size > self::REQUEST_BYTES)) {
                yield $chunk;
                [$chunk, $bytes] = [[], 0];
            }
            $chunk[] = $row;
            $bytes += $size;
        }
        if ([] !== $chunk) {
            yield $chunk;
        }
    }

    /**
     * Checks whether a drop traversal dropped any element.
     *
     * @param list<mixed> $results
     *   the results of `fold().sideEffect(unfold().drop()).count(local)`
     */
    private static function dropped(array $results): bool
    {
        return Support\Value::int($results[0] ?? 0) > 0;
    }

    /**
     * Gets the properties of an element map, without T.id and T.label.
     *
     * @param array<array-key, mixed> $map
     *
     * @return array<string,mixed>
     */
    private static function props(array $map): array
    {
        unset($map['T.id'], $map['T.label']);

        /* @var array<string,mixed> $map */
        return $map;
    }

    /**
     * Builds a node from the stored node properties.
     *
     * The stored properties include the qualified id and the id.
     *
     * @template T of Node\NodeInterface
     *
     * @param array<string,mixed> $map
     * @param class-string<T>|null $class
     *   the class the node must be, or null for any
     *
     * @return Node\NodeWithProps<T>
     */
    private function nodeOfMap(array $map, ?string $class = null): Node\NodeWithProps
    {
        $id = Support\Value::string($map[Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY] ?? null);

        return $this->nodeOf($id, self::propsOf($id, $map), $class);
    }

    /**
     * Gets the stored node properties without the qualified id.
     *
     * `id` is also removed when the node id is stored in `id`, the same as in
     * AbstractCypherAdapter::propsOf().
     *
     * @param array<string,mixed> $map
     *
     * @return array<string,mixed>
     */
    private static function propsOf(string $id, array $map): array
    {
        unset($map[Adapter\Storage\StorageIds::QUALIFIED_ID_PROPERTY]);
        if (str_starts_with($id, Adapter\Storage\StorageIds::DEFAULT_PROPERTY . ':')) {
            unset($map[Adapter\Storage\StorageIds::DEFAULT_PROPERTY]);
        }

        return $map;
    }
}
