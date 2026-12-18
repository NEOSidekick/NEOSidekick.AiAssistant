<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\Workspace;
use Neos\ContentRepository\Domain\Service\ConfigurationContentDimensionPresetSource;
use Neos\ContentRepository\Domain\Service\ContentDimensionPresetSourceInterface;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * A successful batch hands the controller the context paths of the pages it changed and that
 * still exist, in the workspace and dimensions written in. The controller builds the review link
 * (`reviewPath`) from them. The pages that changed only because they are below a moved or deleted
 * page are not named: the review adds them itself.
 *
 * The pages exist in English: `/page` with a text and `/page/child`, `/other-page`, and
 * `/old` with `/old/sub`. `/page` and `/page/child` have their own `en_UK` variants in live.
 * `/other-page` also exists in German, because Neos moves a page in every language and refuses
 * the move when the new parent is missing in one. `de` is an independent language, `en_UK` falls
 * back to `en`.
 */
class NodePatchServiceReviewDocumentsTest extends FunctionalTestCase
{
    private const SITE_PATH = '/sites/example';
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const ENGLISH = ['language' => ['en']];
    private const GERMAN = ['language' => ['de']];
    private const BRITISH = ['language' => ['en_UK', 'en']];
    private const CONTENT_DIMENSIONS = [
        'language' => [
            'label' => 'Language',
            'default' => 'de',
            'defaultPreset' => 'de',
            'presets' => [
                'de' => ['label' => 'Deutsch', 'values' => ['de']],
                'en' => ['label' => 'English', 'values' => ['en']],
                'en_UK' => ['label' => 'English (UK)', 'values' => ['en_UK', 'en']],
            ],
        ],
    ];

    protected array $dimensions = ['en', 'en_UK'];
    protected array $siteHosts = ['example.com'];

    /**
     * @var array<string, string> node identifiers by name
     */
    private array $ids = [];

    private ?ContentDimensionPresetSourceInterface $originalPresetSource = null;

    public function setUp(): void
    {
        parent::setUp();

        // The presets the batch is checked against must not depend on the site package of the
        // installation the tests run in.
        $this->originalPresetSource = $this->objectManager->get(ContentDimensionPresetSourceInterface::class);
        $presetSource = new ConfigurationContentDimensionPresetSource();
        $presetSource->setConfiguration(self::CONTENT_DIMENSIONS);
        $this->inject($this->objectManager->get(ContentDimensionResolver::class), 'contentDimensionPresetSource', $presetSource);

        $englishContext = $this->contextFactory->create(['workspaceName' => 'live', 'dimensions' => self::ENGLISH]);
        $britishContext = $this->contextFactory->create([
            'workspaceName' => 'live',
            'dimensions' => self::BRITISH,
            'targetDimensions' => ['language' => 'en_UK'],
        ]);
        $englishSiteNode = $this->rootNode->getNode(self::SITE_PATH)->createVariantForContext($englishContext);

        $pageType = $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE);
        $page = $englishSiteNode->createNode('page', $pageType);
        $pageText = $page->getNode('main')->createNode('text', $this->nodeTypeManager->getNodeType(self::TEXT_NODE_TYPE));
        $pageText->setProperty('text', 'english');
        $child = $page->createNode('child', $pageType);
        $otherPage = $englishSiteNode->createNode('other-page', $pageType);
        $old = $englishSiteNode->createNode('old', $pageType);
        $oldSub = $old->createNode('sub', $pageType);

        $page->createVariantForContext($britishContext);
        $child->createVariantForContext($britishContext);
        $otherPage->createVariantForContext($this->contextFactory->create(['workspaceName' => 'live', 'dimensions' => self::GERMAN]));

