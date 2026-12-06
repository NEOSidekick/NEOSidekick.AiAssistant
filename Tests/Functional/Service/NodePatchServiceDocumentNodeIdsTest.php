<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * A successful batch names the documents (pages) it changed in `documentNodeIds`, so the chat can
 * tell the Neos UI whether the page the editor looks at has to be reloaded.
 */
class NodePatchServiceDocumentNodeIdsTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const FORBIDDEN_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:ForbiddenContent';

    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com'];

    private string $pageAIdentifier;
    private string $pageAMainIdentifier;
    private string $pageATextIdentifier;
    private string $pageBIdentifier;
    private string $pageBMainIdentifier;
    private string $childIdentifier;
    private string $grandchildIdentifier;

    public function setUp(): void
    {
        parent::setUp();

        $exampleSiteNode = $this->rootNode->getNode('/sites/example');
        $pageA = $exampleSiteNode->createNode('page-a', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $pageA->setProperty('title', 'Page A');
        $pageAText = $pageA->getNode('main')->createNode('text-a', $this->nodeTypeManager->getNodeType(self::TEXT_NODE_TYPE));
        $pageAText->setProperty('text', 'on page A');
        $pageB = $exampleSiteNode->createNode('page-b', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $pageB->setProperty('title', 'Page B');
        $child = $pageA->createNode('child', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $child->setProperty('title', 'Child of A');
        $grandchild = $child->createNode('grandchild', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $grandchild->setProperty('title', 'Grandchild of A');

        $this->pageAIdentifier = $pageA->getIdentifier();
        $this->pageAMainIdentifier = $pageA->getNode('main')->getIdentifier();
        $this->pageATextIdentifier = $pageAText->getIdentifier();
        $this->pageBIdentifier = $pageB->getIdentifier();
        $this->pageBMainIdentifier = $pageB->getNode('main')->getIdentifier();
        $this->childIdentifier = $child->getIdentifier();
        $this->grandchildIdentifier = $grandchild->getIdentifier();

        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();
    }

    /** @test */
    public function contentChangesNameTheirPageOnceInOrder(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageBMainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => 'new']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageAMainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => 'new on A']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->getDocumentNodeIds());
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->jsonSerialize()['documentNodeIds']);
    }

    /** @test */
    public function aPagePropertyChangeNamesThePageItself(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageBIdentifier], $result->getDocumentNodeIds());
    }

    /** @test */
    public function aMoveNamesThePageTheNodeLeftAndThePageItMovedTo(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->pageATextIdentifier, 'targetNodeId' => $this->pageBMainIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->pageBIdentifier], $result->getDocumentNodeIds());
    }

    /** @test */
    public function aDeleteNamesThePageTheNodeWasOn(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->pageATextIdentifier],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier], $result->getDocumentNodeIds());
    }

    /** @test */
    public function deletingAPageNamesItAndEveryPageBelowIt(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->pageAIdentifier],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->pageAIdentifier, $this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());
    }

    /** @test */
    public function movingAPageNamesItAndEveryPageBelowIt(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'moveNode', 'nodeId' => $this->childIdentifier, 'targetNodeId' => $this->pageBIdentifier, 'position' => 'into'],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->childIdentifier, $this->grandchildIdentifier], $result->getDocumentNodeIds());
    }

    /** @test */
    public function aFailedBatchNamesNoPages(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'updateNode', 'nodeId' => '00000000-0000-0000-0000-000000000000', 'properties' => ['text' => 'missing']],
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame([], $result->getDocumentNodeIds());
        $this->assertArrayNotHasKey('documentNodeIds', $result->jsonSerialize());
    }

    /**
     * The first patch writes to page A. The second passes validation and fails inside the transaction
     * (`main` of a RestrictedPage allows no ForbiddenContent, see NodeTypes.PatchApi.yaml), so the write
     * to page A is rolled back.
     *
     * @test
     */
    public function aBatchRolledBackAfterItsFirstWriteNamesNoPages(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->pageAMainIdentifier, 'nodeType' => self::FORBIDDEN_NODE_TYPE, 'position' => 'into', 'properties' => []],
        ]);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertTrue($result->isRollbackPerformed(), 'The batch failed inside the transaction, after its first write');
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertSame([], $result->getDocumentNodeIds());
        $this->assertArrayNotHasKey('documentNodeIds', $result->jsonSerialize());
    }

    /**
     * The service is no singleton, so the test keeps one instance for both batches.
     *
     * @test
     */
    public function aServiceThatAppliesASecondBatchNamesOnlyThePagesOfThatBatch(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $first = $service->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->pageATextIdentifier, 'properties' => ['text' => 'changed']]],
            $this->currentUserWorkspace,
            ['language' => ['de']]
        );
        $this->assertSame([$this->pageAIdentifier], $first->getDocumentNodeIds(), json_encode($first));

        $second = $service->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->pageBIdentifier, 'properties' => ['title' => 'Renamed']]],
            $this->currentUserWorkspace,
            ['language' => ['de']]
        );

        $this->assertTrue($second->isSuccess(), json_encode($second));
        $this->assertSame([$this->pageBIdentifier], $second->getDocumentNodeIds());
    }

    private function applyPatches(array $patches): PatchResult
    {
        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            ['language' => ['de']]
        );
    }
}
