<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service\SelectBox;

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use NEOSidekick\AiAssistant\Exception\PatchFailedException;
use NEOSidekick\AiAssistant\Exception\SelectBoxOptionsUnavailableException;

/**
 * Refuses select-box values the Neos inspector would not offer the editor (ADR 0004: the agent does
 * nothing the editor cannot do in the Neos UI).
 *
 * Only the properties of the patch are checked. These pass without being an option, as in the
 * inspector:
 * - the node's current value, so an outdated value does not block other changes
 * - the node type's default value when a node is created
 * - null or "" when the select box allows an empty value (`allowEmpty` or a "" option)
 * - [] for a multiple select box
 *
 * @Flow\Scope("singleton")
 */
class SelectBoxValueGuard
{
    public const CODE_VALUE_NOT_ALLOWED = 'SELECT_VALUE_NOT_ALLOWED';
    public const CODE_EDITOR_ONLY = 'SELECT_EDITOR_ONLY';
    public const CODE_OPTIONS_UNAVAILABLE = 'SELECT_OPTIONS_UNAVAILABLE';

    /**
     * Longest list of options quoted in an error message.
     */
    private const MAX_LISTED_OPTIONS = 20;

    /**
     * @Flow\Inject
     * @var SelectBoxOptionsResolver
     */
    protected $optionsResolver;

    /**
     * @param array<string, mixed> $properties Normalized properties of the patch, without internal ones
     * @param Node|null $existingNode The node being updated; null when it is created by the batch
     * @param Node|null $contextNode The node data sources are asked for
     * @throws PatchFailedException
     */
    public function check(
        array $properties,
        NodeType $nodeType,
        ?Node $existingNode,
        ?Node $contextNode,
        int $patchIndex,
        string $operation,
        ?string $nodeId
    ): void {
        $defaultValues = $nodeType->getDefaultValuesForProperties();
        foreach ($properties as $propertyName => $value) {
            $configuration = $this->optionsResolver->getConfiguration($nodeType, (string)$propertyName);
            if ($configuration === null) {
                continue;
            }
            if ($existingNode !== null && $existingNode->hasProperty((string)$propertyName) && self::isStoredValue($existingNode->getProperty((string)$propertyName), $value)) {
                continue;
            }
            if ($operation === 'createNode' && array_key_exists($propertyName, $defaultValues) && self::isStoredValue($defaultValues[$propertyName], $value)) {
                continue;
            }
            if (($value === null || $value === '') && ($configuration->allowEmpty || $configuration->hasEmptyOption())) {
                continue;
            }
            if ($configuration->multiple && $value === []) {
                continue;
            }

            $this->checkValue((string)$propertyName, $value, $configuration, $nodeType, $contextNode, $patchIndex, $operation, $nodeId);
        }
    }

    /**
     * @throws PatchFailedException
     */
    private function checkValue(
        string $propertyName,
        mixed $value,
        SelectBoxConfiguration $configuration,
        NodeType $nodeType,
        ?Node $contextNode,
        int $patchIndex,
        string $operation,
        ?string $nodeId
    ): void {
        $subject = sprintf('Property "%s" of "%s"', $propertyName, $nodeType->name->value);

        if ($configuration->kind === SelectBoxConfiguration::KIND_UNSUPPORTED) {
            throw new PatchFailedException(
                sprintf('%s gets its options in the Neos inspector only, so only the editor can choose its value. Leave the property out.', $subject),
                $patchIndex,
                $operation,
                $nodeId,
                null,
                self::CODE_EDITOR_ONLY
            );
        }

        try {
            $options = $this->optionsResolver->getOptions($configuration, $contextNode);
        } catch (SelectBoxOptionsUnavailableException $e) {
            throw new PatchFailedException(
                sprintf('%s could not be checked: %s The value was not saved; the editor can still choose it in the Neos inspector.', $subject, $e->getMessage()),
                $patchIndex,
                $operation,
                $nodeId,
                $e,
                self::CODE_OPTIONS_UNAVAILABLE
            );
        }

        if ($configuration->multiple) {
            if (!is_array($value) || !array_is_list($value)) {
                throw new PatchFailedException(
                    sprintf('%s takes a list of values, e.g. [%s].', $subject, $this->formatValue($options[0]['value'] ?? 'value')),
                    $patchIndex,
                    $operation,
                    $nodeId,
                    null,
                    self::CODE_VALUE_NOT_ALLOWED
                );
            }
            foreach ($value as $item) {
                $this->requireOption((is_string($item) || is_int($item)) ? (string)$item : $item, $options, $subject, $patchIndex, $operation, $nodeId);
            }
            return;
        }

        $this->requireOption($value, $options, $subject, $patchIndex, $operation, $nodeId);
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     * @throws PatchFailedException
     */
    private function requireOption(mixed $value, array $options, string $subject, int $patchIndex, string $operation, ?string $nodeId): void
    {
        foreach ($options as $option) {
            if (!self::matches($option['value'], $value)) {
                continue;
            }
            if ($option['disabled']) {
                throw new PatchFailedException(
                    sprintf('%s: the option %s is disabled in the Neos inspector, so the editor cannot choose it either. %s', $subject, $this->formatValue($value), $this->describeAllowedValues($options)),
                    $patchIndex,
                    $operation,
                    $nodeId,
                    null,
                    self::CODE_VALUE_NOT_ALLOWED
                );
            }
            return;
        }

        throw new PatchFailedException(
            sprintf('%s only allows these values: %s %s is not one of them.', $subject, $this->listOptions($options), $this->formatValue($value)),
            $patchIndex,
            $operation,
            $nodeId,
            null,
            self::CODE_VALUE_NOT_ALLOWED
        );
    }

    /**
     * The content repository stores properties as JSON without the fraction of whole numbers, so a float
     * property stored as 2.0 reads back as int 2; the normalized patch value is 2.0.
     */
    private static function isStoredValue(mixed $storedValue, mixed $value): bool
    {
        if ((is_int($storedValue) || is_float($storedValue)) && (is_int($value) || is_float($value)) && (is_float($storedValue) || is_float($value))) {
            return (float)$storedValue === (float)$value;
        }

        return $storedValue === $value;
    }

    /**
     * Strict comparison, except that numbers compare by value: Neos stores 2.0 for the float option "2".
     */
    private static function matches(mixed $optionValue, mixed $value): bool
    {
        if (is_float($optionValue) && (is_int($value) || is_float($value))) {
            return (float)$value === $optionValue;
        }

        return $optionValue === $value;
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     */
    private function describeAllowedValues(array $options): string
    {
        return sprintf('Allowed values: %s', $this->listOptions($options));
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     */
    private function listOptions(array $options): string
    {
        $enabled = array_values(array_filter($options, static fn (array $option): bool => !$option['disabled']));
        if ($enabled === []) {
            return '(none).';
        }

        $listed = array_map(function (array $option): string {
            $value = $this->formatValue($option['value']);
            $valueText = is_bool($option['value']) ? ($option['value'] ? 'true' : 'false') : (is_scalar($option['value']) ? (string)$option['value'] : '');
            return $option['label'] !== '' && strcasecmp($option['label'], $valueText) !== 0
                ? sprintf('%s (%s)', $value, $option['label'])
                : $value;
        }, array_slice($enabled, 0, self::MAX_LISTED_OPTIONS));

        $more = count($enabled) - self::MAX_LISTED_OPTIONS;

        return implode(', ', $listed) . ($more > 0 ? sprintf(' … and %d more.', $more) : '.');
    }

    private function formatValue(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return $encoded === false ? '?' : $encoded;
    }
}
