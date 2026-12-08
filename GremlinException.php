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
 * An error from a YouTrackDB server or the connection.
 *
 * The exception code is the Gremlin Server status code, or 0 for a connection
 * error. For example:
 * - 401: the credentials are wrong.
 * - 500: the traversal failed.
 * - 597: the server could not run the traversal.
 */
final class GremlinException extends \RuntimeException
{
}
