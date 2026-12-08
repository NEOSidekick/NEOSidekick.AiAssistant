<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * createVariant creates a page in the requested dimensions from the source dimensions, like
 * "Create empty" / "Create and copy" of the Neos dimension switcher.
 *
 * Uses the distribution's language specialization pair (e.g. de_CH falls back to de) and a language
 * independent of both (e.g. en); skips when the hosting distribution configures none.
 *
 * - `page` exists in the independent language only, with `page-text` and `page-container` (holding
 *   `page-container-text`) in its `main`; below it `child` with `child-text`.
 * - `fallback-page` exists in the generalization only, with `fallback-text`; the specialization shows
 *   it through the fallback. It has a peer variant in the independent language.
 */
class NodePatchServiceCreateVariantTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const CONTAINER_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Container';

    protected array $siteHosts = ['example.com'];

    /**
     * @var array<string, string> language values by role: independent, generalization, specialization
     */
    private array $languages = [];

    /**
     * @var array<string, NodeAggregateId> node aggregate ids by node name
     */
    private array $ids = [];

    protected function setUpContentInLive(): void
    {
        [$generalization, $specialization] = $this->findSpecializationPair();
        if ($generalization === null) {
            $this->markTestSkipped('This test needs a language dimension with a specialization (fallback) pair.');
        }
        $independent = $this->primaryLanguage() !== $generalization ? $this->primaryLanguage() : $this->secondaryLanguage();
        $this->languages = ['independent' => $independent, 'generalization' => $generalization, 'specialization' => $specialization];

        $site = $this->getNodeByPath('/sites/example');
        foreach ([$independent, $generalization] as $language) {
            if (!$site->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->dimensionSpacePoint($language))) {
                $this->createLanguageVariant($site, $language);
            }
        }

        $this->ids['page'] = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $independent, ['title' => 'Page', 'uriPathSegment' => 'page']);
        $pageMainId = $this->mainOf('page', $independent);
        $this->ids['page-text'] = $this->createNode($pageMainId, self::TEXT_NODE_TYPE, $independent, ['text' => 'page text']);
        $this->ids['page-container'] = $this->createNode($pageMainId, self::CONTAINER_NODE_TYPE, $independent);
        $this->ids['page-container-text'] = $this->createNode($this->ids['page-container'], self::TEXT_NODE_TYPE, $independent, ['text' => 'container text']);
        $this->ids['child'] = $this->createNode($this->ids['page'], self::PAGE_NODE_TYPE, $independent, ['title' => 'Child', 'uriPathSegment' => 'child']);
        $this->ids['child-text'] = $this->createNode($this->mainOf('child', $independent), self::TEXT_NODE_TYPE, $independent, ['text' => 'child text']);

        $this->ids['fallback-page'] = $this->createNode($site->aggregateId, self::PAGE_NODE_TYPE, $generalization, ['title' => 'Fallback', 'uriPathSegment' => 'fallback']);
        $this->ids['fallback-text'] = $this->createNode($this->mainOf('fallback-page', $generalization), self::TEXT_NODE_TYPE, $generalization, ['text' => 'general text']);
        $this->createLanguageVariant($this->subgraph('live', $generalization)->findNodeById($this->ids['fallback-page']), $independent);
    }

    #[Test]
    public function aPageIsCopiedIntoAnIndependentLanguageTogetherWithItsMissingParents(): void
    {
        $result = $this->createVariant('child', true, 'generalization', 'independent');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $row = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['results'][0];
        $this->assertSame('createVariant', $row['operation']);
        $this->assertSame($this->ids['child']->value, $row['nodeId']);
        $this->assertSame([$this->ids['page']->value], $row['createdParentVariants'], 'The parent page was missing and is created too');

        $texts = ['child' => null, 'child-text' => 'child text', 'page' => null, 'page-text' => 'page text', 'page-container' => null, 'page-container-text' => 'container text'];
        foreach ($texts as $nodeName => $text) {
            $node = $this->findNode($nodeName, 'generalization');
            $this->assertNotNull($node, $nodeName . ' exists in the target language');
            $this->assertOrigin('generalization', $node, $nodeName);
            if ($text !== null) {
                $this->assertSame($text, $node->getProperty('text'));
            }
        }
        $this->assertOrigin('independent', $this->findNode('child-text', 'independent'), 'child-text');

        $update = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->ids['child-text']->value, 'properties' => ['text' => 'changed']]],
            'generalization'
        );
        $this->assertTrue($update->isSuccess(), json_encode($update));
        $this->assertSame('changed', $this->findNode('child-text', 'generalization')->getProperty('text'));
        $this->assertSame('child text', $this->findNode('child-text', 'independent')->getProperty('text'));
    }

    #[Test]
    public function theChangedPagesNameTheVariantAndEveryParentVariantItCreated(): void
    {
        $result = $this->createVariant('child', true, 'generalization', 'independent');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertSame([$this->ids['child']->value, $this->ids['page']->value], $result->getDocumentNodeIds());
    }

    #[Test]
    public function anEmptyVariantHasItsCollectionsButNoContent(): void
    {
        $result = $this->createVariant('page', false, 'generalization', 'independent');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertOrigin('generalization', $this->findNode('page', 'generalization'), 'page');
        $main = $this->subgraph($this->currentUserWorkspace, $this->languages['generalization'])->findNodeByPath(NodeName::fromString('main'), $this->ids['page']);
        $this->assertNotNull($main, 'The auto-created collection exists');
        $this->assertNull($this->findNode('page-text', 'generalization'), 'The content was not copied');
        $this->assertNull($this->findNode('child', 'generalization'), 'Child pages are not created');
    }

    #[Test]
    public function aPageShownThroughAFallbackGetsItsOwnVariantThatCanBeChanged(): void
    {
        $result = $this->createVariant('fallback-page', true, 'specialization', 'generalization');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertOrigin('specialization', $this->findNode('fallback-page', 'specialization'), 'fallback-page');
        $this->assertOrigin('specialization', $this->findNode('fallback-text', 'specialization'), 'fallback-text');

        $update = $this->applyPatches(
            [['operation' => 'updateNode', 'nodeId' => $this->ids['fallback-text']->value, 'properties' => ['text' => 'special text']]],
            'specialization'
        );
        $this->assertTrue($update->isSuccess(), json_encode($update));
        $this->assertSame('special text', $this->findNode('fallback-text', 'specialization')->getProperty('text'));
        $this->assertSame('general text', $this->findNode('fallback-text', 'generalization')->getProperty('text'));
    }

    /**
     * Unlike on Neos 8, an empty variant in a specialization keeps showing the content of the
     * generalization: the content is related to the page's node aggregate, not to one variant.
     */
    #[Test]
    public function anEmptyVariantOfAFallbackPageKeepsShowingTheFallbackContent(): void
    {
        $result = $this->createVariant('fallback-page', false, 'specialization', 'generalization');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertOrigin('specialization', $this->findNode('fallback-page', 'specialization'), 'fallback-page');
        $this->assertOrigin('generalization', $this->findNode('fallback-text', 'specialization'), 'fallback-text');
    }

    #[Test]
    public function aVariantThatAlreadyExistsIsNotCreatedAgain(): void
    {
        $this->assertTrue($this->createVariant('page', true, 'generalization', 'independent')->isSuccess());

        $result = $this->createVariant('page', true, 'generalization', 'independent');

        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('already has its own variant in the requested dimensions', $result->getError()->getMessage());
    }

    /**
     * @return array<string, array{string, string, ?string, string}>
     */
    public static function refusedVariants(): array
    {
        return [
            'a content element' => ['page-text', 'generalization', 'independent', 'is not a page'],
            'a page missing in the source dimensions' => ['page', 'generalization', 'specialization', 'does not exist in the source dimensions'],
            'no source dimensions' => ['page', 'generalization', null, 'createVariant needs "sourceDimensions"'],
            'a fallback page from another language than the one it is shown from' => ['fallback-page', 'specialization', 'independent', 'is shown in the requested dimensions through a dimension fallback from'],
        ];
    }

    #[Test]
    #[DataProvider('refusedVariants')]
    public function invalidVariantsAreRefusedWithoutWriting(string $nodeName, string $target, ?string $source, string $expectedMessage): void
    {
        $result = $this->createVariant($nodeName, true, $target, $source);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertStringContainsString($expectedMessage, $result->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'));
        $this->assertOrigin('generalization', $this->findNode('fallback-page', 'specialization'), 'fallback-page');
    }

    #[Test]
    public function createVariantCannotBeCombinedWithOtherOperations(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => true],
            ['operation' => 'updateNode', 'nodeId' => $this->ids['page-text']->value, 'properties' => ['text' => 'changed']],
        ], 'generalization', 'independent');

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isRollbackPerformed(), 'Refused before anything is written');
        $this->assertStringContainsString('createVariant cannot be combined with other operations', $result->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'));
    }

    #[Test]
    public function aBatchWithARefusedVariantCreatesNoneOfItsVariants(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => true],
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page-text']->value, 'copyContent' => true],
        ], 'generalization', 'independent');

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertStringContainsString('is not a page', $result->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'), 'The valid patch before it was not executed');
    }

    #[Test]
    public function aBatchCreatesTheVariantOfANodeOnce(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => true],
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => false],
        ], 'generalization', 'independent');

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertStringContainsString('creates the variant of node "' . $this->ids['page']->value . '" again, patch 0 already does', $result->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'));
    }

    #[Test]
    public function aPageIsNotCreatedAgainAfterAnEarlierPatchCreatedItAsAParent(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'createVariant', 'nodeId' => $this->ids['child']->value, 'copyContent' => false],
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => true],
        ], 'generalization', 'independent');

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertStringContainsString('Patch 0 creates the variant of node "' . $this->ids['page']->value . '" as a parent page already', $result->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'));
    }

    #[Test]
    public function aParentCreatedByAnEarlierPatchIsNotCreatedAgain(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => false],
            ['operation' => 'createVariant', 'nodeId' => $this->ids['child']->value, 'copyContent' => true],
        ], 'generalization', 'independent');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $rows = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['results'];
        $this->assertArrayNotHasKey('createdParentVariants', $rows[1], 'The parent page exists by the time the child is created');
        $this->assertOrigin('generalization', $this->findNode('child-text', 'generalization'), 'child-text');
        $this->assertNull($this->findNode('page-text', 'generalization'));
    }

    #[Test]
    public function aDryRunChecksTheVariantWithoutCreatingIt(): void
    {
        $valid = $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids['page']->value, 'copyContent' => true]],
            'generalization',
            'independent',
            true
        );
        $invalid = $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids['page-text']->value, 'copyContent' => true]],
            'generalization',
            'independent',
            true
        );

        $this->assertTrue($valid->isSuccess(), json_encode($valid));
        $this->assertFalse($invalid->isSuccess(), json_encode($invalid));
        $this->assertStringContainsString('is not a page', $invalid->getError()->getMessage());
        $this->assertNull($this->findNode('page', 'generalization'));
    }

    private function createVariant(string $nodeName, bool $copyContent, string $target, ?string $source): PatchResult
    {
        return $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids[$nodeName]->value, 'copyContent' => $copyContent]],
            $target,
            $source
        );
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches, string $target, ?string $source = null, bool $dryRun = false): PatchResult
    {
        $dimensionName = $this->languageDimensionId()->value;

        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            [$dimensionName => [$this->languages[$target]]],
            $dryRun,
            $source === null ? [] : [$dimensionName => [$this->languages[$source]]]
        );
    }

    private function assertOrigin(string $language, ?Node $node, string $nodeName): void
    {
        $this->assertNotNull($node, $nodeName . ' exists');
        $this->assertTrue(
            $node->originDimensionSpacePoint->toDimensionSpacePoint()->equals($this->dimensionSpacePoint($this->languages[$language])),
            sprintf('%s originates in %s, not in %s', $nodeName, $node->originDimensionSpacePoint->toJson(), $this->languages[$language])
        );
    }

    private function findNode(string $nodeName, string $language): ?Node
    {
        return $this->subgraph($this->currentUserWorkspace, $this->languages[$language])->findNodeById($this->ids[$nodeName]);
    }

    private function mainOf(string $pageName, string $language): NodeAggregateId
    {
        return $this->subgraph('live', $language)->findNodeByPath(NodeName::fromString('main'), $this->ids[$pageName])->aggregateId;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(NodeAggregateId $parentId, string $nodeType, string $language, array $properties = []): NodeAggregateId
    {
        $nodeId = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::forLive(),
            $nodeId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint($language)),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        ));

        return $nodeId;
    }

    /**
     * @return array{0: ?string, 1: ?string} [generalization, specialization] language values
     */
    private function findSpecializationPair(): array
    {
        $dimensionId = $this->languageDimensionId();
        if ($dimensionId === null) {
            return [null, null];
        }
        $dimension = $this->contentRepository->getContentDimensionSource()->getDimension($dimensionId);
        foreach ($dimension->values as $value) {
            $generalization = $dimension->getGeneralization($value);
            if ($generalization !== null && $generalization->specializationDepth->value === 0) {
                return [$generalization->value, $value->value];
            }
        }

        return [null, null];
    }
}
