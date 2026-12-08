<?php

/*
 * This file is part of dpi/graph-youtrackdb-adapter.
 *
 * SPDX-License-Identifier: BSD-3-Clause
 * License text: https://spdx.org/licenses/BSD-3-Clause.html
 */

declare(strict_types=1);

namespace Dpi\Graph\Adapter\Bridge\YouTrackDb;

use Dpi\Graph\Support;

/**
 * Writes Gremlin requests and reads responses in GraphBinary 1.0.
 *
 * See https://tinkerpop.apache.org/docs/3.7.0/dev/io/#graphbinary
 */
final class GraphBinary
{
    public const MIME_TYPE = 'application/vnd.graphbinary-v1.0';

    private const VERSION = 0x81;

    private const INT = 0x01;
    private const LONG = 0x02;
    private const STRING = 0x03;
    private const DOUBLE = 0x07;
    private const FLOAT = 0x08;
    private const LIST = 0x09;
    private const MAP = 0x0A;
    private const SET = 0x0B;
    private const DIRECTION = 0x18;
    private const T = 0x20;
    private const TRAVERSER = 0x21;
    private const BOOLEAN = 0x27;
    private const UNSPECIFIED_NULL = 0xFE;
    private const CUSTOM = 0x00;
    private const BYTECODE = 0x15;
    private const P = 0x1E;

    /**
     * The value flag for a null value.
     */
    private const VALUE_NULL = 0x01;

    /**
     * YouTrackDB's custom type for a record id: a short collection and a long position.
     */
    private const RECORD_ID = 'ytdb.RecordId';

    /**
     * Writes a request message, prefixed with the MIME type.
     *
     * Gremlin Server expects the MIME type prefix in a binary WebSocket frame.
     *
     * @param string $requestId
     *   16 bytes
     * @param array<string, mixed> $args
     */
    public static function request(string $requestId, string $op, string $processor, array $args): string
    {
        $out = chr(strlen(self::MIME_TYPE)) . self::MIME_TYPE
            . chr(self::VERSION) . $requestId
            . self::string($op) . self::string($processor)
            . pack('N', count($args));
        foreach ($args as $key => $value) {
            // An int argument (batchSize) is a Java Integer, not a long.
            $out .= self::write($key) . (is_int($value) ? chr(self::INT) . "\0" . pack('N', $value) : self::write($value));
        }

        return $out;
    }

    /**
     * Writes a fully qualified value: the type code, a value flag, and the value.
     *
     * @throws \InvalidArgumentException
     *   for a value of a type that the adapter never sends
     */
    public static function write(mixed $value): string
    {
        return match (true) {
            null === $value => chr(self::UNSPECIFIED_NULL) . chr(self::VALUE_NULL),
            is_bool($value) => chr(self::BOOLEAN) . "\0" . ($value ? "\1" : "\0"),
            is_int($value) => chr(self::LONG) . "\0" . pack('J', $value),
            is_float($value) => chr(self::DOUBLE) . "\0" . pack('E', $value),
            is_string($value) => chr(self::STRING) . "\0" . self::string($value),
            is_array($value) && array_is_list($value) => chr(self::LIST) . "\0" . self::items($value),
            is_array($value) => chr(self::MAP) . "\0" . self::entries($value),
            $value instanceof \stdClass => chr(self::MAP) . "\0" . self::entries(get_object_vars($value)),
            $value instanceof Int32 => chr(self::INT) . "\0" . pack('N', $value->value),
            $value instanceof RecordId => chr(self::CUSTOM) . self::string(self::RECORD_ID) . pack('NNnJ', 0, 10, $value->collection, $value->position),
            $value instanceof MergeMatch => chr(self::MAP) . "\0" . self::match($value),
            $value instanceof GremlinTraversal => chr(self::BYTECODE) . "\0" . self::bytecode($value),
            $value instanceof P => chr(self::P) . "\0" . self::string($value->name) . self::items($value->values),
            $value instanceof Token => $value->typeCode . "\0" . self::write($value->name),
            default => throw new \InvalidArgumentException('GraphBinary cannot write a ' . get_debug_type($value)),
        };
    }

