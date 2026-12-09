<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\EelHelper;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Neos\Domain\Model\Site;
use NEOSidekick\AiAssistant\EelHelper\NEOSidekickInternalHelper;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use NEOSidekick\AiAssistant\Service\SiteService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The Neos UI 9 store holds no default preset and no fallback chains, so the assistant gets the
 * content dimensions as the document-nodes API describes them, for the site of the backend's host.
 */
class NEOSidekickInternalHelperAssistantContentDimensionsTest extends TestCase
{
    #[Test]
    public function theAssistantGetsTheDimensionsTheApiDescribesForTheSiteOfTheRequest(): void
    {
        $site = new Site('example');
        $description = [
            'language' => [
                'label' => 'Language',
                'defaultPreset' => 'de',
                'presets' => [
                    'de' => ['label' => 'Deutsch', 'values' => ['de'], 'sync' => false],
                    'de_CH' => ['label' => 'Schweizerdeutsch', 'values' => ['de_CH', 'de'], 'sync' => false],
                ],
            ],
        ];
        $siteService = $this->createMock(SiteService::class);
        $siteService->expects(self::once())->method('findSiteOfRequest')->with(null, 'backend.example.com')->willReturn($site);
        $contentDimensionResolver = $this->createMock(ContentDimensionResolver::class);
        $contentDimensionResolver->expects(self::once())->method('describeConfiguration')->with($site)->willReturn($description);
        $request = $this->createMock(ActionRequest::class);
        $request->method('getHttpRequest')->willReturn(new ServerRequest('GET', 'https://backend.example.com/neos/content'));

        $helper = new NEOSidekickInternalHelper();
        foreach (['siteService' => $siteService, 'contentDimensionResolver' => $contentDimensionResolver] as $name => $value) {
            (new ReflectionProperty(NEOSidekickInternalHelper::class, $name))->setValue($helper, $value);
        }

        self::assertSame($description, $helper->assistantContentDimensions($request));
    }
}
