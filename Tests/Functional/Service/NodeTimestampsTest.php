<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeModification\Dto\PropertyValuesToWrite;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeName;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use NEOSidekick\AiAssistant\Service\DocumentNodeListExtractor;
use NEOSidekick\AiAssistant\Service\SearchNodesExtractor;
use NEOSidekick\AiAssistant\Tests\Functional\Fixtures\AdjustableClockFactory;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The document list and the node search pass on the three timestamps the content repository
 * stores for a node, and the document list can be sorted by one of them.
 *
 * The content repository's clock is set for every step (Europe/Vienna), so the test does not depend
 * on when it runs. The site is created in live on 2020-01-01 10:00. In the user workspace:
 *
 * - `first`: created 2024-03-01 10:00, changed 2024-03-02 11:00, published 2026-09-01 12:31
 * - `third`: created 2025-08-01 10:00, changed 2026-09-01 12:30, published 2026-09-01 12:31
 * - `second`: created 2026-05-01 10:00, never published
 *
 * Tree order: `example` (the site), `first`, `third`, `second`.
 */
class NodeTimestampsTest extends FunctionalTestCase
{
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Page';

    protected array $siteHosts = ['example.com'];

    /**
     * @var array<string, NodeAggregateId>
     */
    private array $pageIds = [];

    public function setUp(): void
    {
        $this->setClock('2020-01-01 10:00:00');
        parent::setUp();
    }

    public function tearDown(): void
    {
        AdjustableClockFactory::setNow(null);
        parent::tearDown();
    }

    protected function setUpContentInUserWorkspace(): void
    {
        $this->setClock('2024-03-01 10:00:00');
        $this->createPage('first');
        $this->setClock('2024-03-02 11:00:00');
        $this->setNodeProperties($this->findPage('first'), ['title' => 'Page first'], $this->currentUserWorkspace);
        $this->setClock('2025-08-01 10:00:00');
        $this->createPage('third');
        $this->setClock('2026-09-01 12:30:00');
        $this->setNodeProperties($this->findPage('third'), ['title' => 'Page third'], $this->currentUserWorkspace);
        $this->setClock('2026-09-01 12:31:00');
        $this->publishUserWorkspaceToLive();
        $this->setClock('2026-05-01 10:00:00');
        $this->createPage('second');
    }

    #[Test]
    public function everyDocumentCarriesTheTimestampsTheContentRepositoryStoresForIt(): void
    {
        $documents = $this->documentsByName($this->extract());

        self::assertSame(
            [
                'creationDateTime' => '2024-03-01T10:00:00+01:00',
                'lastModificationDateTime' => '2024-03-02T11:00:00+01:00',
                'lastPublicationDateTime' => '2026-09-01T12:31:00+02:00',
            ],
            $this->timestampsOf($documents['first'])
        );
        self::assertSame(
            '2026-09-01T12:30:00+02:00',
            $documents['third']['lastModificationDateTime'],
            'the offset is the one in effect at that moment, here summer time'
        );
        self::assertSame('2020-01-01T10:00:00+01:00', $documents['example']['lastPublicationDateTime'], 'Content created in live is published when it is created');
    }

    #[Test]
    public function aDocumentThatWasNeverPublishedHasNoPublicationTimestamp(): void
    {
        $document = $this->documentsByName($this->extract())['second'];

        self::assertArrayHasKey('lastPublicationDateTime', $document);
        self::assertNull($document['lastPublicationDateTime']);
        self::assertSame('2026-05-01T10:00:00+02:00', $document['creationDateTime']);
        self::assertSame('2026-05-01T10:00:00+02:00', $document['lastModificationDateTime'], 'A node that was never changed was last changed when it was created');
    }

    #[Test]
    public function aDocumentWithUnpublishedChangesHasNoPublicationTimestampInTheWorkspace(): void
    {
        $this->setClock('2026-10-01 09:00:00');
        $this->setNodeProperties($this->findPage('first'), ['title' => 'Page first, changed'], $this->currentUserWorkspace);

        $inWorkspace = $this->documentsByName($this->extract())['first'];
        self::assertSame('2026-10-01T09:00:00+02:00', $inWorkspace['lastModificationDateTime']);
        self::assertNull($inWorkspace['lastPublicationDateTime']);

        $inLive = $this->documentsByName($this->extract(workspace: 'live'))['first'];
        self::assertSame('2024-03-02T11:00:00+01:00', $inLive['lastModificationDateTime']);
        self::assertSame('2026-09-01T12:31:00+02:00', $inLive['lastPublicationDateTime']);
    }

    /**
     * Unlike Neos 8, the content repository stores a new creation time for a dimension variant.
     */
    #[Test]
    public function aDimensionVariantCarriesTheTimeItWasCreated(): void
    {
        $language = $this->secondaryLanguage();
        $this->setClock('2026-11-01 10:00:00');
        $this->createLanguageVariant($this->getNodeByPath('/sites/example', $this->currentUserWorkspace), $language, $this->currentUserWorkspace);
        $this->createLanguageVariant($this->findPage('first'), $language, $this->currentUserWorkspace);

        $variant = $this->documentsByName($this->extract(language: $language))['first'];

        self::assertSame('2026-11-01T10:00:00+01:00', $variant['creationDateTime']);
        self::assertSame('2026-11-01T10:00:00+01:00', $variant['lastModificationDateTime']);
        self::assertNull($variant['lastPublicationDateTime']);
    }

