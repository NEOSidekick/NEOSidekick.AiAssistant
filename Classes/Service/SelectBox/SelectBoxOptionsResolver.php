<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service\SelectBox;

use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\Locale;
use Neos\Flow\I18n\Translator;
use Neos\Flow\Mvc\Controller\ControllerContext;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Flow\Security\Authorization\PrivilegeManagerInterface;
use Neos\Neos\Service\Controller\DataSourceController;
use Neos\Neos\Service\DataSource\DataSourceInterface;
use Neos\Neos\Service\UserService;
use Neos\Utility\ObjectAccess;
use NEOSidekick\AiAssistant\Exception\SelectBoxOptionsUnavailableException;
use Psr\Log\LoggerInterface;

/**
 * Decides which options the Neos inspector offers for a property, and loads them.
 *
 * It follows the Neos UI (neos-ui 8.4 and 9), so the agent gets exactly the values an editor can pick.
 * The NEOSidekick backend implements the same rule for the schema it shows the agent
 * (`SelectBoxProperty`); both share the cases in `SelectBoxOptionsResolverTest`.
 *
 * - The editor is the property's `ui.inspector.editor`, else the editor of its data type. The legacy
 *   prefix `Content/Inspector/Editors/` means `Neos.Neos/Inspector/Editors/`.
 * - Editor options merge the editor's defaults, the data type's defaults and the property's own.
 * - A data source (`dataSourceIdentifier` or `dataSourceUri`) wins over `values`. Only Neos' own
 *   data-source route can be run on the server; any other URI and any `ClientEval:` expression make
 *   the property editor-only.
 * - Options without a label are not offered. An option's own `value` replaces its key.
 * - Values are converted the way Neos stores them for the property type (see convert()).
 *
 * @Flow\Scope("singleton")
 */
class SelectBoxOptionsResolver
{
    public const SELECT_BOX_EDITOR = 'Neos.Neos/Inspector/Editors/SelectBoxEditor';

    private const LEGACY_EDITOR_PREFIX = 'Content/Inspector/Editors/';
    private const EDITOR_PREFIX = 'Neos.Neos/Inspector/Editors/';
    private const DATA_SOURCE_ROUTE_PATTERN = '#^/neos/service/data-source/([^/?\#]+)/?$#';
    private const DATA_SOURCE_PRIVILEGE = 'Neos.Neos:Backend.DataSource';
    private const MAX_ERROR_MESSAGE_LENGTH = 300;

    /**
     * @Flow\InjectConfiguration(path="userInterface.inspector", package="Neos.Neos")
     * @var array<string, mixed>
     */
    protected $inspectorSettings = [];

    /**
     * @Flow\Inject
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @Flow\Inject
     * @var PrivilegeManagerInterface
     */
    protected $privilegeManager;

    /**
     * @Flow\Inject
     * @var Translator
     */
    protected $translator;

    /**
     * @Flow\Inject
     * @var UserService
     */
    protected $userService;

    /**
     * @Flow\Inject
     * @var LoggerInterface
     */
    protected $logger;

    private ?ControllerContext $controllerContext = null;

    /**
     * Data-source results of the current request, keyed by identifier, node and arguments.
     *
     * @var array<string, list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}>>
     */
    private array $loadedOptions = [];

    /**
     * Passed to data sources that build URIs, as the Neos UI's data-source controller does.
     */
    public function setControllerContext(?ControllerContext $controllerContext): void
    {
        $this->controllerContext = $controllerContext;
    }

    /**
     * Returns null when the inspector shows no select box with options for the property.
     */
    public function getConfiguration(NodeType $nodeType, string $propertyName): ?SelectBoxConfiguration
    {
        $properties = $nodeType->getProperties();
        if (!isset($properties[$propertyName]) || !is_array($properties[$propertyName])) {
            return null;
        }
        $propertyConfiguration = $properties[$propertyName];
        $propertyType = is_string($propertyConfiguration['type'] ?? null) ? $propertyConfiguration['type'] : 'string';
        $inspector = $propertyConfiguration['ui']['inspector'] ?? [];
        $inspector = is_array($inspector) ? $inspector : [];

        return $this->configurationFromInspector($propertyType, $inspector);
    }

