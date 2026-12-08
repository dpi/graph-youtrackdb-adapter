<?php

/*
 * This file is part of dpi/graph-youtrackdb-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\YouTrackDb;

use WebSocket\Client;
use WebSocket\Configuration;
use WebSocket\Exception\ExceptionInterface;
use WebSocket\Message\Binary;
use WebSocket\Middleware\CloseHandler;
use WebSocket\Middleware\PingResponder;

/**
 * A connection to a YouTrackDB server, which is a Gremlin Server.
 *
 * Traversals are sent as bytecode in GraphBinary messages over a WebSocket,
 * one request at a time.
 */
final class GremlinClient
{
    /**
     * The largest request the server accepts, in bytes.
     *
     * The value is the default `maxContentLength` of Gremlin Server. A request
     * contains a traversal and the traversal arguments.
     */
    public const MAX_REQUEST_BYTES = 65_536;

    private const SUCCESS = 200;
    private const NO_CONTENT = 204;
    private const PARTIAL_CONTENT = 206;
    private const AUTHENTICATE = 407;

    /**
     * The YouTrackDB processor for server commands, such as creating a database.
     */
    private const SERVER_COMMANDS = 'ytdbServerCommands';

    private ?Client $client = null;

    /**
     * The request whose response is being read, until the last batch arrives.
     */
    private ?ResultSet $reading = null;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly float $timeout = 30.0,
    ) {
    }

    /**
     * Runs the traversal in the database and returns all results.
     *
     * @return list<mixed>
     *
     * @throws GremlinException
     *   when the server reports an error
     */
    public function traverse(string $database, GremlinTraversal $traversal): array
    {
        return $this->request('bytecode', 'traversal', ['gremlin' => $traversal, 'aliases' => ['g' => $database]]);
    }

    /**
     * Runs the traversal in the database and yields results as batches arrive.
     *
     * A large result is never kept in memory whole. A new request made while a
     * stream is open first reads the rest of the open stream into memory.
     *
     * @return \Generator<int, mixed>
     *
     * @throws GremlinException
     *   when the server reports an error, as the results are taken
     */
    public function stream(string $database, GremlinTraversal $traversal): \Generator
    {
        $set = $this->start('bytecode', 'traversal', ['gremlin' => $traversal, 'aliases' => ['g' => $database]]);
        while (true) {
            $batch = $set->take();
            if ([] !== $batch) {
                // A request made during this batch may read the rest of the
                // stream into memory. The loop then takes those results from
                // memory.
                foreach ($batch as $result) {
                    yield $result;
                }
                continue;
            }
            if ($set->done) {
                if (null !== $set->error) {
                    throw $set->error;
                }

                return;
            }
            $this->readBatch($set);
        }
    }

    /**
     * Lists the databases on the server, except the system database.
     *
     * @return list<string>
     */
    public function databases(): array
    {
        return array_filter($this->request('ytdb-server-command-list-databases', self::SERVER_COMMANDS, []), is_string(...))
            |> array_values(...);
    }

    public function exists(string $database): bool
    {
        return true === ($this->request('ytdb-server-command-exists', self::SERVER_COMMANDS, ['ytdb-database-name-parameter' => $database])[0] ?? false);
    }

    public function create(string $database): void
    {
        $this->request('ytdb-server-command-create-database', self::SERVER_COMMANDS, [
            'ytdb-database-name-parameter' => $database,
            'ytdb-database-type-parameter' => 'DISK',
            'ytdb-user-credentials-parameter' => [$this->user, $this->password, 'admin'],
        ]);
    }

    public function drop(string $database): void
    {
        $this->request('ytdb-server-command-drop-database', self::SERVER_COMMANDS, ['ytdb-database-name-parameter' => $database]);
    }

    /**
     * Sends a request and reads every batch of the response.
     *
     * @param array<string, mixed> $args
     *
     * @return list<mixed>
     */
    private function request(string $op, string $processor, array $args): array
    {
        $set = $this->start($op, $processor, $args);
        while (!$set->done) {
            $this->readBatch($set);
        }
        if (null !== $set->error) {
            throw $set->error;
        }

        return $set->results;
    }

    /**
     * Sends a request, after reading any open stream to the end.
     *
     * @param array<string, mixed> $args
     */
    private function start(string $op, string $processor, array $args): ResultSet
    {
        $open = $this->reading;
        while (null !== $open && !$open->done) {
            $this->readBatch($open);
        }
        $set = new ResultSet(random_bytes(16));
        $this->send(GraphBinary::request($set->requestId, $op, $processor, $args));

        return $this->reading = $set;
    }

    /**
     * Reads the next message for the current request.
     *
     * The message is a batch of results, the last batch, an error, or a request
     * for credentials.
     */
    private function readBatch(ResultSet $set): void
    {
        $response = GraphBinary::response($this->receive());
        switch ($response['code']) {
            case self::AUTHENTICATE:
                $this->send(GraphBinary::request($set->requestId, 'authentication', '', ['sasl' => base64_encode("\0{$this->user}\0{$this->password}")]));

                return;
            case self::PARTIAL_CONTENT:
                array_push($set->results, ...self::listOf($response['result']));

                return;
            case self::SUCCESS:
                array_push($set->results, ...self::listOf($response['result']));
                break;
            case self::NO_CONTENT:
                break;
            default:
                $set->error = new GremlinException($response['message'] ?? 'Gremlin Server error', $response['code']);
        }
        $set->done = true;
        $this->reading = null;
    }

    /**
     * Wraps a result in a list, unless the result is already a list.
     *
     * @return list<mixed>
     */
    private static function listOf(mixed $result): array
    {
        return is_array($result) && array_is_list($result) ? $result : [$result];
    }

    private function send(string $message): void
    {
        try {
            $this->client()->send(new Binary($message));
        } catch (ExceptionInterface $e) {
            [$this->client, $this->reading] = [null, null];
            throw new GremlinException("Lost the connection to YouTrackDB at {$this->host}:{$this->port}: {$e->getMessage()}", 0, $e);
        }
    }

    /**
     * Reads the next binary message.
     *
     * The client middleware answers pings and close frames.
     */
    private function receive(): string
    {
        try {
            do {
                $message = $this->client()->receive();
            } while (!$message instanceof Binary);
        } catch (ExceptionInterface $e) {
            [$this->client, $this->reading] = [null, null];
            throw new GremlinException("Lost the connection to YouTrackDB at {$this->host}:{$this->port}, or the server did not answer within {$this->timeout} s: {$e->getMessage()}", 0, $e);
        }

        return $message->getContent();
    }

    private function client(): Client
    {
        $configuration = new Configuration();
        $configuration->setTimeout($this->timeout);
        $configuration->setFrameSize(self::MAX_REQUEST_BYTES * 4);

        return $this->client ??= new Client("ws://{$this->host}:{$this->port}/gremlin", $configuration)
            ->addMiddleware(new CloseHandler())
            ->addMiddleware(new PingResponder());
    }
}
