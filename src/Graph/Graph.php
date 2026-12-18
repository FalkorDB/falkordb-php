<?php

declare(strict_types=1);

namespace FalkorDB\Graph;

use DateTimeImmutable;
use FalkorDB\Command\CommandBuilder;
use FalkorDB\Connection\ConnectionAdapter;
use FalkorDB\Exception\CommandException;
use FalkorDB\Exception\InvalidArgumentException;
use FalkorDB\Exception\MetadataException;
use FalkorDB\Parser\QueryReplyParser;

final class Graph
{
    /** @var array<int, string> */
    private array $labels = [];
    /** @var array<int, string> */
    private array $relationshipTypes = [];
    /** @var array<int, string> */
    private array $propertyKeys = [];

    private bool $labelsLoaded = false;
    private bool $relationshipTypesLoaded = false;
    private bool $propertyKeysLoaded = false;
    private bool $metadataLoading = false;

    public function __construct(
        private readonly ConnectionAdapter $connection,
        private readonly string $name,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function clearMetadataCache(): void
    {
        $this->labels = [];
        $this->relationshipTypes = [];
        $this->propertyKeys = [];
        $this->labelsLoaded = false;
        $this->relationshipTypesLoaded = false;
        $this->propertyKeysLoaded = false;
        $this->metadataLoading = false;
    }

    /**
     * @param array<string, mixed>|int|null $options
     * @throws CommandException If the server does not return a valid query reply.
     * @throws MetadataException If the query succeeds but result metadata cannot be loaded.
     */
    public function query(string $query, array|int|null $options = null): QueryResult
    {
        $arguments = CommandBuilder::queryArguments($query, $options, true);
        $reply = $this->connection->executeGraphCommand('GRAPH.QUERY', $this->name, $arguments);
        return $this->parseReply($reply);
    }

    /**
     * @param array<string, mixed>|int|null $options
     * @throws CommandException If the server does not return a valid query reply.
     * @throws MetadataException If the query succeeds but result metadata cannot be loaded.
     */
    public function roQuery(string $query, array|int|null $options = null): QueryResult
    {
        $arguments = CommandBuilder::queryArguments($query, $options, true);
        $reply = $this->connection->executeGraphCommand('GRAPH.RO_QUERY', $this->name, $arguments);
        return $this->parseReply($reply);
    }

    public function delete(): mixed
    {
        return $this->connection->executeGraphCommand('GRAPH.DELETE', $this->name);
    }

    /**
     * @return array<int, string>
     */
    public function explain(string $query): array
    {
        $reply = $this->connection->executeGraphCommand('GRAPH.EXPLAIN', $this->name, [$query]);
        return is_array($reply) ? array_values(array_map('strval', $reply)) : [(string) $reply];
    }

    /**
     * @return array<int, string>
     */
    public function profile(string $query): array
    {
        $reply = $this->connection->executeGraphCommand('GRAPH.PROFILE', $this->name, [$query]);
        return is_array($reply) ? array_values(array_map('strval', $reply)) : [(string) $reply];
    }

    public function copy(string $destinationGraph): mixed
    {
        return $this->connection->executeGraphCommand('GRAPH.COPY', $this->name, [$destinationGraph]);
    }

    /**
     * Serialize this graph to disk and replace it with an enterprise offload stub.
     *
     * Requires the FalkorDB Enterprise module (`GRAPH.OFFLOAD`).
     * The operation is accepted asynchronously on the server; a successful reply
     * means offloading was scheduled (or completed), not that concurrent readers
     * can still query the live graph.
     */
    public function offload(): mixed
    {
        $reply = $this->connection->executeGraphCommand('GRAPH.OFFLOAD', $this->name);
        $this->clearMetadataCache();

        return $reply;
    }

    /**
     * Reload an offloaded graph stub into memory.
     *
     * Requires the FalkorDB Enterprise module (`GRAPH.LOAD`).
     * When `$force` is true, the server skips memory-headroom validation.
     */
    public function load(bool $force = false): mixed
    {
        $reply = $this->connection->executeGraphCommand(
            'GRAPH.LOAD',
            $this->name,
            CommandBuilder::loadArguments($force)
        );
        $this->clearMetadataCache();

        return $reply;
    }

    /**
     * Return dump-file metadata for this graph if it is currently an offload stub.
     *
     * Requires the FalkorDB Enterprise module (`GRAPH.STUBINFO`).
     *
     * @return array{path: string, size: int, mtime: int, atime: int, ctime: int}
     */
    public function stubInfo(): array
    {
        $reply = $this->connection->executeGraphCommand('GRAPH.STUBINFO', $this->name);
        if (!is_array($reply)) {
            return CommandBuilder::parseStubInfoReply([]);
        }

        return CommandBuilder::parseStubInfoReply($reply);
    }

    /**
     * Report graph memory usage (`GRAPH.MEMORY USAGE`).
     *
     * Returns a flat `[field, value, ...]` list compatible with both edge-c
     * (bulk-string field names) and edge-rs (simple-string field names that
     * phpredis decodes as boolean `true`).
     *
     * @return array<int, mixed>
     */
    public function memoryUsage(?int $samples = null): array
    {
        $arguments = ['USAGE', $this->name];
        if ($samples !== null) {
            $arguments[] = (string) $samples;
        }
        $reply = $this->connection->executeGlobalCommand(
            'GRAPH.MEMORY',
            $arguments,
            $this->name
        );

        if (!is_array($reply)) {
            return [];
        }

        return CommandBuilder::parseMemoryUsageReply($reply);
    }

    /**
     * @return array<int, array{timestamp: DateTimeImmutable, command: string, query: string, took: float}>
     */
    public function slowLog(): array
    {
        $reply = $this->connection->executeGraphCommand('GRAPH.SLOWLOG', $this->name);
        if (!is_array($reply)) {
            return [];
        }

        $logs = [];
        foreach ($reply as $entry) {
            if (!is_array($entry) || count($entry) < 4) {
                continue;
            }

            $timestamp = new DateTimeImmutable('@' . (int) $entry[0]);
            $logs[] = [
                'timestamp' => $timestamp,
                'command' => (string) $entry[1],
                'query' => (string) $entry[2],
                'took' => (float) $entry[3],
            ];
        }

        return $logs;
    }

    public function constraintCreate(
        string|ConstraintType $constraintType,
        string|EntityType $entityType,
        string $label,
        string ...$properties
    ): mixed {
        $arguments = CommandBuilder::constraintArguments(
            'CREATE',
            $this->normalizeConstraintType($constraintType),
            $this->normalizeConstraintEntityType($entityType),
            $label,
            $properties
        );
        $action = array_shift($arguments);
        return $this->connection->executeGlobalCommand(
            'GRAPH.CONSTRAINT',
            [
                (string) $action,
                $this->name,
                ...$arguments,
            ],
            $this->name
        );
    }

    public function constraintDrop(
        string|ConstraintType $constraintType,
        string|EntityType $entityType,
        string $label,
        string ...$properties
    ): mixed {
        $arguments = CommandBuilder::constraintArguments(
            'DROP',
            $this->normalizeConstraintType($constraintType),
            $this->normalizeConstraintEntityType($entityType),
            $label,
            $properties
        );
        $action = array_shift($arguments);
        return $this->connection->executeGlobalCommand(
            'GRAPH.CONSTRAINT',
            [
                (string) $action,
                $this->name,
                ...$arguments,
            ],
            $this->name
        );
    }

    public function createTypedIndex(
        string|IndexType $indexType,
        string|EntityType $entityType,
        string $label,
        array $properties,
        ?array $options = null
    ): QueryResult {
        $normalizedEntityType = $this->normalizeIndexEntityType($entityType);
        $pattern = $normalizedEntityType === 'NODE' ? "(e:{$label})" : "()-[e:{$label}]->()";
        $normalizedIndexTypeValue = $this->normalizeIndexType($indexType);
        $normalizedIndexType = $normalizedIndexTypeValue === 'RANGE' ? '' : $normalizedIndexTypeValue . ' ';
        $query = "CREATE {$normalizedIndexType}INDEX FOR {$pattern} ON (" .
            implode(', ', array_map(static fn (string $property): string => "e.{$property}", $properties)) .
            ')';

        if ($options !== null && $options !== []) {
            $optionPairs = [];
            foreach ($options as $key => $value) {
                if (is_string($value)) {
                    $optionPairs[] = "{$key}:'{$value}'";
                } elseif (is_bool($value)) {
                    $optionPairs[] = "{$key}:" . ($value ? 'true' : 'false');
                } else {
                    $optionPairs[] = "{$key}:{$value}";
                }
            }
            $query .= ' OPTIONS {' . implode(', ', $optionPairs) . '}';
        }

        return $this->query($query);
    }

    public function createNodeRangeIndex(string $label, string ...$properties): QueryResult
    {
        return $this->createTypedIndex('RANGE', 'NODE', $label, $properties);
    }

    public function createNodeFulltextIndex(string $label, string ...$properties): QueryResult
    {
        return $this->createTypedIndex('FULLTEXT', 'NODE', $label, $properties);
    }

    public function createNodeVectorIndex(
        string $label,
        int $dimension = 0,
        string $similarityFunction = 'euclidean',
        string ...$properties
    ): QueryResult {
        return $this->createTypedIndex(
            'VECTOR',
            'NODE',
            $label,
            $properties,
            ['dimension' => $dimension, 'similarityFunction' => $similarityFunction]
        );
    }

    public function createEdgeRangeIndex(string $label, string ...$properties): QueryResult
    {
        return $this->createTypedIndex('RANGE', 'EDGE', $label, $properties);
    }

    public function createEdgeFulltextIndex(string $label, string ...$properties): QueryResult
    {
        return $this->createTypedIndex('FULLTEXT', 'EDGE', $label, $properties);
    }

    public function createEdgeVectorIndex(
        string $label,
        int $dimension = 0,
        string $similarityFunction = 'euclidean',
        string ...$properties
    ): QueryResult {
        return $this->createTypedIndex(
            'VECTOR',
            'EDGE',
            $label,
            $properties,
            ['dimension' => $dimension, 'similarityFunction' => $similarityFunction]
        );
    }

    public function dropTypedIndex(string|IndexType $indexType, string|EntityType $entityType, string $label, string $attribute): QueryResult
    {
        $normalizedEntityType = $this->normalizeIndexEntityType($entityType);
        $pattern = $normalizedEntityType === 'NODE' ? "(e:{$label})" : "()-[e:{$label}]->()";
        $normalizedIndexTypeValue = $this->normalizeIndexType($indexType);
        $normalizedIndexType = $normalizedIndexTypeValue === 'RANGE' ? '' : $normalizedIndexTypeValue . ' ';
        $query = "DROP {$normalizedIndexType}INDEX FOR {$pattern} ON (e.{$attribute})";
        return $this->query($query);
    }

    public function dropNodeRangeIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('RANGE', 'NODE', $label, $attribute);
    }

