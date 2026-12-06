<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use NEOSidekick\AiAssistant\Service\NodePatchService;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * The agent must never be able to do more than the editor it acts for can do in the Neos UI.
 *
 * Neos 8 has no privilege for moving a node or creating a dimension variant. It checks them only
 * where they happen to call a checked setter: a move to another parent (`Node::setNodeData()`) and
 * a new page variant (`setProperty('uriPathSegment')`) need the edit privilege on that node. The
 * new parent of a move is never checked, and a reorder is not checked at all; the Neos UI limits
 * both in the browser only. These tests pin the rules apply-patches applies:
 *
 * - moveNode needs the edit privilege on the moved node and the create privilege for its node type
 *   on the new parent, and the new parent must be visible in the editor's tree (NodeTreePrivilege).
 * - createVariant needs the edit privilege on the new variant.
 *
 * Sites are no boundary: where the editor has the rights, a node may be moved into another site.
 *
 * The fixture pages and their privilege targets are declared in Configuration/Testing/Policy.yaml.
 */
class NodePatchServiceEditorRightsTest extends FunctionalTestCase
{
    private const RESTRICTED_EDITOR = 'NEOSidekick.AiAssistant:TestingRestrictedEditor';
    private const UNRESTRICTED_EDITOR = 'NEOSidekick.AiAssistant:TestingUnrestrictedEditor';
    private const PAGE_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:RestrictedPage';
    private const TEXT_NODE_TYPE = 'NEOSidekick.AiAssistant.Testing:Text';
    private const GERMAN = ['language' => ['de']];
    private const ENGLISH = ['language' => ['en']];

    protected $testableSecurityEnabled = true;
    protected array $dimensions = ['de', 'en'];
    protected array $siteHosts = ['example.com', 'other.com'];

    /**
     * @var array<string, string> node identifiers by name
     */
    private array $ids = [];

    public function setUp(): void
    {
        parent::setUp();

        // The fixtures include pages no test role may write to
        $this->securityContext->withoutAuthorizationChecks(function (): void {
            $pageType = $this->nodeTypeManager->getNodeType(self::PAGE_NODE_TYPE);
            $textType = $this->nodeTypeManager->getNodeType(self::TEXT_NODE_TYPE);

            // German pages for the move tests, each with one or two texts in `main`
            $exampleSiteNode = $this->rootNode->getNode('/sites/example');
            foreach (['rights-open' => 2, 'rights-locked' => 2, 'rights-no-create' => 2, 'rights-hidden' => 1] as $pageName => $textCount) {
                $page = $exampleSiteNode->createNode($pageName, $pageType);
                $page->setProperty('title', $pageName);
                $this->ids[$pageName] = $page->getIdentifier();
                $this->ids[$pageName . '/main'] = $page->getNode('main')->getIdentifier();
                for ($i = 1; $i <= $textCount; $i++) {
                    // Node names are unique across the pages, so a text can be moved into any of them
                    $text = $page->getNode('main')->createNode($pageName . '-text-' . $i, $textType);
                    $text->setProperty('text', $pageName . ' ' . $i);
                    $this->ids[$pageName . '/text-' . $i] = $text->getIdentifier();
                }
            }

            $otherSitePage = $this->rootNode->getNode('/sites/other')->createNode('rights-other-site', $pageType);
            $otherSitePage->setProperty('title', 'Page of another site');
            $this->ids['rights-other-site/main'] = $otherSitePage->getNode('main')->getIdentifier();

            // English-only pages for the variant tests
            $englishContext = $this->contextFactory->create(['workspaceName' => 'live', 'dimensions' => self::ENGLISH]);
            $englishSiteNode = $exampleSiteNode->createVariantForContext($englishContext);
            foreach (['rights-language-locked', 'rights-language-open'] as $pageName) {
                $page = $englishSiteNode->createNode($pageName, $pageType);
                $page->setProperty('title', $pageName);
                $this->ids[$pageName] = $page->getIdentifier();
            }
        });

        $this->resetContentRepositoryState();
    }

    /**
     * @test
     */
    public function aNodeTheEditorMayNotEditIsNotMoved(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked/text-1', 'rights-open/main');

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertParent('rights-locked/main', 'rights-locked/text-1');
    }

