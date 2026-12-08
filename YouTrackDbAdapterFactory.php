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

/**
 * Builds a YouTrackDbAdapter from a DSN such as
 * youtrackdb://user:password@host:8182/database.
 *
 * When the DSN has no path, the database is named "graph". The default port is
 * 8182. ensureSchema() needs a user with the database.create role, such as
 * root.
 */
#[Adapter\Factory\AsGraphAdapter('YouTrackDB', ['youtrackdb'], 'youtrackdb://root:password@host:8182/graph', packages: ['phrity/websocket' => \WebSocket\Client::class])]
final class YouTrackDbAdapterFactory implements Adapter\Factory\GraphAdapterFactoryInterface
{
    public function create(Adapter\Factory\Dsn $dsn): YouTrackDbAdapter
    {
        if ('' === $dsn->getHost() || null === $dsn->getUser()) {
            throw new \InvalidArgumentException('A YouTrackDB DSN looks like youtrackdb://user:password@host:8182/database');
        }

        $client = new GremlinClient(
            host: $dsn->getHost(),
            port: $dsn->getPort(8182) ?? 8182,
            user: $dsn->getUser(),
            password: $dsn->getPassword() ?? '',
        );

        return new YouTrackDbAdapter(
            client: $client,
            database: '' === ($database = ltrim($dsn->getPath() ?? '', '/')) ? 'graph' : $database,
        );
    }

    public function supports(Adapter\Factory\Dsn $dsn): bool
    {
        return 'youtrackdb' === $dsn->getScheme();
    }
}