    public function dropNodeFulltextIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('FULLTEXT', 'NODE', $label, $attribute);
    }

    public function dropNodeVectorIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('VECTOR', 'NODE', $label, $attribute);
    }

    public function dropEdgeRangeIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('RANGE', 'EDGE', $label, $attribute);
    }

    public function dropEdgeFulltextIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('FULLTEXT', 'EDGE', $label, $attribute);
    }

    public function dropEdgeVectorIndex(string $label, string $attribute): QueryResult
    {
        return $this->dropTypedIndex('VECTOR', 'EDGE', $label, $attribute);
    }

    private function parseReply(mixed $reply): QueryResult
    {
        if (!is_array($reply)) {
            throw new CommandException(
                'Failed to parse graph query reply: expected an array, got ' . get_debug_type($reply)
            );
        }

        $parser = new QueryReplyParser(
            fn (int $id): ?string => $this->resolveLabel($id),
            fn (int $id): ?string => $this->resolveRelationshipType($id),
            fn (int $id): ?string => $this->resolvePropertyKey($id),
        );

        return $parser->parse($reply);
    }

    private function resolveLabel(int $id): ?string
    {
        $this->ensureLabelsLoaded();
        return $this->labels[$id] ?? null;
    }

    private function resolveRelationshipType(int $id): ?string
    {
        $this->ensureRelationshipTypesLoaded();
        return $this->relationshipTypes[$id] ?? null;
    }

    private function resolvePropertyKey(int $id): ?string
    {
        $this->ensurePropertyKeysLoaded();
        return $this->propertyKeys[$id] ?? null;
    }

    private function ensureLabelsLoaded(): void
    {
        if ($this->labelsLoaded || $this->metadataLoading) {
            return;
        }

        $this->metadataLoading = true;

        try {
            try {
                $this->labels = $this->extractFirstColumn($this->roQuery('CALL db.labels()'));
            } catch (CommandException $exception) {
                throw new MetadataException(
                    'Graph query completed successfully, but label metadata could not be loaded: '
                    . $exception->getMessage(),
                    previous: $exception
                );
            }
            $this->labelsLoaded = true;
        } finally {
            $this->metadataLoading = false;
        }
    }

    private function ensureRelationshipTypesLoaded(): void
    {
        if ($this->relationshipTypesLoaded || $this->metadataLoading) {
            return;
        }

        $this->metadataLoading = true;

        try {
            try {
                $this->relationshipTypes = $this->extractFirstColumn($this->roQuery('CALL db.relationshipTypes()'));
            } catch (CommandException $exception) {
                throw new MetadataException(
                    'Graph query completed successfully, but relationship-type metadata could not be loaded: '
                    . $exception->getMessage(),
                    previous: $exception
                );
            }
            $this->relationshipTypesLoaded = true;
        } finally {
            $this->metadataLoading = false;
        }
    }

    private function ensurePropertyKeysLoaded(): void
    {
        if ($this->propertyKeysLoaded || $this->metadataLoading) {
            return;
        }

        $this->metadataLoading = true;

        try {
            try {
                $this->propertyKeys = $this->extractFirstColumn($this->roQuery('CALL db.propertyKeys()'));
            } catch (CommandException $exception) {
                throw new MetadataException(
                    'Graph query completed successfully, but property-key metadata could not be loaded: '
                    . $exception->getMessage(),
                    previous: $exception
                );
            }
            $this->propertyKeysLoaded = true;
        } finally {
            $this->metadataLoading = false;
        }
    }

    /**
     * @return array<int, string>
     */
    private function extractFirstColumn(QueryResult $result): array
    {
        if (!is_array($result->data)) {
            return [];
        }

        $values = [];
        foreach ($result->data as $row) {
            $firstValue = reset($row);
            if ($firstValue !== false || count($row) > 0) {
                $values[] = (string) $firstValue;
            }
        }

        return $values;
    }

    private function normalizeConstraintType(string|ConstraintType $constraintType): string
    {
        $normalized = $constraintType instanceof ConstraintType
            ? $constraintType->value
            : strtoupper($constraintType);

        if (!in_array($normalized, [ConstraintType::MANDATORY->value, ConstraintType::UNIQUE->value], true)) {
            throw new InvalidArgumentException("Unsupported constraint type: {$normalized}");
        }

        return $normalized;
    }

    private function normalizeConstraintEntityType(string|EntityType $entityType): string
    {
        $normalized = $entityType instanceof EntityType
            ? $entityType->value
            : strtoupper($entityType);

        if ($normalized === EntityType::EDGE->value) {
            $normalized = EntityType::RELATIONSHIP->value;
        }

        if (!in_array($normalized, [EntityType::NODE->value, EntityType::RELATIONSHIP->value], true)) {
            throw new InvalidArgumentException("Unsupported constraint entity type: {$normalized}");
        }

        return $normalized;
    }

    private function normalizeIndexEntityType(string|EntityType $entityType): string
    {
        $normalized = $entityType instanceof EntityType
            ? $entityType->value
            : strtoupper($entityType);

        if ($normalized === EntityType::RELATIONSHIP->value) {
            $normalized = EntityType::EDGE->value;
        }

        if (!in_array($normalized, [EntityType::NODE->value, EntityType::EDGE->value], true)) {
            throw new InvalidArgumentException("Unsupported index entity type: {$normalized}");
        }

        return $normalized;
    }

    private function normalizeIndexType(string|IndexType $indexType): string
    {
        $normalized = $indexType instanceof IndexType
            ? $indexType->value
            : strtoupper($indexType);

        if (!in_array($normalized, [IndexType::RANGE->value, IndexType::FULLTEXT->value, IndexType::VECTOR->value], true)) {
            throw new InvalidArgumentException("Unsupported index type: {$normalized}");
        }

        return $normalized;
    }
}