    /**
     * A reorder keeps the node's path, so core does not even touch a checked setter.
     *
     * @test
     */
    public function aNodeTheEditorMayNotEditIsNotReordered(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked/text-2', 'rights-locked/text-1', 'before');

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertSame(
            [$this->ids['rights-locked/text-1'], $this->ids['rights-locked/text-2']],
            $this->getChildIdentifiers('rights-locked/main')
        );
    }

    /**
     * @test
     */
    public function aPageTheEditorMayNotEditIsNotMoved(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-locked', 'rights-open');

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertSame('/sites/example/rights-locked', $this->getNode('rights-locked', self::GERMAN)->getPath());
    }

    /**
     * @test
     */
    public function aNodeIsNotMovedIntoAParentInWhichTheEditorMayNotCreateIt(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-no-create/main');

        $this->assertRefused($result, 'moveNode', 'may not create');
        $this->assertParent('rights-open/main', 'rights-open/text-1');
    }

    /**
     * The Neos UI filters paste targets by the create privilege of the parent, also for a reorder.
     *
     * @test
     */
    public function aNodeIsNotReorderedInAParentInWhichTheEditorMayNotCreateIt(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-no-create/text-2', 'rights-no-create/text-1', 'before');

        $this->assertRefused($result, 'moveNode', 'may not create');
        $this->assertSame(
            [$this->ids['rights-no-create/text-1'], $this->ids['rights-no-create/text-2']],
            $this->getChildIdentifiers('rights-no-create/main')
        );
    }

    /**
     * @test
     */
    public function aNodeIsNotMovedOutOfAPageHiddenFromTheEditorsTree(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-hidden/text-1', 'rights-open/main');

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertParent('rights-hidden/main', 'rights-hidden/text-1');
    }

    /**
     * @test
     */
    public function aNodeIsNotMovedIntoAPageHiddenFromTheEditorsTree(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-hidden/main');

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertParent('rights-open/main', 'rights-open/text-1');
    }