    /**
     * @param array<mixed> $inspector The property's `ui.inspector` configuration
     */
    public function configurationFromInspector(string $propertyType, array $inspector): ?SelectBoxConfiguration
    {
        $dataTypeDefaults = $this->inspectorSettings['dataTypes'][$propertyType] ?? [];
        $dataTypeDefaults = is_array($dataTypeDefaults) ? $dataTypeDefaults : [];

        $editor = $inspector['editor'] ?? ($dataTypeDefaults['editor'] ?? null);
        if (is_string($editor) && str_starts_with($editor, self::LEGACY_EDITOR_PREFIX)) {
            $editor = self::EDITOR_PREFIX . substr($editor, strlen(self::LEGACY_EDITOR_PREFIX));
        }
        if ($editor !== self::SELECT_BOX_EDITOR) {
            return null;
        }

        $ownOptions = $inspector['editorOptions'] ?? [];
        // Only a whole expression hides the flags; expressions inside are judged with values and data source
        if (is_string($ownOptions) && self::isClientEval($ownOptions)) {
            return new SelectBoxConfiguration(SelectBoxConfiguration::KIND_UNSUPPORTED, $propertyType, false, false, unsupportedReason: SelectBoxConfiguration::REASON_CLIENT_EVAL);
        }
        if (!is_array($ownOptions)) {
            return null;
        }
        $editorDefaults = $this->inspectorSettings['editors'][self::SELECT_BOX_EDITOR]['editorOptions'] ?? [];
        $dataTypeOptions = $dataTypeDefaults['editorOptions'] ?? [];
        $editorOptions = array_replace(
            is_array($editorDefaults) ? $editorDefaults : [],
            is_array($dataTypeOptions) ? $dataTypeOptions : [],
            $ownOptions
        );

        $multiple = (bool)($editorOptions['multiple'] ?? false);
        $allowEmpty = (bool)($editorOptions['allowEmpty'] ?? false);
        $identifier = $editorOptions['dataSourceIdentifier'] ?? null;
        $uri = $editorOptions['dataSourceUri'] ?? null;

        if (self::isFilled($identifier) || self::isFilled($uri)) {
            return $this->dataSourceConfiguration($propertyType, $multiple, $allowEmpty, $identifier, $uri, $editorOptions);
        }

        $values = $editorOptions['values'] ?? null;
        if (self::isClientEval($values)) {
            return new SelectBoxConfiguration(SelectBoxConfiguration::KIND_UNSUPPORTED, $propertyType, $multiple, $allowEmpty, unsupportedReason: SelectBoxConfiguration::REASON_CLIENT_EVAL);
        }
        if (!is_array($values)) {
            return null;
        }

        return new SelectBoxConfiguration(SelectBoxConfiguration::KIND_STATIC, $propertyType, $multiple, $allowEmpty, $values);
    }

    /**
     * The options an editor sees for the property of the given node, in inspector order. Each value is
     * already converted to what Neos stores.
     *
     * @param Node|null $contextNode The node data sources are asked for: the edited node, or the
     *                               nearest existing ancestor of a node that is not created yet
     * @return list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}>
     * @throws SelectBoxOptionsUnavailableException
     */
    public function getOptions(SelectBoxConfiguration $configuration, ?Node $contextNode): array
    {
        switch ($configuration->kind) {
            case SelectBoxConfiguration::KIND_STATIC:
                $options = $this->normalizeOptions($configuration->values, $configuration);
                if ($configuration->allowEmpty && !$configuration->multiple) {
                    $options[] = ['value' => self::convert($configuration->propertyType, false, ''), 'label' => '', 'group' => null, 'icon' => null, 'disabled' => false];
                }

                return self::withoutDuplicates($options);
            case SelectBoxConfiguration::KIND_DATA_SOURCE:
                return $this->loadDataSourceOptions($configuration, $contextNode);
            default:
                throw new SelectBoxOptionsUnavailableException(
                    SelectBoxOptionsUnavailableException::UNSUPPORTED_SOURCE,
                    'The options of this property are computed in the browser, so only the editor can choose its value in the Neos inspector.'
                );
        }
    }

    /**
     * The value Neos stores when the editor picks an option with this key or value:
     *
     * - integer: a numeric key as int, anything else as null
     * - float: a numeric key as float, anything else as null
     * - boolean: false for "false" (any case) and empty keys, else true
     * - multiple select boxes and every other type: the key as string
     */
    public static function convert(string $propertyType, bool $multiple, mixed $raw): mixed
    {
        if ($multiple) {
            return self::asString($raw);
        }

        switch ($propertyType) {
            case 'integer':
            case 'int':
                if (is_int($raw)) {
                    return $raw;
                }
                return is_numeric($raw) ? (int)$raw : null;
            case 'float':
            case 'double':
                return is_numeric($raw) ? (float)$raw : null;
            case 'boolean':
            case 'bool':
                if (is_bool($raw)) {
                    return $raw;
                }
                $string = self::asString($raw);
                return strtolower($string) === 'false' ? false : (bool)$string;
            default:
                return self::asString($raw);
        }
    }