        $this->ids = [
            'site' => $englishSiteNode->getIdentifier(),
            'page' => $page->getIdentifier(),
            'page-text' => $pageText->getIdentifier(),
            'child' => $child->getIdentifier(),
            'other-page' => $otherPage->getIdentifier(),
            'old' => $old->getIdentifier(),
            'old-sub' => $oldSub->getIdentifier(),
        ];

        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();
    }

    public function tearDown(): void
    {
        if ($this->originalPresetSource !== null) {
            $this->inject($this->objectManager->get(ContentDimensionResolver::class), 'contentDimensionPresetSource', $this->originalPresetSource);
            $this->originalPresetSource = null;
        }
        parent::tearDown();
    }

    /** @test */
    public function anUpdateNamesThePageOfTheChangedContent(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->ids['page-text'], 'properties' => ['text' => 'changed']]],
            self::ENGLISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->contextPath('/page', 'language=en')], $result->getReviewDocumentContextPaths());
        $this->assertArrayNotHasKey('reviewDocumentContextPaths', $result->jsonSerialize());
    }

    /** @test */
    public function aCreatedPageIsNamedByItsNewAddress(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'createNode', 'positionRelativeToNodeId' => $this->ids['page'], 'nodeType' => self::PAGE_NODE_TYPE, 'position' => 'into', 'properties' => ['title' => 'New']]],
            self::ENGLISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $nodeName = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['results'][0]['createdNodes'][0]['nodeName'];
        $this->assertSame([$this->contextPath('/page/' . $nodeName, 'language=en')], $result->getReviewDocumentContextPaths());
    }

    /** @test */
    public function aVariantAndTheParentVariantItCreatedAreNamedInTheTargetDimensions(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids['child'], 'copyContent' => true]],
            self::GERMAN,
            self::ENGLISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame(
            [$this->contextPath('/page/child', 'language=de'), $this->contextPath('/page', 'language=de')],
            $result->getReviewDocumentContextPaths()
        );
    }

    /**
     * The page below is reported as changed, but the review link names only the moved page.
     *
     * @test
     */
    public function aMovedPageIsNamedByItsNewAddressButNotThePageBelowIt(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'moveNode', 'nodeId' => $this->ids['page'], 'targetNodeId' => $this->ids['other-page'], 'position' => 'into']],
            self::BRITISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->ids['page'], $this->ids['child']], $result->getDocumentNodeIds());
        $this->assertSame([$this->contextPath('/other-page/page', 'language=en_UK,en')], $result->getReviewDocumentContextPaths());
    }

    /**
     * Both pages have their own en_UK variants, which are not yet in the user workspace. The node
     * object of the child page still returns its old path after such a move.
     *
     * @test
     */
    public function aPageBelowAMovedPageThatTheBatchAlsoChangedIsNamedByItsNewAddress(): void
    {
        $result = $this->applyPatches(
            [
                ['operation' => 'updateNode', 'nodeId' => $this->ids['child'], 'properties' => ['title' => 'Child']],
                ['operation' => 'moveNode', 'nodeId' => $this->ids['page'], 'targetNodeId' => $this->ids['other-page'], 'position' => 'into'],
            ],
            self::BRITISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->ids['child'], $this->ids['page']], $result->getDocumentNodeIds());
        $this->assertSame(
            [
                $this->contextPath('/other-page/page/child', 'language=en_UK,en'),
                $this->contextPath('/other-page/page', 'language=en_UK,en'),
            ],
            $result->getReviewDocumentContextPaths()
        );
    }

    /**
     * The pages below do not count toward the limit: 22 pages move, one is named.
     *
     * @test
     */
    public function aMovedPageWithMoreThanTwentyPagesBelowItIsNamed(): void
    {
        $earlier = $this->applyPatches(
            $this->createPagesBelow($this->ids['page'], NodePatchService::MAX_REVIEW_DOCUMENTS + 1),
            self::ENGLISH
        );
        $this->assertTrue($earlier->isSuccess(), json_encode($earlier));
        $createdPageIds = array_map(static fn(array $patchResult): string => $patchResult['createdNodes'][0]->getNodeId(), $earlier->getResults());
        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();

        $result = $this->applyPatches(
            [['operation' => 'moveNode', 'nodeId' => $this->ids['page'], 'targetNodeId' => $this->ids['other-page'], 'position' => 'into']],
            self::ENGLISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->ids['page'], $this->ids['child'], ...$createdPageIds], $result->getDocumentNodeIds());
        $this->assertSame([$this->contextPath('/other-page/page', 'language=en')], $result->getReviewDocumentContextPaths());
    }

    /**
     * The first batch brings both variants into the user workspace, so the move leaves shadow node
     * data with the same identifiers at the old addresses.
     *
     * @test
     */
    public function aMovedPageThatWasChangedInTheWorkspaceBeforeIsNamedByItsNewAddress(): void
    {
        $earlier = $this->applyPatches(
            [
                ['operation' => 'updateNode', 'nodeId' => $this->ids['page'], 'properties' => ['title' => 'Page']],
                ['operation' => 'updateNode', 'nodeId' => $this->ids['child'], 'properties' => ['title' => 'Child']],
            ],
            self::BRITISH
        );
        $this->assertTrue($earlier->isSuccess(), json_encode($earlier));
        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();

        $result = $this->applyPatches(
            [
                ['operation' => 'updateNode', 'nodeId' => $this->ids['child'], 'properties' => ['title' => 'Moved child']],
                ['operation' => 'moveNode', 'nodeId' => $this->ids['page'], 'targetNodeId' => $this->ids['other-page'], 'position' => 'into'],
            ],
            self::BRITISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame(
            [
                $this->contextPath('/other-page/page/child', 'language=en_UK,en'),
                $this->contextPath('/other-page/page', 'language=en_UK,en'),
            ],
            $result->getReviewDocumentContextPaths()
        );
    }

    /** @test */
    public function aDeletedPageAndThePageBelowItAreLeftOut(): void
    {
        $result = $this->applyPatches(
            [
                ['operation' => 'deleteNode', 'nodeId' => $this->ids['old']],
                ['operation' => 'updateNode', 'nodeId' => $this->ids['page-text'], 'properties' => ['text' => 'changed']],
            ],
            self::ENGLISH
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->ids['old'], $this->ids['old-sub'], $this->ids['page']], $result->getDocumentNodeIds());
        $this->assertSame([$this->contextPath('/page', 'language=en')], $result->getReviewDocumentContextPaths());
    }

    /** @test */
    public function nothingIsLeftWhenTheBatchOnlyDeletesPages(): void
    {
        $result = $this->applyPatches([['operation' => 'deleteNode', 'nodeId' => $this->ids['old']]], self::ENGLISH);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([], $result->getReviewDocumentContextPaths());
    }

    /**
     * The deleted page does not count: 21 pages were changed, but only 20 are left.
     *
     * @test
     */
    public function twentyChangedPagesAreAllNamed(): void
    {
        $patches = $this->createPagesBelowOtherPage(NodePatchService::MAX_REVIEW_DOCUMENTS);
        $patches[] = ['operation' => 'deleteNode', 'nodeId' => $this->ids['old-sub']];

        $result = $this->applyPatches($patches, self::ENGLISH);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertCount(21, $result->getDocumentNodeIds());
        $this->assertCount(20, $result->getReviewDocumentContextPaths());
    }

    /**
     * The deleted pages do not count: 21 pages are left. The page below the deleted page is
     * reported as changed, but not named.
     *
     * @test
     */
    public function moreThanTwentyChangedPagesNameNone(): void
    {
        $patches = $this->createPagesBelowOtherPage(NodePatchService::MAX_REVIEW_DOCUMENTS + 1);
        array_unshift($patches, ['operation' => 'deleteNode', 'nodeId' => $this->ids['old']]);

        $result = $this->applyPatches($patches, self::ENGLISH);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertCount(23, $result->getDocumentNodeIds());
        $this->assertSame([], $result->getReviewDocumentContextPaths());
    }

    /**
     * A personal workspace name keeps the capital letters of the user name.
     *
     * @test
     */
    public function theWorkspaceNameKeepsItsCapitalLetters(): void
    {
        $workspaceName = 'user-AnnaMaria' . substr($this->currentUserWorkspace, 5);
        $this->workspaceRepository->add(new Workspace($workspaceName, $this->liveWorkspace));
        $this->persistenceManager->persistAll();

        $result = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->ids['page-text'], 'properties' => ['text' => 'changed']]],
            self::ENGLISH,
            [],
            $workspaceName
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([self::SITE_PATH . '/page@' . $workspaceName . ';language=en'], $result->getReviewDocumentContextPaths());
    }

    /**
     * @return array<int, array<string, mixed>> one createNode patch per page
     */
    private function createPagesBelowOtherPage(int $count): array
    {
        return $this->createPagesBelow($this->ids['other-page'], $count);
    }

    /**
     * @return array<int, array<string, mixed>> one createNode patch per page
     */
    private function createPagesBelow(string $parentNodeId, int $count): array
    {
        return array_fill(0, $count, [
            'operation' => 'createNode',
            'positionRelativeToNodeId' => $parentNodeId,
            'nodeType' => self::PAGE_NODE_TYPE,
            'position' => 'into',
            'properties' => ['title' => 'New'],
        ]);
    }

    private function contextPath(string $pathBelowSite, string $dimensions): string
    {
        return self::SITE_PATH . $pathBelowSite . '@' . $this->currentUserWorkspace . ';' . $dimensions;
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     * @param array<string, array<int, string>> $dimensions
     * @param array<string, array<int, string>> $sourceDimensions
     */
    private function applyPatches(array $patches, array $dimensions, array $sourceDimensions = [], ?string $workspaceName = null): PatchResult
    {
        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $workspaceName ?? $this->currentUserWorkspace,
            $dimensions,
            $sourceDimensions
        );
    }
}
