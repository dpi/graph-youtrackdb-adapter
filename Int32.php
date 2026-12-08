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
 * An int written as a Java Integer instead of a long.
 *
 * GraphBinary writes a PHP int as a long. Some steps, such as times(), reject
 * a long.
 */
final readonly class Int32
{
    private function __construct(
        public int $value,
    ) {
    }

    public static function of(int $value): self
    {
        return new self(value: $value);
    }
}
