<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Repository\ContentDimensionRepository;
use Neos\ContentRepository\Domain\Service\ConfigurationContentDimensionPresetSource;
use Neos\ContentRepository\Domain\Service\ContentDimensionPresetSourceInterface;
use Neos\Flow\Configuration\ConfigurationManager;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * On a site without content dimensions the context path of a changed page ends with the
 * workspace name.
 */
class NodePatchServiceReviewDocumentsWithoutDimensionsTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';

    protected array $siteHosts = ['example.com'];

    private string $pageIdentifier = '';
    private ?ContentDimensionPresetSourceInterface $originalPresetSource = null;

    public function setUp(): void
    {
        // Before the site is created, so that no node gets the default language of the test configuration.
        $objectManager = self::$bootstrap->getObjectManager();
        $objectManager->get(ContentDimensionRepository::class)->setDimensionsConfiguration([]);
        $this->originalPresetSource = $objectManager->get(ContentDimensionPresetSourceInterface::class);
        $presetSource = new ConfigurationContentDimensionPresetSource();
        $presetSource->setConfiguration([]);
        $this->inject($objectManager->get(ContentDimensionResolver::class), 'contentDimensionPresetSource', $presetSource);

        parent::setUp();

        $page = $this->rootNode->getNode('/sites/example')->createNode('page', $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE));
        $this->pageIdentifier = $page->getIdentifier();

        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();
    }

    public function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $objectManager = self::$bootstrap->getObjectManager();
            $objectManager->get(ContentDimensionRepository::class)->setDimensionsConfiguration(
                $objectManager->get(ConfigurationManager::class)->getConfiguration(
                    ConfigurationManager::CONFIGURATION_TYPE_SETTINGS,
                    'Neos.ContentRepository.contentDimensions'
                )
            );
            if ($this->originalPresetSource !== null) {
                $this->inject($objectManager->get(ContentDimensionResolver::class), 'contentDimensionPresetSource', $this->originalPresetSource);
                $this->originalPresetSource = null;
            }
        }
    }

    /** @test */
    public function theContextPathOfAChangedPageHasNoDimensions(): void
    {
        $result = $this->objectManager->get(NodePatchService::class)->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->pageIdentifier, 'properties' => ['title' => 'Renamed']]],
            $this->currentUserWorkspace,
            []
        );

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame(['/sites/example/page@' . $this->currentUserWorkspace], $result->getReviewDocumentContextPaths());
    }
}
