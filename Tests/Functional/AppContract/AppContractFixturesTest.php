<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\AppContract;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use NEOSidekick\AiAssistant\Controller\DocumentNodeListApiController;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Service\PropertyNormalizer;
use NEOSidekick\AiAssistant\Service\WorkspaceResolver;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;

/**
 * The responses the assistant app reads are pinned by the JSON fixtures in Tests/Fixtures/AppContract.
 * The app keeps copies of them and runs its parsers against them, so a response must keep the
 * shape of its fixture: the same keys and the same JSON types. Values (ids, timestamps) differ.
 *
 * Objects whose keys are data (dimension and preset names, node properties) are not compared key
 * by key, see MAPS and FREE_OBJECTS. A list element is compared with the fixture element at the
 * same position, or with the last one; a list the fixture shows empty must be empty, one it shows
 * with elements must have some.
 */
class AppContractFixturesTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';

    /** Each value has the shape of the fixture's first value. */
    private const MAPS = ['contentDimensions', 'contentDimensions.*.presets'];

    /** Any JSON object. */
    private const FREE_OBJECTS = ['dimensions', 'documents.*.properties', 'results.*.createdNodes.*.properties'];

    /** Keys a fixture object shows that a response may leave out. */
    private const OPTIONAL_KEYS = ['contentDimensions.*.presets.*' => ['constraints']];

    protected array $siteHosts = ['example.com'];

    private string $pageIdentifier;
    private string $textIdentifier;
    private string $mainIdentifier;

    protected function setUpContentInLive(): void
    {
        $site = $this->getNodeByPath('/sites/example');
        $this->assertNotNull($site);
        $pageId = $this->createNode(WorkspaceName::forLive(), $site->aggregateId, self::PAGE_NODE_TYPE, ['title' => 'About us', 'uriPathSegment' => 'about'], 'about');
        $mainId = $this->subgraph()->findNodeByPath(NodeName::fromString('main'), $pageId)?->aggregateId;
        $this->assertNotNull($mainId);
        $this->pageIdentifier = $pageId->value;
        $this->mainIdentifier = $mainId->value;
        $this->textIdentifier = $this->createNode(WorkspaceName::forLive(), $mainId, self::TEXT_NODE_TYPE, ['text' => '<p>Our team</p>'])->value;
    }

    #[Test]
    public function anAppliedBatchHasTheShapeOfItsFixture(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->textIdentifier, 'properties' => ['text' => '<p>Our people</p>']],
            ['operation' => 'createNode', 'positionRelativeToNodeId' => $this->mainIdentifier, 'nodeType' => self::TEXT_NODE_TYPE, 'position' => 'into', 'properties' => ['text' => '<p>New paragraph</p>']],
        ]);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->assertMatchesFixture('apply-patches-success', $result);
    }

    /**
     * The second patch passes validation and fails while it is executed, forced through the
     * property normalizer of the service.
     */
    #[Test]
    public function aBatchThatFailsAfterItsFirstWriteHasTheShapeOfItsFixture(): void
    {
        $service = $this->objectManager->get(NodePatchService::class);
        $this->replaceDependency($service, 'propertyNormalizer', new class extends PropertyNormalizer {
            private int $calls = 0;

            public function normalizeProperties(array $properties, NodeType $nodeType): array
            {
                if (++$this->calls > 1) {
                    throw new \RuntimeException('Normalizing failed');
                }

                return parent::normalizeProperties($properties, $nodeType);
            }
        });

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->textIdentifier, 'properties' => ['text' => '<p>Our people</p>']],
            ['operation' => 'updateNode', 'nodeId' => $this->pageIdentifier, 'properties' => ['title' => 'About']],
        ], $service);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertSame(1, $result->getAppliedPatchCount());
        $this->assertMatchesFixture('apply-patches-partial-failure', $result);
    }

    #[Test]
    public function aBatchRefusedBeforeExecutionHasTheShapeOfItsFixture(): void
    {
        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->textIdentifier, 'properties' => ['text' => '<p>Our people</p>']],
            ['operation' => 'updateNode', 'nodeId' => '00000000-0000-4000-8000-000000000000', 'properties' => ['text' => 'missing']],
        ]);

        $this->assertFalse($result->isSuccess(), json_encode($result));
        $this->assertMatchesFixture('apply-patches-validation-failure', $result);
    }

    /**
     * The site and "about" are published, "team" exists only in the user workspace.
     */
    #[Test]
    public function theDocumentListHasTheShapeOfItsFixture(): void
    {
        $site = $this->getNodeByPath('/sites/example');
        $this->createNode(WorkspaceName::fromString($this->currentUserWorkspace), $site->aggregateId, self::PAGE_NODE_TYPE, ['title' => 'Team', 'uriPathSegment' => 'team'], 'team');
        $controller = $this->objectManager->get(DocumentNodeListApiController::class);
        // The fixture workspace belongs to no user; which workspace a caller gets is WorkspaceAccessTest's subject
        $workspaceResolver = $this->createMock(WorkspaceResolver::class);
        $workspaceResolver->method('resolveForReading')->willReturn($this->currentUserWorkspace);
        $properties = [
            'request' => ActionRequest::fromHttpRequest(new ServerRequest('GET', 'https://example.com/neosidekick/api/document-nodes')),
            'response' => new ActionResponse(),
            'workspaceResolver' => $workspaceResolver,
        ];
        foreach ($properties as $name => $value) {
            (new ReflectionProperty(DocumentNodeListApiController::class, $name))->setValue($controller, $value);
        }

        $language = $this->primaryLanguage();
        $body = $controller->listAction(
            dimensions: json_encode($language === null ? new \stdClass() : [$this->languageDimensionId()->value => [$language]], JSON_THROW_ON_ERROR),
            depth: 1,
            includeContentDimensions: true
        );

        $documentList = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['example', 'about', 'team'], array_map(static fn (array $document) => basename($document['path']), $documentList['documents'] ?? []), $body);
        $this->assertMatchesFixture('document-nodes', $documentList);
    }

    private function assertMatchesFixture(string $fixtureName, mixed $actual): void
    {
        $fixture = json_decode(
            (string)file_get_contents(__DIR__ . '/../../Fixtures/AppContract/' . $fixtureName . '.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $actual = json_decode(json_encode($actual, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $this->assertShape($fixture, $actual, '', $fixtureName . ': ' . json_encode($actual, JSON_PRETTY_PRINT));
    }

    private function assertShape(mixed $fixture, mixed $actual, string $path, string $context): void
    {
        $label = sprintf('At "%s" of %s', $path, $context);
        if ($this->pathMatches($path, self::FREE_OBJECTS)) {
            $this->assertIsArray($actual, $label);
            return;
        }
        if ($this->pathMatches($path, self::MAPS)) {
            $this->assertIsArray($actual, $label);
            foreach ($actual as $key => $value) {
                $this->assertShape(reset($fixture), $value, $this->childPath($path, (string)$key), $context);
            }
            return;
        }
        if (!is_array($fixture)) {
            $this->assertSame(get_debug_type($fixture), get_debug_type($actual), $label);
            return;
        }
        $this->assertIsArray($actual, $label);
        if (array_is_list($fixture) && $fixture !== []) {
            $this->assertTrue(array_is_list($actual), $label);
            $this->assertNotEmpty($actual, $label . ' (the fixture shows elements)');
            foreach ($actual as $index => $element) {
                $this->assertShape($fixture[min($index, count($fixture) - 1)], $element, $this->childPath($path, (string)$index), $context);
            }
            return;
        }
        if ($fixture === []) {
            $this->assertSame([], $actual, $label);
            return;
        }
        $optionalKeys = [];
        foreach (self::OPTIONAL_KEYS as $pattern => $keys) {
            if ($this->pathMatches($path, [$pattern])) {
                $optionalKeys = $keys;
            }
        }
        $missing = array_diff(array_keys($fixture), array_keys($actual), $optionalKeys);
        $unexpected = array_diff(array_keys($actual), array_keys($fixture));
        $this->assertSame([[], []], [array_values($missing), array_values($unexpected)], $label . ' (missing and unexpected keys)');
        foreach ($actual as $key => $value) {
            $this->assertShape($fixture[$key], $value, $this->childPath($path, (string)$key), $context);
        }
    }

    /**
     * @param array<int, string> $patterns
     */
    private function pathMatches(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match('/^' . str_replace('\*', '[^.]+', preg_quote($pattern, '/')) . '$/', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private function childPath(string $path, string $key): string
    {
        return $path === '' ? $key : $path . '.' . $key;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createNode(WorkspaceName $workspaceName, NodeAggregateId $parentId, string $nodeType, array $properties, ?string $nodeName = null): NodeAggregateId
    {
        $nodeAggregateId = NodeAggregateId::create();
        $command = CreateNodeAggregateWithNode::create(
            $workspaceName,
            $nodeAggregateId,
            NodeTypeName::fromString($nodeType),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $parentId,
            initialPropertyValues: PropertyValuesToWrite::fromArray($properties)
        );
        $this->contentRepository->handle($nodeName === null ? $command : $command->withNodeName(NodeName::fromString($nodeName)));

        return $nodeAggregateId;
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     */
    private function applyPatches(array $patches, ?NodePatchService $service = null): PatchResult
    {
        $language = $this->primaryLanguage();

        return ($service ?? $this->objectManager->get(NodePatchService::class))->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            $language === null ? [] : [$this->languageDimensionId()->value => [$language]]
        );
    }
}
