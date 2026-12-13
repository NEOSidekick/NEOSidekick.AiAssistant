<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Service\SelectBox;

use NEOSidekick\AiAssistant\Exception\SelectBoxOptionsUnavailableException;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxConfiguration;
use NEOSidekick\AiAssistant\Service\SelectBox\SelectBoxOptionsResolver;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The option rule shared with the NEOSidekick backend's SelectBoxProperty. Its SelectBoxPropertyTest runs
 * the same cases; change both together.
 */
class SelectBoxOptionsResolverTest extends TestCase
{
    private const EDITOR = 'Neos.Neos/Inspector/Editors/SelectBoxEditor';

    private SelectBoxOptionsResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new SelectBoxOptionsResolver();
        // The defaults Neos 8.4 ships in Neos.Neos.userInterface.inspector
        $settings = new ReflectionProperty(SelectBoxOptionsResolver::class, 'inspectorSettings');
        $settings->setAccessible(true);
        $settings->setValue($this->resolver, [
            'dataTypes' => [
                'string' => ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor'],
                'array' => ['editor' => self::EDITOR, 'editorOptions' => ['multiple' => true, 'placeholder' => 'Choose']],
            ],
            'editors' => [
                self::EDITOR => ['editorOptions' => ['placeholder' => 'Neos.Neos:Main:choose']],
            ],
        ]);
    }

    /**
     * @param array<mixed> $inspector
     * @param list<mixed> $expectedValues
     * @dataProvider staticCases
     */
    public function testStaticOptionsAreTheValuesNeosStores(string $type, array $inspector, array $expectedValues, bool $expectedMultiple = false): void
    {
        $configuration = $this->resolver->configurationFromInspector($type, $inspector);

        self::assertNotNull($configuration);
        self::assertSame(SelectBoxConfiguration::KIND_STATIC, $configuration->kind);
        self::assertSame($expectedValues, array_column(array_values(array_filter(
            $this->resolver->getOptions($configuration, null),
            static fn (array $option): bool => !$option['disabled']
        )), 'value'));
        self::assertSame($expectedMultiple, $configuration->multiple);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function staticCases(): array
    {
        $values = static fn (array $values, array $extra = []): array => ['editor' => self::EDITOR, 'editorOptions' => ['values' => $values] + $extra];

        return [
            'string keys' => ['string', $values(['wide' => ['label' => 'Wide'], 'narrow' => ['label' => 'Narrow']]), ['wide', 'narrow']],
            'numeric keys on a string property stay strings' => ['string', $values(['1' => ['label' => 'One'], '2' => ['label' => 'Two']]), ['1', '2']],
            'integer keys' => ['integer', $values([2 => ['label' => 'Two'], 3 => ['label' => 'Three']]), [2, 3]],
            'int alias' => ['int', $values([2 => ['label' => 'Two']]), [2]],
            'empty key on integer is null' => ['integer', $values(['' => ['label' => 'Auto'], 2 => ['label' => 'Two']]), [null, 2]],
            'non-numeric key on integer is null' => ['integer', $values(['auto' => ['label' => 'Auto'], 2 => ['label' => 'Two']]), [null, 2]],
            'allowEmpty on integer adds null' => ['integer', $values([2 => ['label' => 'Two']], ['allowEmpty' => true]), [2, null]],
            'allowEmpty on string adds the empty string' => ['string', $values(['a' => ['label' => 'A']], ['allowEmpty' => true]), ['a', '']],
            'boolean keys' => ['boolean', $values(['true' => ['label' => 'Yes'], 'false' => ['label' => 'No']]), [true, false]],
            'empty option on boolean is false' => ['boolean', $values(['' => ['label' => 'None'], '1' => ['label' => 'Yes']]), [false, true]],
            'float keys' => ['float', $values(['1.5' => ['label' => 'One and a half'], '2' => ['label' => 'Two'], '' => ['label' => 'None']]), [1.5, 2.0, null]],
            'double alias' => ['double', $values(['0.5' => ['label' => 'Half']]), [0.5]],
            'options without label are not offered' => ['string', $values(['a' => ['label' => 'A'], 'b' => null, 'c' => ['label' => ''], 'd' => []]), ['a']],
            'disabled options are not offered' => ['string', $values(['a' => ['label' => 'A'], 'b' => ['label' => 'B', 'disabled' => true]]), ['a']],
            'a disabled duplicate does not hide the enabled entry' => ['string', $values(['a' => ['label' => 'A', 'disabled' => true], 'b' => ['label' => 'Also A', 'value' => 'a']]), ['a']],
            'an expression in another editor option keeps the values' => ['string', $values(['a' => ['label' => 'A']], ['placeholder' => 'ClientEval: "Choose"']), ['a']],
            'an explicit value replaces the key' => ['string', $values(['a' => ['label' => 'A', 'value' => 'alpha']]), ['alpha']],
            'duplicates collapse' => ['integer', $values([2 => ['label' => 'Two'], '2.0' => ['label' => 'Also two']]), [2]],
            'multiple keeps keys as strings' => ['array<string>', $values(['a' => ['label' => 'A'], 2 => ['label' => 'Two']], ['multiple' => true]), ['a', '2'], true],
            'legacy editor name' => ['string', ['editor' => 'Content/Inspector/Editors/SelectBoxEditor', 'editorOptions' => ['values' => ['a' => ['label' => 'A']]]], ['a']],
            'array property uses a multiple select box by default' => ['array', ['editorOptions' => ['values' => ['a' => ['label' => 'A']]]], ['a'], true],
        ];
    }

    public function testDisabledOptionsAreKeptButMarked(): void
    {
        $configuration = $this->resolver->configurationFromInspector('string', ['editor' => self::EDITOR, 'editorOptions' => ['values' => [
            'a' => ['label' => 'A', 'group' => 'First', 'icon' => 'star'],
            'b' => ['label' => 'B', 'disabled' => true],
        ]]]);

        self::assertNotNull($configuration);
        self::assertSame([
            ['value' => 'a', 'label' => 'A', 'group' => 'First', 'icon' => 'star', 'disabled' => false],
            ['value' => 'b', 'label' => 'B', 'group' => null, 'icon' => null, 'disabled' => true],
        ], $this->resolver->getOptions($configuration, null));
    }

    /**
     * @param array<mixed> $editorOptions
     * @param array<string, mixed> $expectedArguments
     * @dataProvider dataSourceCases
     */
    public function testDataSourcesWinOverValues(array $editorOptions, string $expectedKind, ?string $expectedIdentifier, ?string $expectedReason, array $expectedArguments = []): void
    {
        $configuration = $this->resolver->configurationFromInspector('string', ['editor' => self::EDITOR, 'editorOptions' => $editorOptions]);

        self::assertNotNull($configuration);
        self::assertSame($expectedKind, $configuration->kind);
        self::assertSame($expectedIdentifier, $configuration->dataSourceIdentifier);
        self::assertSame($expectedReason, $configuration->unsupportedReason);
        self::assertSame($expectedArguments, $configuration->dataSourceArguments);
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function dataSourceCases(): array
    {
        $values = ['values' => ['a' => ['label' => 'A']]];

        return [
            'identifier' => [['dataSourceIdentifier' => 'acme-categories'] + $values, SelectBoxConfiguration::KIND_DATA_SOURCE, 'acme-categories', null],
            'Neos data-source route' => [['dataSourceUri' => '/neos/service/data-source/acme-categories?x=1'], SelectBoxConfiguration::KIND_DATA_SOURCE, 'acme-categories', null, ['x' => '1']],
            'Neos data-source route with host' => [['dataSourceUri' => 'https://example.com/neos/service/data-source/acme-categories'], SelectBoxConfiguration::KIND_DATA_SOURCE, 'acme-categories', null],
            'URI wins over identifier' => [['dataSourceUri' => '/api/categories?site=1', 'dataSourceIdentifier' => 'acme-categories'], SelectBoxConfiguration::KIND_UNSUPPORTED, null, SelectBoxConfiguration::REASON_FOREIGN_URI],
            'foreign URI' => [['dataSourceUri' => 'https://api.example.com/v1/options?key=secret'], SelectBoxConfiguration::KIND_UNSUPPORTED, null, SelectBoxConfiguration::REASON_FOREIGN_URI],
            'ClientEval identifier' => [['dataSourceIdentifier' => 'ClientEval: node.properties.kind'], SelectBoxConfiguration::KIND_UNSUPPORTED, null, SelectBoxConfiguration::REASON_CLIENT_EVAL],
            'ClientEval in additional data' => [['dataSourceIdentifier' => 'acme', 'dataSourceAdditionalData' => ['parent' => 'ClientEval: node.parent']], SelectBoxConfiguration::KIND_UNSUPPORTED, null, SelectBoxConfiguration::REASON_CLIENT_EVAL],
            'ClientEval values' => [['values' => 'ClientEval: {}'], SelectBoxConfiguration::KIND_UNSUPPORTED, null, SelectBoxConfiguration::REASON_CLIENT_EVAL],
            'additional data is encoded like the Neos UI and cannot set the node' => [
                ['dataSourceIdentifier' => 'acme', 'dataSourceAdditionalData' => ['node' => 'other', 'flag' => true, 'skip' => null, 'count' => 3, 'nested' => ['off' => false]]],
                SelectBoxConfiguration::KIND_DATA_SOURCE,
                'acme',
                null,
                ['flag' => 'true', 'count' => '3', 'nested' => ['off' => 'false']],
            ],
        ];
    }

    public function testClientEvalValuesKeepTheFlagsOfTheSelectBox(): void
    {
        $configuration = $this->resolver->configurationFromInspector('array<string>', ['editor' => self::EDITOR, 'editorOptions' => ['multiple' => true, 'allowEmpty' => true, 'values' => 'ClientEval: {}']]);

        self::assertSame(SelectBoxConfiguration::KIND_UNSUPPORTED, $configuration?->kind);
        self::assertTrue($configuration?->multiple);
        self::assertTrue($configuration?->allowEmpty);
    }

    /**
     * @param array<mixed> $values
     * @dataProvider emptyOptionCases
     */
    public function testAnEmptyOptionCountsByItsEffectiveValue(array $values, bool $expected): void
    {
        $configuration = $this->resolver->configurationFromInspector('string', ['editor' => self::EDITOR, 'editorOptions' => ['values' => $values]]);

        self::assertSame($expected, $configuration?->hasEmptyOption());
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function emptyOptionCases(): array
    {
        return [
            'the "" key' => [['' => ['label' => 'None'], 'a' => ['label' => 'A']], true],
            'an empty own value' => [['none' => ['label' => 'None', 'value' => ''], 'a' => ['label' => 'A']], true],
            'the "" key with another value' => [['' => ['label' => 'Default', 'value' => 'default']], false],
            'a disabled empty option' => [['' => ['label' => 'None', 'disabled' => true], 'a' => ['label' => 'A']], false],
            'an empty option without label' => [['' => [], 'a' => ['label' => 'A']], false],
        ];
    }

    public function testClientEvalEditorOptionsAreEditorOnly(): void
    {
        $configuration = $this->resolver->configurationFromInspector('string', ['editor' => self::EDITOR, 'editorOptions' => 'ClientEval: {}']);

        self::assertSame(SelectBoxConfiguration::KIND_UNSUPPORTED, $configuration?->kind);
        self::assertSame(SelectBoxConfiguration::REASON_CLIENT_EVAL, $configuration?->unsupportedReason);
    }

    public function testEditorOnlyOptionsCannotBeLoaded(): void
    {
        $configuration = $this->resolver->configurationFromInspector('string', ['editor' => self::EDITOR, 'editorOptions' => ['dataSourceUri' => 'https://api.example.com/options']]);
        self::assertNotNull($configuration);

        $this->expectException(SelectBoxOptionsUnavailableException::class);
        $this->resolver->getOptions($configuration, null);
    }

    /**
     * @param array<mixed> $inspector
     * @dataProvider notSelectBoxCases
     */
    public function testOtherPropertiesHaveNoSelectBox(string $type, array $inspector): void
    {
        self::assertNull($this->resolver->configurationFromInspector($type, $inspector));
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function notSelectBoxCases(): array
    {
        return [
            'no editor' => ['string', []],
            'other editor' => ['string', ['editor' => 'Neos.Neos/Inspector/Editors/TextFieldEditor', 'editorOptions' => ['values' => ['a' => ['label' => 'A']]]]],
            'select box without values' => ['string', ['editor' => self::EDITOR]],
            'EEL values' => ['integer', ['editor' => self::EDITOR, 'editorOptions' => ['values' => '${Configuration.setting("Vendor.Site.sizes")}']]],
        ];
    }

    /**
     * @dataProvider conversionCases
     */
    public function testConvertMatchesHowNeosStoresValues(string $type, bool $multiple, mixed $raw, mixed $expected): void
    {
        self::assertSame($expected, SelectBoxOptionsResolver::convert($type, $multiple, $raw));
    }

    /**
     * @return array<string, array<mixed>>
     */
    public static function conversionCases(): array
    {
        return [
            'integer from numeric string' => ['integer', false, '3', 3],
            'integer from text' => ['integer', false, 'auto', null],
            'float from whole number' => ['float', false, '2', 2.0],
            'boolean false in any case' => ['boolean', false, 'FALSE', false],
            'boolean zero' => ['boolean', false, '0', false],
            'boolean anything else' => ['boolean', false, 'yes', true],
            'multiple keeps strings' => ['integer', true, 2, '2'],
        ];
    }
}
