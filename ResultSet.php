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
 * The results of one Gremlin request, filled as batches arrive.
 *
 * The result set contains the results not yet taken, whether the last batch
 * has arrived, and any error the server reported.
 *
 * @internal used by GremlinClient
 */
final class ResultSet
{
    /**
     * @var list<mixed>
     */
    public array $results = [];

    public bool $done = false;

    public ?GremlinException $error = null;

    /**
     * @param string $requestId
     *   16 bytes
     */
    public function __construct(
        public readonly string $requestId,
    ) {
    }

    /**
     * Takes the results read so far.
     *
     * @return list<mixed>
     *
     * @phpstan-impure
     */
    public function take(): array
    {
        [$results, $this->results] = [$this->results, []];

        return $results;
    }
}
