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
 * Starts anonymous Gremlin traversals, such as `__.out()`.
 *
 * An anonymous traversal is passed to a step, as in `by(__.out())`.
 *
 * @mixin GremlinTraversal
 */
final class AnonymousTraversal
{
    /**
     * @param list<mixed> $args
     */
    public static function __callStatic(string $step, array $args): GremlinTraversal
    {
        return GremlinTraversal::anonymous()->__call($step, $args);
    }
}
