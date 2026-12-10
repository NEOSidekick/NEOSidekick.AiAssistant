<?php

namespace NEOSidekick\AiAssistant\Tests\Functional\Service;

use NEOSidekick\AiAssistant\Service\WorkspaceReviewPathBuilder;
use NEOSidekick\AiAssistant\Tests\Functional\FunctionalTestCase;

/**
 * `reviewPath` of the apply-patches answer: path and query of the workspace review page, filtered
 * to the pages a batch changed.
 */
class WorkspaceReviewPathBuilderTest extends FunctionalTestCase
{
    private const WORKSPACE_NAME = 'user-AnnaMaria';
    private const PAGE_CONTEXT_PATH = '/sites/example/page@user-AnnaMaria;language=en_UK,en';
    private const CHILD_CONTEXT_PATH = '/sites/example/page/child@user-AnnaMaria;language=en_UK,en';

    protected array $siteHosts = ['example.com'];

    /** @test */
    public function thePathOpensTheReviewOfTheWorkspaceFilteredToEveryPage(): void
    {
        $reviewPath = $this->objectManager->get(WorkspaceReviewPathBuilder::class)->build(
            self::WORKSPACE_NAME,
            [self::PAGE_CONTEXT_PATH, self::CHILD_CONTEXT_PATH],
            $this->createControllerContextForDomain('example.com')->getUriBuilder()
        );

        $this->assertStringStartsWith('/neos/management/workspaces/show?', $reviewPath);
        $this->assertMatchesRegularExpression('/^[\x21-\x7E]+$/', $reviewPath, 'Printable ASCII without spaces');
        $this->assertStringNotContainsString('#', $reviewPath);
        $this->assertStringNotContainsString('\\', $reviewPath);
        $this->assertStringContainsString('=%2Fsites%2Fexample%2Fpage%40user-AnnaMaria%3Blanguage%3Den_UK%2Cen&', $reviewPath, 'Context paths are URL-encoded');

        parse_str(parse_url($reviewPath, PHP_URL_QUERY), $query);
        $this->assertSame(
            [
                'moduleArguments' => [
                    'workspace' => ['__identity' => self::WORKSPACE_NAME],
                    'documents' => [self::PAGE_CONTEXT_PATH, self::CHILD_CONTEXT_PATH],
                ],
            ],
            $query,
            'The workspace and every page, and nothing else: no action and no presentation'
        );
    }

    /** @test */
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
