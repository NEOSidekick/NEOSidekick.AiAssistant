<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service\SelectBox;

use Neos\Flow\Annotations as Flow;

/**
 * How the Neos inspector offers the values of one select-box property.
 *
 * - `static`: a fixed list in `editorOptions.values`
 * - `dataSource`: a data source the plugin can run on the server
 * - `unsupported`: options only the browser can compute (a foreign `dataSourceUri` or a
 *   `ClientEval:` expression), so only the editor can choose a value
 *
 * @Flow\Proxy(false)
 */
final class SelectBoxConfiguration
{
    public const KIND_STATIC = 'static';
    public const KIND_DATA_SOURCE = 'dataSource';
    public const KIND_UNSUPPORTED = 'unsupported';

    public const REASON_FOREIGN_URI = 'foreignUri';
    public const REASON_CLIENT_EVAL = 'clientEval';

    /**
     * @param array<mixed> $values The raw `editorOptions.values` of a static select box
     * @param array<string, mixed> $dataSourceArguments The arguments the Neos UI would send to the data source
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $propertyType,
        public readonly bool $multiple,
        public readonly bool $allowEmpty,
        public readonly array $values = [],
        public readonly ?string $dataSourceIdentifier = null,
        public readonly array $dataSourceArguments = [],
        public readonly bool $dataSourceDisableCaching = false,
        public readonly ?string $unsupportedReason = null
    ) {
    }

    /**
     * Whether a static list has a `''` option, which the inspector also uses to clear the value.
     */
    public function hasEmptyOption(): bool
    {
        if ($this->kind !== self::KIND_STATIC) {
            return false;
        }
        // An option whose own value is empty, or the "" key without a value of its own; offered
        // only with a label and when not disabled, as in the inspector
        foreach ($this->values as $key => $option) {
            if (!is_array($option) || !empty($option['disabled']) || !is_scalar($option['label'] ?? null) || trim((string)$option['label']) === '') {
                continue;
            }
            $value = array_key_exists('value', $option) ? $option['value'] : $key;
            if ($value === '' || $value === null) {
                return true;
            }
        }

        return false;
    }
}
