<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * Some nodes are fixed in the Neos UI: it offers neither "delete" nor "cut" for a site node and
 * for a node created automatically with its parent (`childNodes:` of the parent's node type), and
 * it offers no position next to a site node. Neos 8 itself checks none of this, so apply-patches
 * has to, or the agent could remove a whole site or the `main` collection of a page.
 *
 * The site `example` has the page `fixed` with the auto-created nodes `main` and `intro` and one
 * text in `main`; the site `other` has the page `other-page`.
 */
class NodePatchServiceFixedNodesTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const PAGE_WITH_INTRO_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:PageWithIntro';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';

    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com', 'other.com'];

    /**
     * @var array<string, string> node identifiers by name
     */
    private array $ids = [];

    public function setUp(): void
    {
        parent::setUp();

        $exampleSiteNode = $this->rootNode->getNode('/sites/example');
        $otherSiteNode = $this->rootNode->getNode('/sites/other');

        $page = $exampleSiteNode->createNode('fixed', $this->nodeTypeManager->getNodeType(self::PAGE_WITH_INTRO_NODE_TYPE));
        $page->setProperty('title', 'Fixed');
        $text = $page->getNode('main')->createNode('fixed-text', $this->nodeTypeManager->getNodeType(self::TEXT_NODE_TYPE));
        $text->setProperty('text', 'text');
        $otherPage = $otherSiteNode->createNode('other-page', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $otherPage->setProperty('title', 'Other page');

        $this->ids = [
            'sites' => $this->rootNode->getNode('/sites')->getIdentifier(),
            'site' => $exampleSiteNode->getIdentifier(),
            'other-site' => $otherSiteNode->getIdentifier(),
            'page' => $page->getIdentifier(),
            'main' => $page->getNode('main')->getIdentifier(),
            'intro' => $page->getNode('intro')->getIdentifier(),
            'text' => $text->getIdentifier(),
            'other-page' => $otherPage->getIdentifier(),
            'other-main' => $otherPage->getNode('main')->getIdentifier(),
        ];

        $this->resetContentRepositoryState();
    }

    /**
     * @test
     */
    public function aSiteNodeIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['site']]]);

        $this->assertRefused($result, 'deleteNode', 'is a site node');
        $this->assertNotNull($this->getNode('site'));
        $this->assertNotNull($this->getNode('page'), 'The pages of the site are still there');
    }

    /**
     * @test
     */
    public function aSiteNodeIsNotMoved(): void
    {
        $result = $this->applyPatches([$this->movePatch('site', 'other-site', 'into')]);

        $this->assertRefused($result, 'moveNode', 'is a site node');
        $this->assertSame('/sites/example', $this->getNode('site')->getPath());
    }

    /**
     * @test
     */
    public function theNodeAboveTheSiteNodesIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['sites']]]);

        $this->assertRefused($result, 'deleteNode', 'above the site nodes');
        $this->assertNotNull($this->getNode('site'));
    }

    /**
     * @test
     */
    public function anAutoCreatedNodeIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['intro']]]);

        $this->assertRefused($result, 'deleteNode', 'created automatically');
        $this->assertNotNull($this->getNode('intro'));
    }

    /**
     * @test
     */
    public function anAutoCreatedCollectionIsNotDeleted(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['main']]]);

        $this->assertRefused($result, 'deleteNode', 'created automatically');
        $this->assertNotNull($this->getNode('text'), 'The content of the collection is still there');
    }

    /**
     * @test
     */
    public function anAutoCreatedNodeIsNotMoved(): void
    {
        $result = $this->applyPatches([$this->movePatch('intro', 'main', 'into')]);

        $this->assertRefused($result, 'moveNode', 'created automatically');
        $this->assertSame($this->ids['page'], $this->getNode('intro')->getParent()->getIdentifier());
    }

    /**
     * The page is created in the same batch, so its `intro` is only known as `$page/intro`.
     *
     * @test
     */
    public function anAutoCreatedNodeOfAPageCreatedInTheSameBatchIsNotDeleted(): void
    {
        $result = $this->applyPatches([
            [
                'operation' => 'createNode',
                'positionRelativeToNodeId' => $this->ids['site'],
                'position' => 'into',
                'nodeType' => self::PAGE_WITH_INTRO_NODE_TYPE,
                'properties' => ['title' => 'New page'],
                'ref' => 'page',
            ],
            ['operation' => 'deleteNode', 'nodeId' => '$page/intro'],
        ]);

        $this->assertRefused($result, 'deleteNode', 'created automatically');
        $this->assertCount(1, $this->getNode('site')->getChildNodes('Neos.Neos:Document'), 'The page of the refused batch was not created');
    }

    /**
     * A node next to a site node would lie outside of every site.
     *
     * @test
     */
    public function nothingIsCreatedNextToASiteNode(): void
    {
        $result = $this->applyPatches([[
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $this->ids['site'],
            'position' => 'after',
            'nodeType' => self::PAGE_NODE_TYPE,
            'properties' => ['title' => 'Outside of every site'],
        ]]);

        $this->assertRefused($result, 'createNode', 'outside of every site');
        $this->assertCount(2, $this->getNode('sites')->getChildNodes());
    }

    /**
     * @test
     */
    public function nothingIsMovedNextToASiteNode(): void
    {
        $result = $this->applyPatches([$this->movePatch('page', 'other-site', 'before')]);

        $this->assertRefused($result, 'moveNode', 'outside of every site');
        $this->assertSame('/sites/example/fixed', $this->getNode('page')->getPath());
    }

    /**
     * The rules fix the nodes themselves, not what the editor does with their content or around them.
     *
     * @test
     */
    public function contentOfAnAutoCreatedCollectionIsDeletedAndAPageIsMovedIntoAnotherSiteNode(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'deleteNode', 'nodeId' => $this->ids['text']],
            [
                'operation' => 'createNode',
                'positionRelativeToNodeId' => $this->ids['intro'],
                'position' => 'after',
                'nodeType' => self::PAGE_NODE_TYPE,
                'properties' => ['title' => 'Next to an auto-created node'],
            ],
            $this->movePatch('page', 'other-site', 'into'),
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->resetContentRepositoryState();
        $this->assertNull($this->getNode('text'));
        $this->assertSame('/sites/other/fixed', $this->getNode('page')->getPath());
        $this->assertCount(1, $this->getNode('page')->getChildNodes('Neos.Neos:Document'));
    }

    /**
     * @return array<string, string>
     */
    private function movePatch(string $nodeName, string $targetNodeName, string $position): array
    {
        return [
            'operation' => 'moveNode',
            'nodeId' => $this->ids[$nodeName],
            'targetNodeId' => $this->ids[$targetNodeName],
            'position' => $position,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches): PatchResult
    {
        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            ['language' => ['de']]
        );
    }

    /**
     * These rules are judged before the batch is executed, so a refusal writes nothing. The content
     * repository state is reset, so the following assertions read what is stored.
     */
    private function assertRefused(PatchResult $result, string $operation, string $messagePart): void
    {
        $this->assertFalse($result->isSuccess(), 'Batch should be refused: ' . json_encode($result));
        $this->assertNotNull($result->getError());
        $this->assertSame($operation, $result->getError()->getOperation());
        $this->assertStringContainsString($messagePart, $result->getError()->getMessage());
        $this->assertFalse($result->isRollbackPerformed(), 'Refused before anything is written');

        // Emulates Flow's end-of-request persist: nothing of the refused batch may be written by it
        $this->resetContentRepositoryState();
    }

    private function getNode(string $nodeName): ?NodeInterface
    {
        return $this->contextFactory->create([
            'workspaceName' => $this->currentUserWorkspace,
            'dimensions' => ['language' => ['de']],
            'targetDimensions' => ['language' => 'de'],
            'invisibleContentShown' => true,
        ])->getNodeByIdentifier($this->ids[$nodeName]);
    }

    private function resetContentRepositoryState(): void
    {
        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();
    }
}
