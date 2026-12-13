<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Service\SelectBox;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\ContentRepository\Domain\Model\NodeType;
use NEOSidekick\AiAssistant\Exception\PatchFailedException;
use NEOSidekick\AiAssistant\Exception\SelectBoxOptionsUnavailableException;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxConfiguration;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxOptionsResolver;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxValueGuard;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class SelectBoxValueGuardTest extends TestCase
{
    private const EDITOR = 'Neos.Neos/Inspector/Editors/SelectBoxEditor';

    private SelectBoxValueGuard $guard;

    private NodeType $nodeType;

    protected function setUp(): void
    {
        $resolver = new SelectBoxOptionsResolver();
        $settings = new ReflectionProperty(SelectBoxOptionsResolver::class, 'inspectorSettings');
        $settings->setAccessible(true);
        $settings->setValue($resolver, ['dataTypes' => [], 'editors' => []]);
        $this->guard = $this->guardWith($resolver);

        $this->nodeType = new NodeType('T:Teaser', [], ['properties' => [
            'layout' => ['type' => 'string', 'defaultValue' => 'legacy', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['values' => [
                'wide' => ['label' => 'Wide'],
                'narrow' => ['label' => 'Narrow'],
                'old' => ['label' => 'Old', 'disabled' => true],
            ]]]]],
            'columns' => ['type' => 'integer', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['allowEmpty' => true, 'values' => [2 => ['label' => 'Two'], 3 => ['label' => 'Three']]]]]],
            'ratio' => ['type' => 'float', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['values' => ['1.5' => ['label' => 'Wide'], '2' => ['label' => 'Square']]]]]],
            'scale' => ['type' => 'float', 'defaultValue' => 3, 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['values' => ['1' => ['label' => 'One']]]]]],
            'tags' => ['type' => 'array<string>', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['multiple' => true, 'values' => ['a' => ['label' => 'A'], 'b' => ['label' => 'B']]]]]],
            'feed' => ['type' => 'string', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['dataSourceUri' => 'https://api.example.com/feeds']]]],
            'title' => ['type' => 'string'],
        ]]);
    }

    /**
     * @param array<string, mixed> $properties
     * @dataProvider acceptedCases
     */
    public function testAcceptsWhatTheInspectorOffers(array $properties): void
    {
        $this->guard->check($properties, $this->nodeType, null, null, 0, 'createNode', null);

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function acceptedCases(): array
    {
        return [
            'an option' => [['layout' => 'narrow']],
            'an integer option' => [['columns' => 3]],
            'null with allowEmpty' => [['columns' => null]],
            'a float option sent as int' => [['ratio' => 2]],
            'a float option' => [['ratio' => 1.5]],
            'a list of options' => [['tags' => ['a', 'b']]],
            'an empty list' => [['tags' => []]],
            'the default value on create' => [['layout' => 'legacy']],
            'a property without select box' => [['title' => 'Anything']],
        ];
    }

    /**
     * @param array<string, mixed> $properties
     * @dataProvider refusedCases
     */
    public function testRefusesWhatTheInspectorDoesNotOffer(array $properties, string $expectedCode, string $expectedMessagePart): void
    {
        try {
            $this->guard->check($properties, $this->nodeType, null, null, 2, 'createNode', '$teaser');
            self::fail('Expected a refusal');
        } catch (PatchFailedException $e) {
            self::assertSame($expectedCode, $e->getErrorCode());
            self::assertSame(2, $e->getPatchIndex());
            self::assertStringContainsString($expectedMessagePart, $e->getMessage());
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function refusedCases(): array
    {
        return [
            'a label instead of the value' => [['layout' => 'Wide'], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, 'Property "layout" of "T:Teaser" only allows these values: "wide", "narrow". "Wide" is not one of them.'],
            'a disabled option' => [['layout' => 'old'], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, 'is disabled in the Neos inspector'],
            'a string for an integer option' => [['columns' => '3'], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, '"3" is not one of them'],
            'an unknown float' => [['ratio' => 3], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, '1.5 (Wide), 2.0 (Square)'],
            'a single value for a multiple select box' => [['tags' => 'a'], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, 'takes a list of values'],
            'an unknown list element' => [['tags' => ['a', 'c']], SelectBoxValueGuard::CODE_VALUE_NOT_ALLOWED, '"c" is not one of them'],
            'an editor-only property' => [['feed' => 'x'], SelectBoxValueGuard::CODE_EDITOR_ONLY, 'Leave the property out'],
        ];
    }

    public function testKeepsTheCurrentValueOfAnExistingNode(): void
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('hasProperty')->willReturn(true);
        $node->method('getProperty')->willReturnMap([['layout', 'removed-option'], ['feed', 'kept']]);

        $this->guard->check(['layout' => 'removed-option', 'feed' => 'kept'], $this->nodeType, $node, $node, 0, 'updateNode', 'node-id');

        $this->addToAssertionCount(1);
    }

    public function testAWholeFloatReadBackAsIntIsTheCurrentValue(): void
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('hasProperty')->willReturn(true);
        $node->method('getProperty')->willReturn(3);

        $this->guard->check(['ratio' => 3.0], $this->nodeType, $node, $node, 0, 'updateNode', 'node-id');

        $this->addToAssertionCount(1);
    }

    public function testAWholeFloatDefaultPassesWhenSentAsFloat(): void
    {
        $this->guard->check(['scale' => 3.0], $this->nodeType, null, null, 0, 'createNode', null);

        $this->addToAssertionCount(1);
    }

    /**
     * A node created earlier in the batch has no stored node yet, but an update of it is no create.
     */
    public function testTheDefaultValueDoesNotPassOnAnUpdateOfANodeCreatedInTheBatch(): void
    {
        $this->expectException(PatchFailedException::class);
        $this->guard->check(['layout' => 'legacy'], $this->nodeType, null, null, 1, 'updateNode', '$teaser');
    }

    public function testTheDefaultValueOnlyPassesOnCreate(): void
    {
        $node = $this->createMock(NodeInterface::class);
        $node->method('hasProperty')->willReturn(true);
        $node->method('getProperty')->willReturn('wide');

        $this->expectException(PatchFailedException::class);
        $this->guard->check(['layout' => 'legacy'], $this->nodeType, $node, $node, 0, 'updateNode', 'node-id');
    }

    public function testListsAtMostTwentyOptions(): void
    {
        $values = [];
        for ($i = 1; $i <= 25; $i++) {
            $values['v' . $i] = ['label' => 'v' . $i];
        }
        $nodeType = new NodeType('T:Long', [], ['properties' => ['size' => ['type' => 'string', 'ui' => ['inspector' => ['editor' => self::EDITOR, 'editorOptions' => ['values' => $values]]]]]]);

        try {
            $this->guard->check(['size' => 'x'], $nodeType, null, null, 0, 'createNode', null);
            self::fail('Expected a refusal');
        } catch (PatchFailedException $e) {
            self::assertStringContainsString('"v20" … and 5 more.', $e->getMessage());
            self::assertStringNotContainsString('"v21"', $e->getMessage());
        }
    }

    public function testRefusesWhenADataSourceFails(): void
    {
        $resolver = $this->createMock(SelectBoxOptionsResolver::class);
        $resolver->method('getConfiguration')->willReturn(new SelectBoxConfiguration(SelectBoxConfiguration::KIND_DATA_SOURCE, 'string', false, false, dataSourceIdentifier: 'acme'));
        $resolver->method('getOptions')->willThrowException(new SelectBoxOptionsUnavailableException(SelectBoxOptionsUnavailableException::DATA_SOURCE_FAILED, 'The data source "acme" failed: boom'));

        try {
            $this->guardWith($resolver)->check(['layout' => 'wide'], $this->nodeType, null, null, 0, 'createNode', null);
            self::fail('Expected a refusal');
        } catch (PatchFailedException $e) {
            self::assertSame(SelectBoxValueGuard::CODE_OPTIONS_UNAVAILABLE, $e->getErrorCode());
            self::assertStringContainsString('The data source "acme" failed: boom', $e->getMessage());
        }
    }

    public function testChecksDataSourceValuesAgainstTheLoadedOptions(): void
    {
        $node = $this->createMock(NodeInterface::class);
        $resolver = $this->createMock(SelectBoxOptionsResolver::class);
        $resolver->method('getConfiguration')->willReturn(new SelectBoxConfiguration(SelectBoxConfiguration::KIND_DATA_SOURCE, 'string', false, false, dataSourceIdentifier: 'acme'));
        $resolver->expects(self::exactly(2))->method('getOptions')->with(self::anything(), $node)->willReturn([
            ['value' => 'news', 'label' => 'News', 'group' => null, 'icon' => null, 'disabled' => false],
        ]);
        $guard = $this->guardWith($resolver);

        $guard->check(['layout' => 'news'], $this->nodeType, null, $node, 0, 'createNode', null);

        $this->expectException(PatchFailedException::class);
        $guard->check(['layout' => 'sports'], $this->nodeType, null, $node, 0, 'createNode', null);
    }

    private function guardWith(SelectBoxOptionsResolver $resolver): SelectBoxValueGuard
    {
        $guard = new SelectBoxValueGuard();
        $property = new ReflectionProperty(SelectBoxValueGuard::class, 'optionsResolver');
        $property->setAccessible(true);
        $property->setValue($guard, $resolver);

        return $guard;
    }
}
