<?php

declare(strict_types=1);

namespace FalkorDB\Command;

final class CommandBuilder
{
    /**
     * @param array<string, mixed>|int|null $options
     * @return array<int, string>
     */
    public static function queryArguments(string $query, array|int|null $options = null, bool $compact = true): array
    {
        $args = [];
        $timeout = null;
        $queryArgument = $query;

        if (is_int($options)) {
            $timeout = $options;
        } elseif (is_array($options)) {
            $params = isset($options['params']) && is_array($options['params']) ? $options['params'] : null;
            if ($params !== null && $params !== []) {
                $queryArgument = 'CYPHER ' . QueryParameterSerializer::serialize($params) . " {$query}";
            }

            if (isset($options['TIMEOUT'])) {
                $timeout = (int) $options['TIMEOUT'];
            } elseif (isset($options['timeout'])) {
                $timeout = (int) $options['timeout'];
            }
        }

        $args[] = $queryArgument;

        if ($timeout !== null) {
            $args[] = 'TIMEOUT';
            $args[] = (string) $timeout;
        }

        if ($compact) {
            $args[] = '--compact';
        }

        return $args;
    }

    /**
     * @param array<int, string> $properties
     * @return array<int, string>
     */
    public static function constraintArguments(
        string $action,
        string $constraintType,
        string $entityType,
        string $label,
        array $properties
    ): array {
        return [
            $action,
            $constraintType,
            $entityType,
            $label,
            'PROPERTIES',
            (string) count($properties),
            ...$properties,
        ];
    }

    /**
     * Canonical GRAPH.MEMORY USAGE field order used by FalkorDB.
     *
     * edge-rs currently replies with RESP simple strings for these names.
     * phpredis maps every simple string to boolean `true`, so the client must
     * restore names from this fixed layout when keys are missing.
     *
     * @var list<string>
     */
    private const MEMORY_USAGE_FIELDS = [
        'total_graph_sz_mb',
        'label_matrices_sz_mb',
        'relation_matrices_sz_mb',
        'amortized_node_block_sz_mb',
        'amortized_node_attributes_by_label_sz_mb',
        'amortized_unlabeled_nodes_attributes_sz_mb',
        'amortized_edge_block_sz_mb',
        'amortized_edge_attributes_by_type_sz_mb',
        'indices_sz_mb',
    ];

    /**
     * @return array<int, string>
     */
    public static function memoryUsageArguments(?int $samples = null): array
    {
        $args = ['USAGE'];
        if ($samples !== null) {
            $args[] = (string) $samples;
        }
        return $args;
    }

    /**
     * Normalize GRAPH.MEMORY USAGE replies from edge-c and edge-rs.
     *
     * Both engines return a flat `[field, value, ...]` list. edge-c uses bulk
     * strings for field names (preserved by phpredis). edge-rs uses simple
     * strings, which phpredis collapses to `true`. When a field slot is not a
     * usable string, fall back to the canonical field name for that position.
     *
     * @param array<int|string, mixed> $reply
     * @return array<int, mixed>
     */
    public static function parseMemoryUsageReply(array $reply): array
    {
        $items = array_values($reply);
        $count = count($items);
        if ($count === 0) {
            return [];
        }

        $normalized = [];
        $pairIndex = 0;

        for ($i = 0; $i + 1 < $count; $i += 2) {
            $field = $items[$i];
            $value = $items[$i + 1];

            if (is_string($field) && $field !== '') {
                $normalized[] = $field;
            } else {
                $normalized[] = self::MEMORY_USAGE_FIELDS[$pairIndex] ?? ('field_' . $pairIndex);
            }

            $normalized[] = $value;
            $pairIndex++;
        }

        if (($count % 2) === 1) {
            $normalized[] = $items[$count - 1];
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    public static function udfLoadArguments(string $libraryName, string $script, bool $replace = false): array
    {
        $args = ['LOAD'];
        if ($replace) {
            $args[] = 'REPLACE';
        }
        $args[] = $libraryName;
        $args[] = $script;
        return $args;
    }

    /**
     * @return array<int, string>
     */
    public static function udfListArguments(?string $libraryName = null, bool $withCode = false): array
    {
        $args = ['LIST'];
        if ($libraryName !== null) {
            $args[] = $libraryName;
        }
        if ($withCode) {
            $args[] = 'WITHCODE';
        }
        return $args;
    }

    /**
     * Build trailing arguments for GRAPH.LOAD (enterprise offloading).
     *
     * @return array<int, string>
     */
    public static function loadArguments(bool $force = false): array
    {
        return $force ? ['FORCE'] : [];
    }

    /**
     * Parse GRAPH.STUBINFO flat field/value reply into an associative array.
     *
     * @param array<int, mixed> $reply
     * @return array{path: string, size: int, mtime: int, atime: int, ctime: int}
     */
    public static function parseStubInfoReply(array $reply): array
    {
        $info = [
            'path' => '',
            'size' => 0,
            'mtime' => 0,
            'atime' => 0,
            'ctime' => 0,
        ];

        $count = count($reply);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            $field = strtolower((string) $reply[$i]);
            $value = $reply[$i + 1];

            if ($field === 'path') {
                $info['path'] = (string) $value;
                continue;
            }

            if (in_array($field, ['size', 'mtime', 'atime', 'ctime'], true)) {
                $info[$field] = (int) $value;
            }
        }

        return $info;
    }
}
