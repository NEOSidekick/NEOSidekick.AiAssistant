<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\Dimension\ConfigurationBasedContentDimensionSource;
use Neos\ContentRepository\Core\Dimension\ContentDimensionSourceInterface;
use Neos\ContentRepository\Core\DimensionSpace\ContentDimensionZookeeper;
use Neos\ContentRepository\Core\DimensionSpace\InterDimensionalVariationGraph;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Configuration\ConfigurationManager;
use Neos\Neos\Domain\Model\Site;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\ContentRepositoryProvider;
use NEOSidekick\AiAssistant\Service\DocumentNodeListExtractor;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Service\NodeTreeExtractor;
use NEOSidekick\AiAssistant\Service\SearchNodesExtractor;
use NEOSidekick\AiAssistant\Service\SiteService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Every service of the agent API takes its dimensions through the ContentDimensionResolver: a
 * named value is used with its fallback chain, dimensions that are not named get the most general
 * dimension space point, and dimensions the site does not have are refused before anything is read
 * or written.
 *
 * The page `page` with a text exists in the primary language only; the site also exists in the most
 * general language. Where the distribution configures a language specialization, `general-page`
 * exists in its generalization only.
 *
 * The site `endefault` (host endefault.com) has `language: en` as its default dimension space point
 * (Configuration/Testing/Settings.yaml), and the page `en-page` with a text in that language.
 */
class ContentDimensionValidationTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';

    protected array $siteHosts = ['example.com', 'endefault.com'];

    private NodeAggregateId $pageId;
    private NodeAggregateId $textId;
    private ?NodeAggregateId $generalPageId = null;
    private ?NodeAggregateId $englishPageId = null;
    private ?NodeAggregateId $englishTextId = null;
    private ?NodePatchService $patchService = null;

    protected function setUpContentInLive(): void
    {
        if ($this->languageDimensionId() === null) {
            $this->markTestSkipped('This test needs a language dimension.');
        }
        $site = $this->getNodeByPath('/sites/example');

        $this->pageId = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $this->primaryLanguage(), ['title' => 'Page', 'uriPathSegment' => 'page'], 'page');
        $mainId = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $this->pageId)->aggregateId;
        $this->textId = $this->createNode($mainId, self::TEXT_NODE_TYPE, $this->primaryLanguage(), ['text' => 'colour and flavour']);

        $mostGeneralLanguage = $this->mostGeneralLanguage();
        if ($mostGeneralLanguage !== $this->primaryLanguage()) {
            $this->createLanguageVariant($site, $mostGeneralLanguage);
        }

        if ($this->contentRepository->getVariationGraph()->getDimensionSpacePoints()->contains($this->dimensionSpacePoint('en'))) {
            $englishSite = $this->getNodeByPath('/sites/endefault', 'live', $this->primaryLanguage());
            if ($this->primaryLanguage() !== 'en') {
                $this->createLanguageVariant($englishSite, 'en');
            }
            $this->englishPageId = $this->createNode($englishSite->aggregateId, self::PAGE_NODE_TYPE, 'en', ['title' => 'English', 'uriPathSegment' => 'en-page'], 'en-page');
            $englishMainId = $this->subgraph('live', 'en')->findNodeByPath(NodeName::fromString('main'), $this->englishPageId)->aggregateId;
            $this->englishTextId = $this->createNode($englishMainId, self::TEXT_NODE_TYPE, 'en', ['text' => 'only in the English default']);
        }

        [$generalization, $specialization] = $this->findSpecializationPair();
        if ($generalization !== null) {
            $generalSite = $this->getNodeByPath('/sites/example', 'live', $generalization);
            if ($generalSite === null) {
                $this->createLanguageVariant($site, $generalization);
                $generalSite = $this->getNodeByPath('/sites/example', 'live', $generalization);
            }
            $this->generalPageId = $this->createNode($generalSite->aggregateId, self::PAGE_NODE_TYPE, $generalization, ['title' => 'General', 'uriPathSegment' => 'general-page'], 'general-page');
        }
    }

    #[Test]
    public function aPatchInAnUnknownLanguageIsRefusedWithoutWriting(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->textId->value, 'properties' => ['text' => 'español']]],
            [$this->languageDimensionId()->value => ['es']]
        );

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isRollbackPerformed(), 'Refused before anything is written');
        $this->assertStringContainsString('["es"] is not a configured preset of the "language" dimension', $result->getError()->getMessage());
        $this->assertSame('colour and flavour', $this->findNode($this->textId, $this->primaryLanguage())->getProperty('text'));
    }

    /**
     * The read endpoints have always accepted a value given as a plain string instead of a list.
     */
    #[Test]
    public function aPageIsReadInALanguageNamedAsAString(): void
    {
        $tree = $this->objectManager->get(NodeTreeExtractor::class)->extract(
            $this->pageId->value,
            $this->currentUserWorkspace,
            [$this->languageDimensionId()->value => $this->primaryLanguage()]
        );

        $this->assertSame([$this->languageDimensionId()->value => [$this->primaryLanguage()]], $tree['dimensions']);
        $this->assertSame($this->primaryLanguage(), $tree['contentLanguage']);
        $this->assertSame($this->pageId->value, $tree['rootNode']['id']);
    }

    #[Test]
    public function theSourceDimensionsOfAVariantAreCheckedAsWell(): void
    {
        $result = $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->pageId->value, 'copyContent' => true]],
            [$this->languageDimensionId()->value => [$this->secondaryLanguage()]],
            [$this->languageDimensionId()->value => ['es']]
        );

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('["es"] is not a configured preset of the "language" dimension', $result->getError()->getMessage());
        $this->assertNull($this->findNode($this->pageId, $this->secondaryLanguage()));
    }

    /**
     * Sitegeist.LostInTranslation is configured with `options.translationStrategy: sync` on a
     * dimension value.
     */
    #[Test]
    public function aPatchInASyncLanguageIsRefusedWithoutWriting(): void
    {
        $mostGeneralLanguage = $this->mostGeneralLanguage();
        if ($mostGeneralLanguage === $this->primaryLanguage()) {
            $this->markTestSkipped('This test needs a primary language that is not the most general one.');
        }
        $this->markPrimaryLanguageAsSyncLanguage();

        $result = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->textId->value, 'properties' => ['text' => 'changed']]],
            [$this->languageDimensionId()->value => [$this->primaryLanguage()]]
        );

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isRollbackPerformed(), 'Refused before anything is written');
        $this->assertStringContainsString(sprintf('Not applied: language "%s" is a sync preset.', $this->primaryLanguage()), $result->getError()->getMessage());
        $this->assertStringContainsString(
            sprintf('Make the change in language "%1$s" instead (dimensions {"language":["%1$s"]})', $mostGeneralLanguage),
            $result->getError()->getMessage()
        );
        $this->assertSame('colour and flavour', $this->findNode($this->textId, $this->primaryLanguage())->getProperty('text'));
    }

    #[Test]
    public function aPageIsReadThroughTheFallbackAndTheResultNamesTheFallbackChain(): void
    {
        [$generalization, $specialization] = $this->findSpecializationPair();
        if ($generalization === null) {
            $this->markTestSkipped('This test needs a language dimension with a specialization (fallback) pair.');
        }

        $tree = $this->objectManager->get(NodeTreeExtractor::class)->extract(
            $this->generalPageId->value,
            $this->currentUserWorkspace,
            [$this->languageDimensionId()->value => [$specialization]]
        );

        $this->assertSame([$this->languageDimensionId()->value => [$specialization, $generalization]], $tree['dimensions']);
        $this->assertSame($this->generalPageId->value, $tree['rootNode']['id'], 'The page shows through in the specialization');
    }

    #[Test]
    public function readingAPageInAnUnknownLanguageIsRefused(): void
    {
        $this->expectException(InvalidContentDimensionsException::class);
        $this->expectExceptionMessage('["es"] is not a configured preset of the "language" dimension');

        $this->objectManager->get(NodeTreeExtractor::class)->extract($this->pageId->value, $this->currentUserWorkspace, [$this->languageDimensionId()->value => ['es']]);
    }

    #[Test]
    public function theDocumentListNamesTheDefaultDimensionsWhenNoneWereRequested(): void
    {
        $result = $this->objectManager->get(DocumentNodeListExtractor::class)->extract(
            workspace: $this->currentUserWorkspace,
            siteNodeName: 'example'
        );

        $this->assertSame([$this->languageDimensionId()->value => [$this->mostGeneralLanguage()]], $result['dimensions']);
        $this->assertSame($this->mostGeneralLanguage(), $result['contentLanguage']);
        $this->assertArrayNotHasKey('contentDimensions', $result);
    }

    #[Test]
    public function theReadEndpointsUseTheDefaultOfTheRequestedSite(): void
    {
        $this->requireEnglishDefaultSite();
        $language = $this->languageDimensionId()->value;

        $list = $this->objectManager->get(DocumentNodeListExtractor::class)->extract(
            workspace: $this->currentUserWorkspace,
            siteNodeName: 'endefault',
            includeContentDimensions: true
        );
        $this->assertSame([$language => ['en']], $list['dimensions']);
        $this->assertSame('en', $list['contentDimensions'][$language]['defaultPreset']);
        $this->assertContains($this->englishPageId->value, array_column($list['documents'], 'identifier'));

        $tree = $this->objectManager->get(NodeTreeExtractor::class)->extract(
            $this->englishPageId->value,
            $this->currentUserWorkspace,
            [],
            requestHost: 'endefault.com'
        );
        $this->assertSame([$language => ['en']], $tree['dimensions']);
        $this->assertSame($this->englishPageId->value, $tree['rootNode']['id']);

        $search = $this->objectManager->get(SearchNodesExtractor::class)->search('English default', $this->currentUserWorkspace, requestHost: 'endefault.com');
        $this->assertSame([$language => ['en']], $search['dimensions']);
        $this->assertSame(1, $search['resultCount']);
    }

    #[Test]
    public function applyPatchesWithoutDimensionsWritesIntoTheDefaultOfTheRequestSite(): void
    {
        $this->requireEnglishDefaultSite();
        $patches = [['operation' => 'updateNode', 'nodeId' => $this->englishTextId->value, 'properties' => ['text' => 'changed']]];

        $withoutSite = $this->applyPatches($patches, []);
        $this->assertFalse($withoutSite->isSuccess(), 'Without a site the patch is applied in the most general language, where the text does not exist');

        $site = $this->objectManager->get(SiteService::class)->findSiteOfRequest(null, 'endefault.com');
        $result = $this->applyPatches($patches, [], [], $site);

        $this->assertTrue($result->isSuccess(), $result->getError()?->getMessage() ?? '');
        $this->assertSame('changed', $this->findNode($this->englishTextId, 'en')->getProperty('text'));
    }

    #[Test]
    public function withoutASiteTheMostGeneralDimensionSpacePointIsTheDefault(): void
    {
        $this->requireEnglishDefaultSite();

        $exampleSiteId = $this->getNodeByPath('/sites/example')->aggregateId->value;
        $tree = $this->objectManager->get(NodeTreeExtractor::class)->extract($exampleSiteId, $this->currentUserWorkspace, [], requestHost: null);
        $this->assertSame([$this->languageDimensionId()->value => [$this->mostGeneralLanguage()]], $tree['dimensions']);
        $this->assertSame([$this->languageDimensionId()->value => ['en']], $this->objectManager->get(DocumentNodeListExtractor::class)->extract(
            workspace: $this->currentUserWorkspace,
            siteNodeName: 'endefault'
        )['dimensions'], 'The named site has its own default');
    }

    #[Test]
    public function theDocumentListDescribesTheContentDimensionsOnRequest(): void
    {
        $result = $this->objectManager->get(DocumentNodeListExtractor::class)->extract(
            workspace: $this->currentUserWorkspace,
            dimensions: [$this->languageDimensionId()->value => [$this->primaryLanguage()]],
            siteNodeName: 'example',
            includeContentDimensions: true
        );

        $language = $result['contentDimensions'][$this->languageDimensionId()->value];
        $this->assertSame($this->mostGeneralLanguage(), $language['defaultPreset']);
        $this->assertSame([$this->primaryLanguage()], $language['presets'][$this->primaryLanguage()]['values']);
        $this->assertFalse($language['presets'][$this->primaryLanguage()]['sync']);
        [$generalization, $specialization] = $this->findSpecializationPair();
        if ($generalization !== null) {
            $this->assertSame([$specialization, $generalization], $language['presets'][$specialization]['values']);
        }
    }

    #[Test]
    public function aSearchStaysInTheRequestedLanguage(): void
    {
        $extractor = $this->objectManager->get(SearchNodesExtractor::class);
        $primary = [$this->languageDimensionId()->value => [$this->primaryLanguage()]];

        $inPrimaryLanguage = $extractor->search('flavour', $this->currentUserWorkspace, $primary);
        $this->assertSame($primary, $inPrimaryLanguage['dimensions']);
        $this->assertSame(1, $inPrimaryLanguage['resultCount']);

        if ($this->mostGeneralLanguage() !== $this->primaryLanguage()) {
            $default = $extractor->search('flavour', $this->currentUserWorkspace);
            $this->assertSame([$this->languageDimensionId()->value => [$this->mostGeneralLanguage()]], $default['dimensions']);
            $this->assertSame(0, $default['resultCount'], 'The text exists in the primary language only');
        }
    }

    #[Test]
    public function aSearchInAnUnknownLanguageIsRefused(): void
    {
        $this->expectException(InvalidContentDimensionsException::class);

        $this->objectManager->get(SearchNodesExtractor::class)->search('flavour', $this->currentUserWorkspace, [$this->languageDimensionId()->value => ['es']]);
    }

    private function requireEnglishDefaultSite(): void
    {
        if ($this->englishPageId === null || $this->mostGeneralLanguage() === 'en') {
            $this->markTestSkipped('This test needs a language value "en" that is not the most general one.');
        }
    }

    private function markPrimaryLanguageAsSyncLanguage(): void
    {
        $contentRepositoryId = $this->objectManager->get(ContentRepositoryProvider::class)->getContentRepositoryId()->value;
        $configuration = $this->objectManager->get(ConfigurationManager::class)->getConfiguration(
            ConfigurationManager::CONFIGURATION_TYPE_SETTINGS,
            'Neos.ContentRepositoryRegistry.contentRepositories.' . $contentRepositoryId . '.contentDimensions'
        );
        $configuration[$this->languageDimensionId()->value]['values'][$this->primaryLanguage()]['options']['translationStrategy'] = 'sync';
        $contentDimensionSource = new ConfigurationBasedContentDimensionSource($configuration);

        $resolver = new class ($contentDimensionSource) extends ContentDimensionResolver {
            public function __construct(private readonly ContentDimensionSourceInterface $source)
            {
            }

            protected function getContentDimensionSource(): ContentDimensionSourceInterface
            {
                return $this->source;
            }

            protected function getVariationGraph(): InterDimensionalVariationGraph
            {
                return new InterDimensionalVariationGraph($this->source, new ContentDimensionZookeeper($this->source));
            }
        };

        $this->inject($this->patchService(), 'contentDimensionResolver', $resolver);
    }

    private function mostGeneralLanguage(): string
    {
        $rootGeneralizations = $this->contentRepository->getVariationGraph()->getRootGeneralizations();

        return (string)reset($rootGeneralizations)->getCoordinate($this->languageDimensionId());
    }

    /**
     * @return array{0: ?string, 1: ?string} generalization and specialization
     */
    private function findSpecializationPair(): array
    {
        $dimension = $this->contentRepository->getContentDimensionSource()->getDimension($this->languageDimensionId());
        foreach ($dimension->values as $value) {
            $generalization = $dimension->getGeneralization($value);
            if ($generalization !== null && $generalization->specializationDepth->value === 0) {
                return [$generalization->value, $value->value];
            }
        }

        return [null, null];
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(NodeAggregateId $parentId, string $nodeType, string $language, array $properties, ?string $nodeName = null): NodeAggregateId
    {
        $nodeId = NodeAggregateId::create();
        $command = CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($language)),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        );
        $this->contentRepository->handle($nodeName === null ? $command : $command->withNodeName(NodeName::fromString($nodeName)));

        return $nodeId;
    }

    private function findNode(NodeAggregateId $nodeId, string $language): ?Node
    {
        return $this->subgraph($this->currentUserWorkspace, $language)->findNodeById($nodeId);
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     * @param array<string, mixed> $dimensions
     * @param array<string, mixed> $sourceDimensions
     * @param Site|null $site
     */
    private function applyPatches(array $patches, array $dimensions, array $sourceDimensions = [], ?Site $site = null): PatchResult
    {
        return $this->patchService()->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            $dimensions,
            false,
            $sourceDimensions,
            $site
        );
    }

    /**
     * NodePatchService is a prototype: the test keeps one instance, so a replaced dependency stays.
     */
    private function patchService(): NodePatchService
    {
        return $this->patchService ??= $this->objectManager->get(NodePatchService::class);
    }
}
