<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Controller\BackendModule;

use Neos\Flow\Mvc\Controller\ControllerContext;
use Neos\Flow\Mvc\FlashMessage\FlashMessageContainer;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Fusion\View\FusionView;
use Neos\Neos\Service\UserService;
use NEOSidekick\AiAssistant\Controller\BackendModule\ConfigurationController;
use NEOSidekick\AiAssistant\EelHelper\NEOSidekickInternalHelper;
use NEOSidekick\AiAssistant\Service\AgentSigningKeyPushService;
use NEOSidekick\AiAssistant\Service\AgentTokenService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * The Configuration module says one line about the connection to NEOSidekick only when it needs
 * attention, and links to the key management module for everything that can be done about it.
 * Load-bearing: the render never pushes. It shows what NEOSidekick answered to the last push made
 * elsewhere ({@see AgentSigningKeyPushService::getAnsweredConnectionVerdict}), and the recorded
 * push status when there is no such answer - so a push that timed out can never raise the line.
 */
class ConfigurationControllerConnectionHealthTest extends TestCase
{
    #[Test]
    public function theRenderNeverPushes(): void
    {
        foreach ([true, false] as $isAdministrator) {
            $pushService = $this->pushService('confirmed', null);
            $pushService->expects(self::never())->method('pushExistingKey');
            $pushService->expects(self::never())->method('pushIfNecessary');
            $pushService->expects(self::never())->method('push');

            $assigned = $this->renderIndex($isAdministrator, $pushService);

            self::assertTrue($assigned['connectionHealth']);
        }
    }

    /**
     * The answer is newer than the record, and knows what the record does not: a refused host set.
     */
    #[Test]
    public function theAnsweredVerdictDecidesWhateverTheRecordSays(): void
    {
        foreach (['none', 'pending', 'revoked', 'confirmed', 'reenrolled'] as $recordedStatus) {
            $healthy = $this->renderIndex(true, $this->pushService($recordedStatus, true));
            self::assertTrue($healthy['connectionHealth'], $recordedStatus);

            $attention = $this->renderIndex(true, $this->pushService($recordedStatus, false));
            self::assertFalse($attention['connectionHealth'], $recordedStatus);
        }
    }

    #[Test]
    public function withoutAnAnsweredVerdictTheRecordedRegistrationDecides(): void
    {
        $assigned = $this->renderIndex(true, $this->pushService('confirmed', null));
        self::assertTrue($assigned['connectionHealth']);

        $reenrolled = $this->renderIndex(true, $this->pushService('reenrolled', null));
        self::assertTrue($reenrolled['connectionHealth'], 'a re-enrolled key is a registered key');

        foreach (['none', 'pending', 'revoked'] as $recordedStatus) {
            $unconfirmed = $this->renderIndex(true, $this->pushService($recordedStatus, null));
            self::assertFalse($unconfirmed['connectionHealth'], $recordedStatus);
        }
    }

    #[Test]
    public function theModuleAssignsNothingAboutKeys(): void
    {
        $assigned = $this->renderIndex(true);

        self::assertTrue($assigned['isAdministrator']);
        foreach (['signingKey', 'regenerateActionUri', 'regenerateFailure', 'regenerateRejectionReason'] as $goneVariable) {
            self::assertArrayNotHasKey($goneVariable, $assigned);
        }
        self::assertFalse(method_exists(ConfigurationController::class, 'regenerateSigningKeyAction'));
    }

    /**
     * @return AgentSigningKeyPushService&\PHPUnit\Framework\MockObject\MockObject
     */
    private function pushService(string $recordedStatus, ?bool $answeredVerdict): AgentSigningKeyPushService
    {
        $pushService = $this->createMock(AgentSigningKeyPushService::class);
        $pushService->method('getPushStatus')->willReturn(['status' => $recordedStatus, 'pushedAt' => '']);
        $pushService->method('getAnsweredConnectionVerdict')->willReturn($answeredVerdict);

        return $pushService;
    }

    /**
     * @return array<string, mixed> The variables indexAction assigned to the view
     */
    private function renderIndex(bool $isAdministrator, ?AgentSigningKeyPushService $pushService = null): array
    {
        $controller = $this->createController($pushService ?? $this->pushService('none', null), $isAdministrator);

        $assigned = [];
        $view = $this->createMock(FusionView::class);
        $view->method('assign')->willReturnCallback(function (string $key, mixed $value) use (&$assigned, $view): FusionView {
            $assigned[$key] = $value;

            return $view;
        });
        $this->setProtectedProperty($controller, 'view', $view);

        $controller->indexAction();

        return $assigned;
    }

    private function createController(
        AgentSigningKeyPushService $pushService,
        bool $isAdministrator = true
    ): ConfigurationController {
        $controller = new ConfigurationController();

        $securityContext = $this->createMock(SecurityContext::class);
        $securityContext->method('hasRole')->willReturnCallback(fn (string $roleIdentifier): bool => $roleIdentifier === 'Neos.Neos:Administrator' && $isAdministrator);

        $controllerContext = $this->createMock(ControllerContext::class);
        $controllerContext->method('getFlashMessageContainer')->willReturn(new FlashMessageContainer());

        $internalHelper = $this->createMock(NEOSidekickInternalHelper::class);
        $internalHelper->method('domain')->willReturn('https://neos.example.com');

        $agentTokenService = $this->createMock(AgentTokenService::class);
        $agentTokenService->method('generateEmbedToken')->willReturn('embed-token');

        $userService = $this->createMock(UserService::class);
        $userService->method('getInterfaceLanguage')->willReturn('fr');

        $this->setProtectedProperty($controller, 'agentSigningKeyPushService', $pushService);
        $this->setProtectedProperty($controller, 'securityContext', $securityContext);
        $this->setProtectedProperty($controller, 'controllerContext', $controllerContext);
        $this->setProtectedProperty($controller, 'neosidekickInternalHelper', $internalHelper);
        $this->setProtectedProperty($controller, 'agentTokenService', $agentTokenService);
        $this->setProtectedProperty($controller, 'userService', $userService);
        $this->setProtectedProperty($controller, 'logger', $this->createMock(LoggerInterface::class));
        $this->setProtectedProperty($controller, 'apiKey', 'test-api-key');
        $this->setProtectedProperty($controller, 'apiDomain', 'https://api.neosidekick.test');

        return $controller;
    }

    private function setProtectedProperty(object $object, string $propertyName, mixed $value): void
    {
        $className = $object instanceof ConfigurationController ? ConfigurationController::class : get_class($object);
        $property = new ReflectionProperty($this->declaringClass($className, $propertyName), $propertyName);
        $property->setAccessible(true);
        $property->setValue($object, $value);
    }

    /**
     * Properties like `view`, `uriBuilder` and `controllerContext` are declared on Flow's base
     * controllers, not on ConfigurationController.
     */
    private function declaringClass(string $className, string $propertyName): string
    {
        $class = new \ReflectionClass($className);
        while ($class !== false && !$class->hasProperty($propertyName)) {
            $class = $class->getParentClass();
        }
        if ($class === false) {
            throw new RuntimeException('No property ' . $propertyName . ' on ' . $className);
        }

        return $class->getProperty($propertyName)->getDeclaringClass()->getName();
    }
}