    /**
     * @param array<string, mixed> $editorOptions
     */
    private function dataSourceConfiguration(string $propertyType, bool $multiple, bool $allowEmpty, mixed $identifier, mixed $uri, array $editorOptions): SelectBoxConfiguration
    {
        $additionalData = $editorOptions['dataSourceAdditionalData'] ?? [];
        if (self::isClientEval($identifier) || self::isClientEval($uri) || self::isClientEval($additionalData)) {
            return new SelectBoxConfiguration(SelectBoxConfiguration::KIND_UNSUPPORTED, $propertyType, $multiple, $allowEmpty, unsupportedReason: SelectBoxConfiguration::REASON_CLIENT_EVAL);
        }

        $arguments = [];
        // The Neos UI prefers the URI over the identifier.
        if (self::isFilled($uri)) {
            $uri = is_scalar($uri) ? trim((string)$uri) : '';
            $path = parse_url($uri, PHP_URL_PATH);
            if (!is_string($path) || preg_match(self::DATA_SOURCE_ROUTE_PATTERN, $path, $matches) !== 1) {
                return new SelectBoxConfiguration(SelectBoxConfiguration::KIND_UNSUPPORTED, $propertyType, $multiple, $allowEmpty, unsupportedReason: SelectBoxConfiguration::REASON_FOREIGN_URI);
            }
            $identifier = rawurldecode($matches[1]);
            $query = parse_url($uri, PHP_URL_QUERY);
            if (is_string($query)) {
                parse_str($query, $arguments);
            }
        }

        $arguments = array_replace($arguments, self::encodeArguments(is_array($additionalData) ? $additionalData : []));
        // The plugin always passes the node being edited, so these never come from configuration.
        unset($arguments['node'], $arguments['dataSourceIdentifier']);

        return new SelectBoxConfiguration(
            SelectBoxConfiguration::KIND_DATA_SOURCE,
            $propertyType,
            $multiple,
            $allowEmpty,
            dataSourceIdentifier: is_scalar($identifier) ? (string)$identifier : '',
            dataSourceArguments: $arguments,
            dataSourceDisableCaching: (bool)($editorOptions['dataSourceDisableCaching'] ?? false)
        );
    }

    /**
     * @return list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}>
     * @throws SelectBoxOptionsUnavailableException
     */
    private function loadDataSourceOptions(SelectBoxConfiguration $configuration, ?Node $contextNode): array
    {
        $identifier = (string)$configuration->dataSourceIdentifier;
        $cacheKey = $identifier . '|' . ($contextNode !== null ? NodeAddress::fromNode($contextNode)->toJson() : '') . '|' . json_encode($configuration->dataSourceArguments) . '|' . $configuration->propertyType . '|' . ($configuration->multiple ? 'm' : 's');
        if (!$configuration->dataSourceDisableCaching && isset($this->loadedOptions[$cacheKey])) {
            return $this->loadedOptions[$cacheKey];
        }

        if (!$this->privilegeManager->isPrivilegeTargetGranted(self::DATA_SOURCE_PRIVILEGE)) {
            throw new SelectBoxOptionsUnavailableException(
                SelectBoxOptionsUnavailableException::DATA_SOURCE_FORBIDDEN,
                'The editor may not load data sources, so they cannot choose this value in the Neos inspector either.'
            );
        }

        $dataSources = DataSourceController::getDataSources($this->objectManager);
        if (!isset($dataSources[$identifier])) {
            throw new SelectBoxOptionsUnavailableException(
                SelectBoxOptionsUnavailableException::UNKNOWN_DATA_SOURCE,
                sprintf('The data source "%s" does not exist on this site.', $identifier)
            );
        }

        try {
            /** @var DataSourceInterface $dataSource */
            $dataSource = new $dataSources[$identifier]();
            if ($this->controllerContext !== null && ObjectAccess::isPropertySettable($dataSource, 'controllerContext')) {
                ObjectAccess::setProperty($dataSource, 'controllerContext', $this->controllerContext);
            }
            $data = $dataSource->getData($contextNode, $configuration->dataSourceArguments);
            // The Neos UI receives the data as JSON; the round trip gives the same shape.
            $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('NEOSidekick: data source "%s" failed: %s', $identifier, $e->getMessage()));
            throw new SelectBoxOptionsUnavailableException(
                SelectBoxOptionsUnavailableException::DATA_SOURCE_FAILED,
                sprintf('The data source "%s" failed: %s', $identifier, mb_substr($e->getMessage(), 0, self::MAX_ERROR_MESSAGE_LENGTH)),
                $e
            );
        }

