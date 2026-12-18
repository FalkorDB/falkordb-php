<?php

declare(strict_types=1);

namespace FalkorDB\Tests\Unit;
use FalkorDB\Exception\CommandException;
use FalkorDB\Exception\InvalidArgumentException;
use FalkorDB\Exception\MetadataException;
use FalkorDB\Graph\ConstraintType;
use FalkorDB\Graph\EntityType;

use FalkorDB\Graph\Graph;
use FalkorDB\Graph\IndexType;
use FalkorDB\Tests\Unit\Support\RecordingConnectionAdapter;
use FalkorDB\Value\NodeValue;
use PHPUnit\Framework\TestCase;

final class GraphDispatchTest extends TestCase
{
    public function testQueryAndRoQueryBuildExpectedArguments(): void
    {
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static fn (): array => [['Cached execution: 1']]
        );
        $graph = new Graph($adapter, 'social');

        $graph->query('MATCH (n) RETURN n', ['params' => ['name' => 'Alice'], 'TIMEOUT' => 1000]);
        $graph->roQuery('MATCH (n) RETURN n', 500);

        self::assertCount(2, $adapter->graphCalls);

        self::assertSame('GRAPH.QUERY', $adapter->graphCalls[0]['command']);
        self::assertSame(
            ['CYPHER name="Alice" MATCH (n) RETURN n', 'TIMEOUT', '1000', '--compact'],
            $adapter->graphCalls[0]['arguments']
        );