    /**
     * Reads a response message: the status code, the status message, and the result.
     *
     * @return array{code: int, message: ?string, attributes: array<array-key, mixed>, result: mixed}
     *
     * @throws \UnexpectedValueException
     *   when the bytes are not a response message, or end early
     */
    public static function response(string $bytes): array
    {
        if (strlen($bytes) < 2 || self::VERSION !== ord($bytes[0])) {
            throw new \UnexpectedValueException('Not a GraphBinary 1.0 response');
        }
        try {
            // Skip the request id, which the client does not need.
            $at = self::VALUE_NULL === ord($bytes[1]) ? 2 : 18;
            $code = self::int($bytes, $at);
            $message = self::VALUE_NULL === ord($bytes[$at++] ?? "\1") ? null : self::string_($bytes, $at);
            $attributes = self::map($bytes, $at);
            // Skip the result's metadata.
            self::map($bytes, $at);
            $result = self::read($bytes, $at);
            // unpack() read past the end.
        } catch (\ValueError $e) {
            throw new \UnexpectedValueException('GraphBinary: the message ends early', 0, $e);
        }
        if ($at > strlen($bytes)) {
            throw new \UnexpectedValueException('GraphBinary: the message ends early');
        }

        return ['code' => $code, 'message' => $message, 'attributes' => $attributes, 'result' => $result];
    }

    private static function string(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }

