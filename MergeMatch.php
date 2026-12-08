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
 * A lookup map for mergeV() or mergeE().
 *
 * The map contains the label and the properties to match. An edge map also
 * contains the record ids of the start node and the end node. GraphBinary
 * writes the label as T.label, and the record ids as Direction.from and
 * Direction.to.
 */
final readonly class MergeMatch
{
    /**
     * @param array<string, mixed> $props
     */
    private function __construct(
        public string $label,
        public array $props,
        public ?RecordId $from,
        public ?RecordId $to,
    ) {
    }

    /**
     * Creates a lookup map for mergeV().
     *
     * @param array<string, mixed> $props
     */
    public static function node(string $label, array $props): self
    {
        return new self(
            label: $label,
            props: $props,
            from: null,
            to: null,
        );
    }

    /**
     * Creates a lookup map for mergeE().
     *
     * @param array<string, mixed> $props
     */
    public static function edge(string $label, RecordId $from, RecordId $to, array $props = []): self
    {
        return new self(
            label: $label,
            props: $props,
            from: $from,
            to: $to,
        );
    }
}
