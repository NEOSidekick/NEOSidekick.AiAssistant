<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Controller;

use GuzzleHttp\Psr7\ServerRequest;
use Neos\Flow\Mvc\ActionRequest;
use Neos\Flow\Mvc\ActionResponse;
use NEOSidekick\AiAssistant\Controller\DocumentNodeListApiController;
use NEOSidekick\AiAssistant\Service\DocumentNodeListExtractor;
use NEOSidekick\AiAssistant\Service\PersonalWorkspaceService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The assistant reads node addresses of the response by the addressing profile the response names:
 * on Neos 9 they are JSON node addresses, not Neos 8 context paths.
 */
class DocumentNodeListApiControllerNodeAddressingTest extends TestCase
{
    #[Test]
    public function theResponseNamesTheNodeAddressProfile(): void
    {
        $extractor = $this->createMock(DocumentNodeListExtractor::class);
        $extractor->method('extract')->willReturn(['workspace' => 'user-editor', 'documents' => []]);

        $body = json_decode($this->createController($extractor)->listAction(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('nodeAddress', $body['nodeAddressing']);
        self::assertSame('user-editor', $body['workspace']);
    }

    private function createController(DocumentNodeListExtractor $extractor): DocumentNodeListApiController
    {
        $personalWorkspaceService = $this->createMock(PersonalWorkspaceService::class);
        $personalWorkspaceService->method('getPersonalWorkspaceName')->willReturn('user-editor');
        $request = $this->createMock(ActionRequest::class);
        $request->method('getHttpRequest')->willReturn(new ServerRequest('GET', 'https://example.com/neosidekick/api/document-nodes'));

        $controller = $this->getMockBuilder(DocumentNodeListApiController::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $properties = ['response' => new ActionResponse(), 'request' => $request, 'extractor' => $extractor, 'personalWorkspaceService' => $personalWorkspaceService];
        foreach ($properties as $name => $value) {
            (new ReflectionProperty(DocumentNodeListApiController::class, $name))->setValue($controller, $value);
        }

        return $controller;
    }
}