    /**
     * @test
     */
    public function aRefusedMoveRollsBackTheWholeBatch(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            ['operation' => 'updateNode', 'nodeId' => $this->ids['rights-open/text-1'], 'properties' => ['text' => 'changed']],
            $this->movePatch('rights-locked/text-1', 'rights-open/main'),
        ], self::GERMAN);

        $this->assertRefused($result, 'moveNode', 'may not edit');
        $this->assertSame(1, $result->getError()->getPatchIndex());
        $this->assertSame('rights-open 1', $this->getNode('rights-open/text-1', self::GERMAN)->getProperty('text'));
    }

    /**
     * @test
     */
    public function aNodeIsMovedIntoAnotherSiteWhereTheEditorHasTheRights(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->move('rights-open/text-1', 'rights-other-site/main');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->resetContentRepositoryState();
        $this->assertParent('rights-other-site/main', 'rights-open/text-1');
    }

    /**
     * @test
     */
    public function anEditorWithTheRightsMovesNodesOutOfAndIntoTheProtectedPages(): void
    {
        $this->authenticateRoles([self::UNRESTRICTED_EDITOR]);

        $result = $this->applyPatches([
            $this->movePatch('rights-locked/text-1', 'rights-no-create/main'),
            $this->movePatch('rights-hidden/text-1', 'rights-locked/main'),
            $this->movePatch('rights-open/text-1', 'rights-hidden/main'),
            $this->movePatch('rights-no-create/text-2', 'rights-no-create/text-1', 'before'),
        ], self::GERMAN);

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->resetContentRepositoryState();
        $this->assertParent('rights-no-create/main', 'rights-locked/text-1');
        $this->assertParent('rights-locked/main', 'rights-hidden/text-1');
        $this->assertParent('rights-hidden/main', 'rights-open/text-1');
    }

    /**
     * @test
     */
    public function aVariantTheEditorMayNotEditIsNotCreated(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->createVariant('rights-language-locked');

        $this->assertRefused($result, 'createVariant', 'may not edit');
        $this->assertNull($this->getNode('rights-language-locked', self::GERMAN), 'No German variant was left behind');
    }

    /**
     * @test
     */
    public function aVariantTheEditorMayEditIsCreated(): void
    {
        $this->authenticateRoles([self::RESTRICTED_EDITOR]);

        $result = $this->createVariant('rights-language-open');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->resetContentRepositoryState();
        $this->assertNotNull($this->getNode('rights-language-open', self::GERMAN));
    }

    /**
     * @test
     */
    public function anEditorWithTheRightsCreatesTheVariantOfTheLanguageLockedPage(): void
    {
        $this->authenticateRoles([self::UNRESTRICTED_EDITOR]);

        $result = $this->createVariant('rights-language-locked');

        $this->assertTrue($result->isSuccess(), json_encode($result));
        $this->resetContentRepositoryState();
        $this->assertNotNull($this->getNode('rights-language-locked', self::GERMAN));
    }

    private function move(string $nodeName, string $targetNodeName, string $position = 'into'): PatchResult
    {
        return $this->applyPatches([$this->movePatch($nodeName, $targetNodeName, $position)], self::GERMAN);
    }

    /**
     * @return array<string, string>
     */
    private function movePatch(string $nodeName, string $targetNodeName, string $position = 'into'): array
    {
        return [
            'operation' => 'moveNode',
            'nodeId' => $this->ids[$nodeName],
            'targetNodeId' => $this->ids[$targetNodeName],
            'position' => $position,
        ];
    }

    /**
     * Create the German variant of an English-only page.
     */
    private function createVariant(string $nodeName): PatchResult
    {
        return $this->applyPatches(
            [['operation' => 'createVariant', 'nodeId' => $this->ids[$nodeName], 'copyContent' => true]],
            self::GERMAN,
            self::ENGLISH
        );
    }

    /**
     * @param array<int, array<string, mixed>> $patches
     * @param array<string, array<int, string>> $dimensions
     * @param array<string, array<int, string>> $sourceDimensions
     */
    private function applyPatches(array $patches, array $dimensions, array $sourceDimensions = []): PatchResult
    {
        return $this->objectManager->get(NodePatchService::class)->applyPatches(
            $patches,
            $this->currentUserWorkspace,
            $dimensions,
            $sourceDimensions
        );
    }

    /**
     * A refusal names the missing right, rolls the batch back and leaves the content repository
     * state reset, so the following assertions read what is stored.
     */
    private function assertRefused(PatchResult $result, string $operation, string $messagePart): void
    {
        $this->assertFalse($result->isSuccess(), 'Batch should be refused: ' . json_encode($result));
        $this->assertNotNull($result->getError());
        $this->assertSame($operation, $result->getError()->getOperation());
        $this->assertStringContainsString($messagePart, $result->getError()->getMessage());
        $this->assertTrue($result->isRollbackPerformed());

        // Emulates Flow's end-of-request persist: nothing of the refused batch may be written by it
        $this->resetContentRepositoryState();
    }

    private function assertParent(string $expectedParentName, string $nodeName): void
    {
        $this->assertSame(
            $this->ids[$expectedParentName],
            $this->getNode($nodeName, self::GERMAN)->getParent()->getIdentifier()
        );
    }

    /**
     * @return array<int, string>
     */
    private function getChildIdentifiers(string $nodeName): array
    {
        return array_map(
            static fn(NodeInterface $node): string => $node->getIdentifier(),
            $this->getNode($nodeName, self::GERMAN)->getChildNodes()
        );
    }

    /**
     * @param array<string, array<int, string>> $dimensions
     */
    private function getNode(string $nodeName, array $dimensions): ?NodeInterface
    {
        return $this->contextFactory->create([
            'workspaceName' => $this->currentUserWorkspace,
            'dimensions' => $dimensions,
            'targetDimensions' => array_map(static fn(array $values): string => $values[0], $dimensions),
            'invisibleContentShown' => true,
        ])->getNodeByIdentifier($this->ids[$nodeName]);
    }

    private function resetContentRepositoryState(): void
    {
        $this->saveNodesAndTearDownRootNodeAndRepository();
        $this->setUpRootNodeAndRepository();
    }
}