    #[Test]
    public function withoutSortByTheDocumentsKeepTreeOrder(): void
    {
        $result = $this->extract();

        self::assertSame(['example', 'first', 'third', 'second'], $this->pageNames($result));
        self::assertArrayNotHasKey('sortBy', $result);
        self::assertArrayNotHasKey('sortDirection', $result);
    }

    #[Test]
    public function sortingByCreationPutsTheNewestDocumentFirstByDefault(): void
    {
        $result = $this->extract(sortBy: 'creationDateTime');

        self::assertSame(['second', 'third', 'first', 'example'], $this->pageNames($result));
        self::assertSame('creationDateTime', $result['sortBy'], 'the response names the applied sorting');
        self::assertSame('desc', $result['sortDirection']);
    }

    #[Test]
    public function sortingAscendingPutsTheOldestDocumentFirst(): void
    {
        $result = $this->extract(sortBy: 'creationDateTime', sortDirection: 'asc');

        self::assertSame(['example', 'first', 'third', 'second'], $this->pageNames($result));
        self::assertSame('asc', $result['sortDirection']);
    }

    #[Test]
    public function sortingByModificationUsesTheModificationTimestamp(): void
    {
        self::assertSame(
            ['third', 'second', 'first', 'example'],
            $this->pageNames($this->extract(sortBy: 'lastModificationDateTime'))
        );
    }

    #[Test]
    public function neverPublishedDocumentsComeLastInBothDirections(): void
    {
        self::assertSame(
            ['first', 'third', 'example', 'second'],
            $this->pageNames($this->extract(sortBy: 'lastPublicationDateTime')),
            '"first" and "third" were published together and keep tree order'
        );
        self::assertSame(
            ['example', 'first', 'third', 'second'],
            $this->pageNames($this->extract(sortBy: 'lastPublicationDateTime', sortDirection: 'asc'))
        );
    }

    #[Test]
    public function anUnknownSortFieldIsRefusedNamingTheAllowedOnes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Cannot sort by "title". Allowed values for sortBy: creationDateTime, lastModificationDateTime, lastPublicationDateTime'
        );

        $this->extract(sortBy: 'title');
    }

    #[Test]
    public function anUnknownSortDirectionIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown sortDirection "newest". Allowed values: asc, desc');

        $this->extract(sortBy: 'creationDateTime', sortDirection: 'newest');
    }

    #[Test]
    public function aSearchHitCarriesTheTimestampsOfTheNodeThatWasFound(): void
    {
        $result = $this->objectManager->get(SearchNodesExtractor::class)->search(
            query: 'Page third',
            workspace: $this->currentUserWorkspace,
            dimensions: $this->dimensions()
        );

        self::assertSame(1, $result['resultCount']);
        self::assertSame(
            [
                'creationDateTime' => '2025-08-01T10:00:00+02:00',
                'lastModificationDateTime' => '2026-09-01T12:30:00+02:00',
                'lastPublicationDateTime' => '2026-09-01T12:31:00+02:00',
            ],
            $this->timestampsOf($result['results'][0])
        );
    }

    private function setClock(string $localTime): void
    {
        AdjustableClockFactory::setNow(new \DateTimeImmutable($localTime, new \DateTimeZone('Europe/Vienna')));
    }

    private function createPage(string $nodeName): void
    {
        $this->pageIds[$nodeName] = NodeAggregateId::create();
        $this->contentRepository->handle(CreateNodeAggregateWithNode::create(
            WorkspaceName::fromString($this->currentUserWorkspace),
            $this->pageIds[$nodeName],
            NodeTypeName::fromString(self::PAGE_NODE_TYPE),
            OriginDimensionSpacePoint::fromDimensionSpacePoint($this->dimensionSpacePoint()),
            $this->getNodeByPath('/sites/example', $this->currentUserWorkspace)->aggregateId,
            initialPropertyValues: PropertyValuesToWrite::fromArray(['title' => 'Page ' . $nodeName, 'uriPathSegment' => $nodeName])
        )->withNodeName(NodeName::fromString($nodeName)));
    }

    private function findPage(string $nodeName): Node
    {
        return $this->subgraph($this->currentUserWorkspace)->findNodeById($this->pageIds[$nodeName]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function dimensions(?string $language = null): array
    {
        $dimensionId = $this->languageDimensionId();

        return $dimensionId === null ? [] : [$dimensionId->value => [$language ?? $this->primaryLanguage()]];
    }

    private function extract(?string $sortBy = null, string $sortDirection = 'desc', ?string $workspace = null, ?string $language = null): array
    {
        return $this->objectManager->get(DocumentNodeListExtractor::class)->extract(
            workspace: $workspace ?? $this->currentUserWorkspace,
            dimensions: $this->dimensions($language),
            siteNodeName: 'example',
            sortBy: $sortBy,
            sortDirection: $sortDirection
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function documentsByName(array $result): array
    {
        return array_combine($this->pageNames($result), $result['documents']);
    }

    /**
     * @return array<int, string>
     */
    private function pageNames(array $result): array
    {
        return array_map(
            static fn(array $document): string => basename($document['path']),
            $result['documents']
        );
    }

    /**
     * @return array<string, string|null>
     */
    private function timestampsOf(array $node): array
    {
        return array_intersect_key($node, array_flip([
            'creationDateTime',
            'lastModificationDateTime',
            'lastPublicationDateTime',
        ]));
    }
}
