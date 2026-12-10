<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use NEOSidekick\AiAssistant\Service\WorkspaceReviewPathBuilder;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * `reviewPath` of the apply-patches answer: path and query of the workspace review page of
 * NEOSidekick.WorkspaceReview, filtered to the pages a batch changed.
 */
class WorkspaceReviewPathBuilderTest extends FunctionalTestCase
{
    private const WORKSPACE_NAME = 'user-annamaria';
    private const PAGE_ADDRESS = '{"contentRepositoryId":"default","workspaceName":"user-annamaria","dimensionSpacePoint":{"language":"en_UK"},"aggregateId":"page"}';
    private const CHILD_ADDRESS = '{"contentRepositoryId":"default","workspaceName":"user-annamaria","dimensionSpacePoint":{},"aggregateId":"child"}';

    protected array $siteHosts = ['example.com'];

    #[Test]
    public function thePathOpensTheReviewOfTheWorkspaceFilteredToEveryPage(): void
    {
        $reviewPath = $this->objectManager->get(WorkspaceReviewPathBuilder::class)->build(
            self::WORKSPACE_NAME,
            [self::PAGE_ADDRESS, self::CHILD_ADDRESS],
            $this->createControllerContextForDomain('example.com')->getUriBuilder()
        );

        $this->assertStringStartsWith('/neos/management/workspace-review?', $reviewPath);
        $this->assertMatchesRegularExpression('/^[\x21-\x7E]+$/', $reviewPath, 'Printable ASCII without spaces');
        $this->assertStringNotContainsString('#', $reviewPath);
        $this->assertStringNotContainsString('\\', $reviewPath);
        $this->assertStringNotContainsString('{', $reviewPath, 'Node addresses are URL-encoded');

        parse_str(parse_url($reviewPath, PHP_URL_QUERY), $query);
        $this->assertSame(
            [
                'moduleArguments' => [
                    '@action' => 'show',
                    'workspace' => self::WORKSPACE_NAME,
                    'documents' => [self::PAGE_ADDRESS, self::CHILD_ADDRESS],
                ],
            ],
            $query,
            'The show action, the workspace and every page, and nothing else: no presentation'
        );
    }

    #[Test]
    public function thereIsNoPathWithoutPages(): void
    {
        $reviewPath = $this->objectManager->get(WorkspaceReviewPathBuilder::class)->build(
            self::WORKSPACE_NAME,
            [],
            $this->createControllerContextForDomain('example.com')->getUriBuilder()
        );

        $this->assertNull($reviewPath);
    }
}
