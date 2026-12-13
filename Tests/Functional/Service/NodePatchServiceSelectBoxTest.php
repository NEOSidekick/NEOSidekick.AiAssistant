<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * apply-patches only writes select-box values the Neos inspector offers the editor (ADR 0004).
 * Neos 8 itself stores any value, so the plugin checks them before the batch runs.
 */
class NodePatchServiceSelectBoxTest extends FunctionalTestCase
{
    private const NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:SelectBoxes';
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Page';

    /**
     * Data sources need the editor's privilege `Neos.Neos:Backend.DataSource`.
     */
    protected $testableSecurityEnabled = true;
    protected array $dimensions = ['de'];
    protected array $siteHosts = ['example.com'];

    private string $nodeIdentifier;
    private string $collectionIdentifier;

    public function setUp(): void
    {
        parent::setUp();

        $page = $this->rootNode->getNode('/sites/example')->createNode('select-page', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $page->setProperty('title', 'Select page');
        $node = $page->getNode('main')->createNode('teaser', $this->nodeTypeManager->getNodeType(self::NODE_TYPE));
        $node->setProperty('layout', 'removed-option');
        $this->nodeIdentifier = $node->getIdentifier();
        $this->collectionIdentifier = $page->getNode('main')->getIdentifier();

        $this->resetContentRepositoryState();
        $this->authenticateRoles(['Neos.Neos:Editor']);
    }

    /** @test */
    public function offeredValuesAreWritten(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'wide', 'columns' => 3, 'ratio' => 2, 'category' => 'cat-teaser'])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
        $node = $this->getNode();
        self::assertSame('wide', $node->getProperty('layout'));
        self::assertSame(3, $node->getProperty('columns'));
        self::assertEquals(2.0, $node->getProperty('ratio'), 'JSON sends 2.0 as 2; the node data may read the stored 2.0 back as 2');
        self::assertSame('cat-teaser', $node->getProperty('category'));
    }

    /** @test */
    public function anEmptyStringClearsANumericSelectBoxThatAllowsIt(): void
    {
        $this->applyPatches([$this->update(['columns' => 3])]);

        $result = $this->applyPatches([$this->update(['columns' => ''])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
        self::assertNull($this->getNode()->getProperty('columns'));
    }

    /** @test */
    public function aLabelIsRefusedWithTheAllowedValues(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'Wide'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
        self::assertStringContainsString('"wide", "narrow"', $result->getError()->getMessage());
        self::assertSame('removed-option', $this->getNode()->getProperty('layout'));
    }

    /** @test */
    public function theCurrentValueDoesNotBlockOtherChanges(): void
    {
        $result = $this->applyPatches([$this->update(['layout' => 'removed-option', 'title' => 'New title'])]);

        self::assertTrue($result->isSuccess(), json_encode($result));
    }

    /** @test */
    public function aDataSourceValueOfAnotherNodeIsRefused(): void
    {
        $result = $this->applyPatches([$this->update(['category' => 'cat-other'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
    }

    /** @test */
    public function editorOnlySelectBoxesAreRefused(): void
    {
        $result = $this->applyPatches([$this->update(['feed' => 'anything'])]);

        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_EDITOR_ONLY', $result->getError()->getCode());
    }

    /** @test */
    public function aNewNodeIsCheckedWithItsParentAndMayKeepItsDefault(): void
    {
        $result = $this->applyPatches([[
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $this->collectionIdentifier,
            'position' => 'into',
            'nodeType' => self::NODE_TYPE,
            'properties' => ['layout' => 'legacy', 'category' => 'cat-main'],
        ]]);
        self::assertTrue($result->isSuccess(), json_encode($result));

        $result = $this->applyPatches([[
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $this->collectionIdentifier,
            'position' => 'into',
            'nodeType' => self::NODE_TYPE,
            'properties' => ['category' => 'cat-teaser'],
        ]]);
        self::assertFalse($result->isSuccess());
        self::assertSame('SELECT_VALUE_NOT_ALLOWED', $result->getError()->getCode());
    }

    /**
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private function update(array $properties): array
    {
        return ['operation' => 'updateNode', 'nodeId' => $this->nodeIdentifier, 'properties' => $properties];
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches): PatchResult
    {
        $result = $this->objectManager->get(NodePatchService::class)->applyPatches($patches, $this->currentUserWorkspace, ['language' => ['de']]);
        $this->resetContentRepositoryState();

        return $result;
    }

    private function resetContentRepositoryState(): void
    {
        $this->securityContext->withoutAuthorizationChecks(function (): void {
            $this->saveNodesAndTearDownRootNodeAndRepository();
            $this->setUpRootNodeAndRepository();
        });
    }

    private function getNode(): NodeInterface
    {
        $node = $this->contextFactory->create([
            'workspaceName' => $this->currentUserWorkspace,
            'dimensions' => ['language' => ['de']],
            'targetDimensions' => ['language' => 'de'],
            'invisibleContentShown' => true,
        ])->getNodeByIdentifier($this->nodeIdentifier);
        self::assertInstanceOf(NodeInterface::class, $node);

        return $node;
    }
}