    /**
     * @param list<mixed> $values
     */
    private static function items(array $values): string
    {
        $out = pack('N', count($values));
        foreach ($values as $value) {
            $out .= self::write($value);
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $map
     */
    private static function entries(array $map): string
    {
        $out = pack('N', count($map));
        foreach ($map as $key => $value) {
            $out .= self::write((string) $key) . self::write($value);
        }

        return $out;
    }

    /**
     * Writes the traversal steps, then the traversal sources.
     *
     * The list of sources is empty, because the `g` on the server is the source.
     */
    private static function bytecode(GremlinTraversal $traversal): string
    {
        $out = pack('N', count($traversal->steps()));
        foreach ($traversal->steps() as [$name, $args]) {
            $out .= self::string($name) . self::items($args);
        }

        return $out . pack('N', 0);
    }

    /**
     * Writes the map entries of a MergeMatch.
     *
     * The entries are T.label, then Direction.from (OUT) and Direction.to (IN)
     * when set, then the properties.
     */
    private static function match(MergeMatch $match): string
    {
        $out = self::write(Token::label()) . self::write($match->label);
        $count = 1;
        foreach ([[Token::from(), $match->from], [Token::to(), $match->to]] as [$direction, $id]) {
            if (null !== $id) {
                $out .= self::write($direction) . self::write($id);
                ++$count;
            }
        }

        return pack('N', $count + count($match->props)) . $out . substr(self::entries($match->props), 4);
    }

    /**
     * Reads a fully qualified value at $at, and moves $at past the value.
     *
     * The reads index the bytes directly instead of slicing the string, because
     * a response is read one value at a time, at about 100 bytes per value. The
     * check that the message is long enough runs once, at the end of
     * response(). Until then, an index past the end reads as a zero byte.
     */
    private static function read(string $bytes, int &$at): mixed
    {
        $type = ord($bytes[$at] ?? "\0");
        if (self::CUSTOM === $type) {
            ++$at;

            return self::custom($bytes, $at);
        }
        if (self::VALUE_NULL === ord($bytes[$at + 1] ?? "\1")) {
            $at += 2;

            return null;
        }
        $at += 2;

        switch ($type) {
            // Reads strings here directly, because most values are strings.
            case self::STRING:
                $length = unpack('N', $bytes, $at)[1] ?? null;
                $at += 4 + (is_int($length) ? $length : 0);

                return substr($bytes, $at - $length, $length);
            case self::MAP:
                return self::map($bytes, $at);
            case self::LONG:
                return self::long($bytes, $at);
            case self::INT:
                return self::int($bytes, $at);
            case self::BOOLEAN:
                return "\0" !== ($bytes[$at++] ?? "\0");
            case self::DOUBLE:
                $at += 8;

                return self::float(unpack('E', $bytes, $at - 8));
            case self::FLOAT:
                $at += 4;

                return self::float(unpack('G', $bytes, $at - 4));
            case self::LIST:
            case self::SET:
                return self::list($bytes, $at);
            case self::T:
                return 'T.' . Support\Value::string(self::read($bytes, $at));
            case self::DIRECTION:
                return Support\Value::string(self::read($bytes, $at));
            case self::TRAVERSER:
                // Skips the bulk, which is one for a traverser outside a list.
                self::long($bytes, $at);

                return self::read($bytes, $at);
            default:
                throw new \UnexpectedValueException(sprintf('GraphBinary: type 0x%02x is not one the adapter reads', $type));
        }
    }

    /**
     * Reads a custom type.
     *
     * A custom type is the type name, the type info, then the value length and
     * the value bytes. The YouTrackDB custom types have no type info. A record
     * id is read as a RecordId. Any other custom type is read as null, for
     * example the record id of a record not yet committed.
     */
    private static function custom(string $bytes, int &$at): ?RecordId
    {
        $name = self::string_($bytes, $at);
        // Skips the type info, which is a length of zero.
        $at += self::int($bytes, $at);
        $length = self::int($bytes, $at);
        $value = $at;
        $at += $length;
        if (self::RECORD_ID !== $name) {
            return null;
        }
        $collection = (ord($bytes[$value] ?? "\0") << 8) | ord($bytes[$value + 1] ?? "\0");
        $value += 2;

        return RecordId::of(
            collection: $collection > 0x7FFF ? $collection - 0x10000 : $collection,
            position: self::long($bytes, $value),
        );
    }

    /**
     * Reads a big-endian int: four bytes, two's complement.
     */
    private static function int(string $bytes, int &$at): int
    {
        $value = unpack('N', $bytes, $at)[1] ?? 0;
        $at += 4;

        return $value > 0x7FFFFFFF ? $value - 0x100000000 : $value;
    }

    /**
     * Reads a big-endian long: eight bytes, two's complement, the same as a PHP
     * int.
     */
    private static function long(string $bytes, int &$at): int
    {
        $value = unpack('J', $bytes, $at)[1] ?? 0;
        $at += 8;

        return is_int($value) ? $value : 0;
    }

    /**
     * Gets the float from an unpack() result.
     *
     * @param array<mixed>|false $unpacked
     */
    private static function float(array|false $unpacked): float
    {
        return false !== $unpacked && is_float($unpacked[1] ?? null) ? $unpacked[1] : throw new \UnexpectedValueException('GraphBinary: the value is not a float');
    }

    private static function string_(string $bytes, int &$at): string
    {
        $length = self::int($bytes, $at);
        $at += $length;

        return substr($bytes, $at - $length, $length);
    }

    /**
     * Reads a list.
     *
     * A traverser in a list stands for the traverser value, repeated as many
     * times as the bulk.
     *
     * @return list<mixed>
     */
    private static function list(string $bytes, int &$at): array
    {
        $values = [];
        for ($n = self::int($bytes, $at); $n > 0; --$n) {
            if (self::TRAVERSER === ord($bytes[$at] ?? "\0")) {
                $at += 2;
                $bulk = self::long($bytes, $at);
                $value = self::read($bytes, $at);
                array_push($values, ...array_fill(0, $bulk, $value));
                continue;
            }
            $values[] = self::read($bytes, $at);
        }

        return $values;
    }

    /**
     * Reads a map.
     *
     * A string key, the common case, is read here directly, without read().
     *
     * @return array<array-key, mixed>
     */
    private static function map(string $bytes, int &$at): array
    {
        $map = [];
        for ($n = self::int($bytes, $at); $n > 0; --$n) {
            // Reads a string key that is not null.
            if ("\x03\0" === substr($bytes, $at, 2)) {
                $length = unpack('N', $bytes, $at + 2)[1] ?? null;
                $at += 6 + (is_int($length) ? $length : 0);
                $key = substr($bytes, $at - $length, $length);
            } else {
                $key = self::read($bytes, $at);
                $key = match (true) {
                    is_int($key), is_string($key) => $key,
                    // A committed record's id, in the result's metadata.
                    $key instanceof RecordId => (string) $key,
                    default => throw new \UnexpectedValueException('GraphBinary: a map key of a ' . get_debug_type($key)),
                };
            }
            $map[$key] = self::read($bytes, $at);
        }

        return $map;
    }
}
