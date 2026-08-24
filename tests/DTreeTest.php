<?php
/**
 * DTreeTest.php - PHPUnit tests for DTree
 *
 * Covers path navigation, insert/move/copy, iterators, and optional HMAC serialization.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
declare(strict_types=1);

use Paheon\MeowBase2\DTree\DTree;
use Paheon\MeowBase2\DTree\DTreeIterator;
use PHPUnit\Framework\TestCase;

final class DTreeTest extends TestCase {

    /** @return array{tree: DTree, nodeA: DTree, nodeB: DTree, nodeB2: DTree, nodeB2X: DTree} */
    private function sampleTree(): array {
        $tree = new DTree();
        $tree->data = 'Root';
        $nodeA = $tree->createNode(['name' => 'A', 'data' => 'Data A']);
        $nodeB = $tree->createNode(['name' => 'B', 'data' => 'Data B']);
        $tree->createNode(['name' => 'C', 'data' => 'Data C']);
        $nodeA->createByPath('A1', ['data' => 'Data A1']);
        $nodeB->createByPath('/A/A2', ['data' => 'Data A2']);
        new DTree('B1', 'Data B1', $nodeB);
        $nodeB2 = new DTree('B2', 'Data B2');
        $nodeB->addNode($nodeB2);
        $nodeB->createNode(['name' => 'B3', 'data' => 'Data B3']);
        $nodeB2X = $nodeB2->createNode(['name' => 'B2X', 'data' => 'Data B2X']);
        new DTree('B2Y', 'Data B2Y', $nodeB2);
        $tree->loadFromArray([
            '/C/C1' => ['data' => 'Data C1'],
            '/D/D1' => ['data' => 'Data D1'],
            'D/D2' => ['data' => 'Data D2'],
        ]);

        return compact('tree', 'nodeA', 'nodeB', 'nodeB2', 'nodeB2X');
    }

    /** @return list<string> */
    private function iteratePaths(DTree $start, bool $global, bool $deepFirst): array {
        $paths = [];
        foreach (new DTreeIterator($start, $global, $deepFirst) as $node) {
            $paths[] = $node->getPath();
        }
        return $paths;
    }

    public function testRootNodeIsEmpty(): void {
        $root = new DTree();

        self::assertTrue($root->isRoot());
        self::assertSame('', (string) $root);
        self::assertSame($root, $root->getRoot());
    }

    public function testConstructorAddsChildToParent(): void {
        $root = new DTree();
        $child = new DTree('alpha', 'payload', $root);

        self::assertSame($child, $root->getChild('alpha'));
        self::assertSame('payload', $child->data);
        self::assertSame('/alpha', $child->getPath());
    }

    public function testCreateNodeAddsChild(): void {
        $root = new DTree();
        $child = $root->createNode(['name' => 'beta', 'data' => 42]);

        self::assertInstanceOf(DTree::class, $child);
        self::assertSame($child, $root->getChild('beta'));
        self::assertSame(42, $child->data);
    }

    public function testAddNodeRejectsDuplicateWhenReplaceIsFalse(): void {
        $root = new DTree();
        $root->createNode(['name' => 'dup', 'data' => 1]);

        self::assertFalse($root->addNode(new DTree('dup', 2), false, false));
        self::assertStringContainsString('already exists', $root->lastError);
        self::assertSame(1, $root->getChild('dup')->data);
    }

    public function testCreateByPathCreatesIntermediateNodes(): void {
        $root = new DTree();
        $leaf = $root->createByPath('/a/b/c', ['data' => 'leaf']);

        self::assertInstanceOf(DTree::class, $leaf);
        self::assertSame('leaf', $leaf->data);
        self::assertSame('/a/b/c', $leaf->getPath());
        self::assertSame($leaf, $root->findByPath('/a/b/c'));
    }

    public function testFindByPathSupportsRelativeAndParentSegments(): void {
        $root = new DTree();
        $root->createByPath('/x/y/z', ['data' => null]);
        $y = $root->findByPath('/x/y');

        self::assertNotNull($y);
        self::assertSame('/x/y', $y->getPath());
        self::assertSame($y, $root->findByPath('x/y/z/..'));
    }

    public function testDelNodeRemovesChild(): void {
        $root = new DTree();
        $root->createNode(['name' => 'remove-me', 'data' => null]);

        self::assertTrue($root->delNode('remove-me'));
        self::assertNull($root->getChild('remove-me'));
        self::assertFalse($root->delNode('missing'));
        self::assertStringContainsString('not found', $root->lastError);
    }

    public function testRenameNodeChangesKey(): void {
        $root = new DTree();
        $root->createNode(['name' => 'old', 'data' => 'value']);

        self::assertTrue($root->renameNode('old', 'new'));
        self::assertNull($root->getChild('old'));
        self::assertSame('value', $root->getChild('new')->data);
    }

    public function testMoveNodeTransfersBetweenParents(): void {
        $root = new DTree();
        $src = $root->createNode(['name' => 'src', 'data' => null]);
        $dst = $root->createNode(['name' => 'dst', 'data' => null]);
        $src->createNode(['name' => 'item', 'data' => 'moved']);

        $moved = $src->moveNode('item', $dst);
        self::assertInstanceOf(DTree::class, $moved);
        self::assertNull($src->getChild('item'));
        self::assertSame($moved, $dst->getChild('item'));
    }

    public function testCopyNodeClonesDataObject(): void {
        $root = new DTree();
        $src = $root->createNode(['name' => 'src', 'data' => null]);
        $dst = $root->createNode(['name' => 'dst', 'data' => null]);
        $object = new stdClass();
        $object->value = 'clone-me';
        $src->createNode(['name' => 'obj', 'data' => $object]);

        $copy = $src->copyNode('obj', $dst, 'obj-copy');
        self::assertInstanceOf(DTree::class, $copy);
        self::assertNotSame($object, $copy->data);
        self::assertSame('clone-me', $copy->data->value);
    }

    public function testLoadFromArrayAndSaveToArrayRoundTrip(): void {
        $root = new DTree();
        $records = [
            '/app/config' => ['data' => ['debug' => true]],
            '/app/modules/auth' => ['data' => 'auth'],
        ];

        $loaded = $root->loadFromArray($records);
        self::assertCount(2, $loaded);

        $saved = $root->saveToArray();
        self::assertArrayHasKey('/app/config', $saved);
        self::assertArrayHasKey('/app/modules/auth', $saved);
        self::assertSame(['debug' => true], $saved['/app/config']['data']);
        self::assertSame('auth', $saved['/app/modules/auth']['data']);
    }

    public function testFindByDataReturnsMatchingNodes(): void {
        $root = new DTree();
        $root->createByPath('/one', ['data' => 'needle']);
        $root->createByPath('/two', ['data' => 'other']);
        $root->createByPath('/three', ['data' => 'needle']);

        $single = $root->findByData('needle', true);
        self::assertInstanceOf(DTree::class, $single);

        $all = $root->findByData('needle');
        self::assertIsArray($all);
        self::assertCount(2, $all);
        self::assertNull($root->findByData('missing'));
    }

    public function testSortNodeOrdersChildren(): void {
        $root = new DTree();
        $root->sort = true;
        $root->createNode(['name' => 'c', 'data' => null]);
        $root->createNode(['name' => 'a', 'data' => null]);
        $root->createNode(['name' => 'b', 'data' => null]);

        $root->sortNode();

        self::assertSame(['a', 'b', 'c'], array_keys($root->children));
    }

    public function testSerializeAndUnserializeWithHmac(): void {
        $root = new DTree();
        $root->createByPath('/secure/value', ['data' => 'secret']);
        $key = 'unit-test-key';

        $serialized = $root->serialize(false, $key);
        $restored = $root->unserialize($serialized, [], $key);

        self::assertInstanceOf(DTree::class, $restored);
        self::assertSame('secret', $restored->findByPath('/secure/value')->data);
    }

    public function testUnserializeRejectsTamperedHash(): void {
        $root = new DTree();
        $root->createNode(['name' => 'x', 'data' => 1]);
        $serialized = $root->serialize(false, 'key');
        $decoded = json_decode($serialized, true);
        self::assertIsArray($decoded);
        $decoded['hash'] = str_repeat('0', strlen((string) $decoded['hash']));
        $tampered = json_encode($decoded);

        self::assertNull($root->unserialize($tampered, [], 'key'));
        self::assertStringContainsString('Hash mismatch', $root->lastError);
    }

    public function testSampleTreeMatchesMeowbaseLayout(): void {
        $sample = $this->sampleTree();

        self::assertSame('/A', $sample['nodeA']->getPath());
        self::assertSame('/B/B2/B2X', $sample['nodeB2X']->getPath());
        self::assertNotNull($sample['tree']->findByPath('/D/D2'));
    }

    public function testIteratorDfsAndBfsProduceDifferentGlobalOrders(): void {
        $tree = $this->sampleTree()['tree'];
        $dfs = $this->iteratePaths($tree, true, true);
        $bfs = $this->iteratePaths($tree, true, false);

        self::assertContains('/B/B2/B2Y', $dfs);
        self::assertContains('/D/D2', $dfs);
        self::assertNotSame($dfs, $bfs);
    }

    public function testIteratorLocalScopeSkipsSiblingBranches(): void {
        $nodeB = $this->sampleTree()['nodeB'];
        $local = $this->iteratePaths($nodeB, false, true);

        self::assertNotContains('/A', $local);
        self::assertContains('/B/B2/B2X', $local);
        self::assertContains('/B/B3', $local);
    }

    public function testDupNodeRequiresDestinationParent(): void {
        $sample = $this->sampleTree();
        $nodeA = $sample['nodeA'];
        $nodeA->createNode(['name' => 'A1', 'data' => 'leaf']);

        $dup = $nodeA->dupNode('A1', $nodeA, 'A1-dup');

        self::assertInstanceOf(DTree::class, $dup);
        self::assertSame($dup, $nodeA->getChild('A1-dup'));
    }
}
