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
 * A value of a TinkerPop enum, such as T.label.
 *
 * The enums are T, Direction, Merge and Scope. GraphBinary writes the enum type
 * code and the value name.
 */
final readonly class Token
{
    /**
     * @param string $typeCode
     *   the enum type code, one byte
     */
    private function __construct(
        public string $typeCode,
        public string $name,
    ) {
    }

    /**
     * Creates T.label, a key in a mergeV() or mergeE() lookup map.
     */
    public static function label(): self
    {
        return new self(
            typeCode: "\x20",
            name: 'label',
        );
    }

    /**
     * Creates T.id, an argument to by().
     */
    public static function id(): self
    {
        return new self(
            typeCode: "\x20",
            name: 'id',
        );
    }

    /**
     * Creates Direction.from (OUT), the start node in a mergeE() lookup.
     */
    public static function from(): self
    {
        return new self(
            typeCode: "\x18",
            name: 'OUT',
        );
    }

    /**
     * Creates Direction.to (IN), the end node in a mergeE() lookup.
     */
    public static function to(): self
    {
        return new self(
            typeCode: "\x18",
            name: 'IN',
        );
    }

    public static function onCreate(): self
    {
        return new self(
            typeCode: "\x2E",
            name: 'onCreate',
        );
    }

    public static function onMatch(): self
    {
        return new self(
            typeCode: "\x2E",
            name: 'onMatch',
        );
    }

    public static function local(): self
    {
        return new self(
            typeCode: "\x1F",
            name: 'local',
        );
    }
}