        self::assertSame('GRAPH.RO_QUERY', $adapter->graphCalls[1]['command']);
        self::assertSame(['MATCH (n) RETURN n', 'TIMEOUT', '500', '--compact'], $adapter->graphCalls[1]['arguments']);
    }

    public function testQueryAndRoQueryRejectFalseReplies(): void
    {
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static fn (): false => false
        );
        $graph = new Graph($adapter, 'social');

        try {
            $graph->query('CREATE (:Person)');
            self::fail('Expected query to reject a false server reply');
        } catch (CommandException $exception) {
            self::assertStringContainsString('got bool', $exception->getMessage());
        }

        try {
            $graph->roQuery('MATCH (n) RETURN n');
            self::fail('Expected read-only query to reject a false server reply');
        } catch (CommandException $exception) {
            self::assertStringContainsString('got bool', $exception->getMessage());
        }
    }

    public function testMemoryAndConstraintCommandsHaveCorrectOrdering(): void
    {
        $edgeRsMemoryReply = [
            true, 0,
            true, 0,
            true, 0,
            true, 0,
            true, ['Person', 0],
            true, 0,
            true, 0,
            true, ['KNOWS', 0],
            true, 0,
        ];

        $call = 0;
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static fn (): array => [['ok: 1']],
            globalResponder: static function () use (&$call, $edgeRsMemoryReply): mixed {
                $call++;
                if ($call === 1) {
                    return $edgeRsMemoryReply;
                }

                return 'OK';
            }
        );
        $graph = new Graph($adapter, 'social');

        self::assertSame(
            [
                'total_graph_sz_mb', 0,
                'label_matrices_sz_mb', 0,
                'relation_matrices_sz_mb', 0,
                'amortized_node_block_sz_mb', 0,
                'amortized_node_attributes_by_label_sz_mb', ['Person', 0],
                'amortized_unlabeled_nodes_attributes_sz_mb', 0,
                'amortized_edge_block_sz_mb', 0,
                'amortized_edge_attributes_by_type_sz_mb', ['KNOWS', 0],
                'indices_sz_mb', 0,
            ],
            $graph->memoryUsage(10)
        );
        $graph->constraintCreate(ConstraintType::UNIQUE, EntityType::NODE, 'Person', 'id');
        $graph->constraintDrop(ConstraintType::UNIQUE, EntityType::NODE, 'Person', 'id');

        self::assertCount(3, $adapter->globalCalls);

        self::assertSame('GRAPH.MEMORY', $adapter->globalCalls[0]['command']);
        self::assertSame(['USAGE', 'social', '10'], $adapter->globalCalls[0]['arguments']);
        self::assertSame('social', $adapter->globalCalls[0]['routeKey']);

        self::assertSame('GRAPH.CONSTRAINT', $adapter->globalCalls[1]['command']);
        self::assertSame(
            ['CREATE', 'social', 'UNIQUE', 'NODE', 'Person', 'PROPERTIES', '1', 'id'],
            $adapter->globalCalls[1]['arguments']
        );

        self::assertSame(
            ['DROP', 'social', 'UNIQUE', 'NODE', 'Person', 'PROPERTIES', '1', 'id'],
            $adapter->globalCalls[2]['arguments']
        );
    }

    public function testMetadataIsLoadedOnceAndCached(): void
    {
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static function (string $command, string $graphName, array $arguments): mixed {
                if ($command === 'GRAPH.RO_QUERY') {
                    $query = (string) ($arguments[0] ?? '');

                    if (str_contains($query, 'CALL db.labels()')) {
                        return [
                            [[1, 'label']],
                            [[[2, 'Person']]],
                            ['Cached execution: 1'],
                        ];
                    }

                    if (str_contains($query, 'CALL db.relationshipTypes()')) {
                        return false;
                    }

                    if (str_contains($query, 'CALL db.propertyKeys()')) {
                        return [
                            [[1, 'property']],
                            [[[2, 'name']]],
                            ['Cached execution: 1'],
                        ];
                    }
                }

                if ($command === 'GRAPH.QUERY') {
                    return [
                        [[8, 'n']],
                        [[[8, [1, [0], [[0, 2, 'Alice']]]]]],
                        ['Cached execution: 1'],
                    ];
                }

                return [['Cached execution: 1']];
            }
        );
        $graph = new Graph($adapter, 'social');

        $first = $graph->query('MATCH (n) RETURN n');
        $second = $graph->query('MATCH (n) RETURN n');

        self::assertInstanceOf(NodeValue::class, $first->data[0]['n']);
        self::assertInstanceOf(NodeValue::class, $second->data[0]['n']);

        $metadataQueries = array_filter(
            $adapter->graphCalls,
            static fn (array $call): bool => $call['command'] === 'GRAPH.RO_QUERY'
                && str_starts_with((string) ($call['arguments'][0] ?? ''), 'CALL db.')
        );

        self::assertCount(2, $metadataQueries, 'Node parsing should load only labels and property keys');
    }

    public function testFailedRelationshipMetadataLookupIsRetried(): void
    {
        $relationshipLookups = 0;
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static function (string $command, string $graphName, array $arguments) use (&$relationshipLookups): mixed {
                if ($command === 'GRAPH.RO_QUERY' && str_contains((string) ($arguments[0] ?? ''), 'CALL db.relationshipTypes()')) {
                    $relationshipLookups++;
                    if ($relationshipLookups === 1) {
                        return false;
                    }

                    return [
                        [[1, 'relationship']],
                        [[[2, 'KNOWS']]],
                        ['Cached execution: 1'],
                    ];
                }

                if ($command === 'GRAPH.QUERY') {
                    return [
                        [[8, 'r']],
                        [[[7, [2, 0, 1, 2, []]]]],
                        ['Cached execution: 1'],
                    ];
                }

                return [['Cached execution: 1']];
            }
        );
        $graph = new Graph($adapter, 'social');

        try {
            $graph->query('MATCH ()-[r]->() RETURN r');
            self::fail('Expected the first relationship metadata lookup to fail');
        } catch (MetadataException $exception) {
            self::assertStringContainsString('Graph query completed successfully', $exception->getMessage());
        }

        $result = $graph->query('MATCH ()-[r]->() RETURN r');

        self::assertInstanceOf(\FalkorDB\Value\EdgeValue::class, $result->data[0]['r']);
        self::assertSame('KNOWS', $result->data[0]['r']->relationshipType);
        self::assertSame(2, $relationshipLookups);
    }

    public function testFailedPropertyMetadataIsReportedSeparatelyAndRetried(): void
    {
        $propertyKeyLookups = 0;
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static function (string $command, string $graphName, array $arguments) use (&$propertyKeyLookups): mixed {
                if ($command === 'GRAPH.RO_QUERY' && str_contains((string) ($arguments[0] ?? ''), 'CALL db.labels()')) {
                    return [
                        [[1, 'label']],
                        [[[2, 'Person']]],
                        ['Cached execution: 1'],
                    ];
                }

                if ($command === 'GRAPH.RO_QUERY' && str_contains((string) ($arguments[0] ?? ''), 'CALL db.propertyKeys()')) {
                    $propertyKeyLookups++;
                    if ($propertyKeyLookups === 1) {
                        return false;
                    }

                    return [
                        [[1, 'property']],
                        [[[2, 'name']]],
                        ['Cached execution: 1'],
                    ];
                }

                if ($command === 'GRAPH.QUERY') {
                    return [
                        [[8, 'n']],
                        [[[8, [1, [0], [[0, 2, 'Alice']]]]]],
                        ['Cached execution: 1'],
                    ];
                }

                return [['Cached execution: 1']];
            }
        );
        $graph = new Graph($adapter, 'social');

        try {
            $graph->query('CREATE (n:Person {name: "Alice"}) RETURN n');
            self::fail('Expected property metadata lookup to fail after the query succeeded');
        } catch (MetadataException $exception) {
            self::assertStringContainsString('Graph query completed successfully', $exception->getMessage());
        }

        $result = $graph->query('MATCH (n:Person) RETURN n');

        self::assertSame('Alice', $result->data[0]['n']->properties['name']);
        self::assertSame(2, $propertyKeyLookups);
    }

    public function testCreateTypedIndexUsesGeneratedCypher(): void
    {
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static fn (): array => [['Cached execution: 1']]
        );
        $graph = new Graph($adapter, 'social');

        $graph->createTypedIndex(IndexType::VECTOR, EntityType::EDGE, 'KNOWS', ['embedding'], [
            'dimension' => 32,
            'similarityFunction' => 'euclidean',
        ]);

        $queryCall = $adapter->graphCalls[0] ?? null;
        self::assertNotNull($queryCall);
        self::assertSame('GRAPH.QUERY', $queryCall['command']);

        $query = (string) $queryCall['arguments'][0];
        self::assertStringContainsString('CREATE VECTOR INDEX', $query);
        self::assertStringContainsString('()-[e:KNOWS]->()', $query);
        self::assertStringContainsString('OPTIONS {dimension:32, similarityFunction:\'euclidean\'}', $query);
    }

    public function testRejectsInvalidEnumLikeValuesForConstraintsAndIndexes(): void
    {
        $adapter = new RecordingConnectionAdapter();
        $graph = new Graph($adapter, 'social');

        $this->expectException(InvalidArgumentException::class);
        $graph->constraintCreate('INVALID', 'NODE', 'Person', 'id');
    }

    public function testRejectsInvalidIndexEntityType(): void
    {
        $adapter = new RecordingConnectionAdapter();
        $graph = new Graph($adapter, 'social');

        $this->expectException(InvalidArgumentException::class);
        $graph->createTypedIndex('VECTOR', 'WEIRD', 'KNOWS', ['embedding']);
    }

    public function testEnterpriseOffloadCommandsDispatchAndClearMetadata(): void
    {
        $adapter = new RecordingConnectionAdapter(
            graphResponder: static function (string $command, string $graphName, array $arguments): mixed {
                if ($command === 'GRAPH.STUBINFO') {
                    return [
                        'path', '/tmp/social.graph',
                        'size', '99',
                        'mtime', '1',
                        'atime', '2',
                        'ctime', '3',
                    ];
                }

                if ($command === 'GRAPH.RO_QUERY') {
                    $query = (string) ($arguments[0] ?? '');
                    if (str_contains($query, 'CALL db.labels()')) {
                        return [[[1, 'label']], [[[2, 'Person']]], ['Cached execution: 1']];
                    }
                    if (str_contains($query, 'CALL db.relationshipTypes()')) {
                        return [[[1, 'relationship']], [[[2, 'KNOWS']]], ['Cached execution: 1']];
                    }
                    if (str_contains($query, 'CALL db.propertyKeys()')) {
                        return [[[1, 'property']], [[[2, 'name']]], ['Cached execution: 1']];
                    }
                }

                if ($command === 'GRAPH.QUERY') {
                    return [
                        [[8, 'n']],
                        [[[8, [1, [0], [[0, 2, 'Alice']]]]]],
                        ['Cached execution: 1'],
                    ];
                }

                return 'OK';
            }
        );
        $graph = new Graph($adapter, 'social');

        // Warm metadata cache via node parsing.
        $graph->query('MATCH (n) RETURN n');
        $metadataBefore = count(array_filter(
            $adapter->graphCalls,
            static fn (array $call): bool => $call['command'] === 'GRAPH.RO_QUERY'
                && str_starts_with((string) ($call['arguments'][0] ?? ''), 'CALL db.')
        ));
        self::assertSame(2, $metadataBefore);

        self::assertSame('OK', $graph->offload());
        self::assertSame('OK', $graph->load(true));
        self::assertSame(
            [
                'path' => '/tmp/social.graph',
                'size' => 99,
                'mtime' => 1,
                'atime' => 2,
                'ctime' => 3,
            ],
            $graph->stubInfo()
        );

        self::assertSame('GRAPH.OFFLOAD', $adapter->graphCalls[3]['command']);
        self::assertSame([], $adapter->graphCalls[3]['arguments']);
        self::assertSame('GRAPH.LOAD', $adapter->graphCalls[4]['command']);
        self::assertSame(['FORCE'], $adapter->graphCalls[4]['arguments']);
        self::assertSame('GRAPH.STUBINFO', $adapter->graphCalls[5]['command']);

        // Metadata should reload after offload/load cleared the cache.
        $graph->query('MATCH (n) RETURN n');
        $metadataAfter = count(array_filter(
            $adapter->graphCalls,
            static fn (array $call): bool => $call['command'] === 'GRAPH.RO_QUERY'
                && str_starts_with((string) ($call['arguments'][0] ?? ''), 'CALL db.')
        ));
        self::assertSame(4, $metadataAfter);
    }
}