        $options = self::withoutDuplicates($this->normalizeOptions(is_array($data) ? $data : [], $configuration));
        $this->loadedOptions[$cacheKey] = $options;

        return $options;
    }

    /**
     * Mirrors processSelectBoxOptions of the Neos UI: a list or a map, entries without label skipped,
     * an explicit `value` wins over the key, an `{__identity}` object stands for its identity.
     *
     * @param array<mixed> $data
     * @return list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}>
     */
    private function normalizeOptions(array $data, SelectBoxConfiguration $configuration): array
    {
        $options = [];
        foreach ($data as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $label = $entry['label'] ?? null;
            if (!is_scalar($label) || trim((string)$label) === '') {
                continue;
            }
            $raw = array_key_exists('value', $entry) ? $entry['value'] : $key;
            if (is_array($raw) && is_string($raw['__identity'] ?? null)) {
                $raw = $raw['__identity'];
            }
            if (!is_scalar($raw) && $raw !== null) {
                continue;
            }
            $group = $entry['group'] ?? null;
            $icon = $entry['icon'] ?? null;
            $options[] = [
                'value' => self::convert($configuration->propertyType, $configuration->multiple, $raw),
                'label' => $this->translate(trim((string)$label)),
                'group' => is_scalar($group) && (string)$group !== '' ? $this->translate((string)$group) : null,
                'icon' => is_string($icon) && $icon !== '' ? $icon : null,
                'disabled' => !empty($entry['disabled']),
            ];
        }

        return $options;
    }

    /**
     * Labels like `Vendor.Package:NodeTypes.Teaser:layout.wide` are translated into the editor's interface
     * language, as the Neos UI does.
     */
    private function translate(string $label): string
    {
        $parts = explode(':', $label);
        if (count($parts) !== 3 || str_contains($label, ' ')) {
            return $label;
        }
        [$packageKey, $sourceName, $translationId] = $parts;
        try {
            $translated = $this->translator->translateById(
                $translationId,
                [],
                null,
                new Locale((string)$this->userService->getInterfaceLanguage()),
                str_replace('.', '/', $sourceName),
                $packageKey
            );
        } catch (\Throwable) {
            return $label;
        }

        return is_string($translated) && $translated !== '' ? $translated : $label;
    }

    /**
     * Encodes additional data as the Neos UI puts it into the query string: nulls are dropped,
     * booleans become "true"/"false", other scalars strings.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private static function encodeArguments(array $data): array
    {
        $encoded = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value)) {
                $encoded[$key] = self::encodeArguments($value);
            } elseif (is_bool($value)) {
                $encoded[$key] = $value ? 'true' : 'false';
            } elseif (is_scalar($value)) {
                $encoded[$key] = (string)$value;
            }
        }

        return $encoded;
    }

    /**
     * @param list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}> $options
     * @return list<array{value: mixed, label: string, group: ?string, icon: ?string, disabled: bool}>
     */
    private static function withoutDuplicates(array $options): array
    {
        $seen = [];
        $unique = [];
        foreach ($options as $option) {
            $key = get_debug_type($option['value']) . ':' . var_export($option['value'], true);
            if (isset($seen[$key])) {
                // The inspector lets the editor pick the value through its enabled entry
                if ($unique[$seen[$key]]['disabled'] && !$option['disabled']) {
                    $unique[$seen[$key]] = $option;
                }
                continue;
            }
            $seen[$key] = count($unique);
            $unique[] = $option;
        }

        return $unique;
    }

    private static function asString(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (is_bool($raw)) {
            return $raw ? 'true' : 'false';
        }

        return is_scalar($raw) ? (string)$raw : '';
    }

    private static function isFilled(mixed $value): bool
    {
        return is_string($value) ? trim($value) !== '' : !empty($value);
    }

    private static function isClientEval(mixed $value): bool
    {
        if (is_string($value)) {
            return str_starts_with(ltrim($value), 'ClientEval:');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::isClientEval($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
