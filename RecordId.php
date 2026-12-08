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
 * A YouTrackDB record id, such as `#12:0`.
 *
 * The format is #<collection>:<position>. GraphBinary reads and writes the
 * record id as the custom type `ytdb.RecordId`. A record id is kept only for
 * the request that needs the id.
 */
final readonly class RecordId implements \Stringable
{
    private function __construct(
        public int $collection,
        public int $position,
    ) {
    }

    public static function of(int $collection, int $position): self
    {
        return new self(
            collection: $collection,
            position: $position,
        );
    }

    public function __toString(): string
    {
        return "#{$this->collection}:{$this->position}";
    }
}
