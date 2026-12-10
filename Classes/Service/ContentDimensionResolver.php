<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\ContentRepository\Core\Dimension\ContentDimension;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\Dimension\ContentDimensionSourceInterface;
use Neos\ContentRepository\Core\Dimension\ContentDimensionValue;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\DimensionSpace\InterDimensionalVariationGraph;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\EelHelper\TranslationHelper;
use Neos\Neos\Domain\Model\Site;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;

/**
 * Turns the content dimensions an API caller asks for into the dimension space point the agent API
 * reads and writes in, and is the one place that decides which dimensions the agent API accepts.
 *
 * The content repository answers a dimension space point outside its variation graph with an
 * empty subgraph or refuses the command with a technical error. So every endpoint of the agent API
 * resolves its dimensions here first: each named dimension must be a configured value, every
 * dimension that is not named gets the value of the site's default dimension space point, the
 * combination must be allowed by the constraints, and anything else is an error for the caller.
 * Nothing is silently replaced.
 *
 * Callers name a value as a string or, like the Neos 8 API, as a list whose first value counts
 * (`{"language": ["de_CH", "de"]}`); results name every value with its fallback chain in that list form.
 *
 * @Flow\Scope("singleton")
 */
class ContentDimensionResolver
{
    private const SYNC_TRANSLATION_STRATEGY = 'sync';
    private const MAX_PRESETS_IN_MESSAGE = 30;

    #[Flow\Inject]
    protected ContentRepositoryProvider $contentRepositoryProvider;

    #[Flow\InjectConfiguration(path: 'languageDimensionName')]
    protected ?string $languageDimensionName = null;

    /**
     * @param mixed $requested The caller's dimensions, e.g. `{"language": ["en_UK"]}` or `{"language": "en_UK"}`; null and `[]` name none
     * @param string $fieldName How the error messages name the argument
     * @param Site|null $site The site of the request, whose default dimension space point fills in what is not named
     * @throws InvalidContentDimensionsException
     */
    public function resolve(mixed $requested, string $fieldName = 'dimensions', ?Site $site = null): DimensionSpacePoint
    {
        $dimensions = $this->getContentDimensions();
        $requestedValues = $this->parseRequested($requested, $fieldName);
        $defaultDimensionSpacePoint = $this->getDefaultDimensionSpacePoint($site);
        if ($requestedValues === []) {
            // Naming no dimension is the site's own default, which is not for this API to refuse.
            return $defaultDimensionSpacePoint;
        }

        $coordinates = [];
        foreach ($requestedValues as $dimensionName => $value) {
            $dimension = $dimensions[$dimensionName] ?? null;
            if ($dimension === null) {
                throw new InvalidContentDimensionsException($dimensions === []
                    ? sprintf('This site has no content dimensions, but "%s" names "%s". Omit "%s".', $fieldName, $dimensionName, $fieldName)
                    : sprintf(
                        '"%s" is not a content dimension of this site. Configured dimensions: %s.',
                        $dimensionName,
                        implode(', ', array_keys($dimensions))
                    ), 1764230401);
            }
            if ($dimension->getValue($value) === null) {
                throw new InvalidContentDimensionsException(sprintf(
                    '%s is not a configured preset of the "%s" dimension. Use the values of one of: %s.',
                    json_encode([$value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $dimensionName,
                    $this->describePresets($dimension)
                ), 1764230402);
            }
            $coordinates[$dimensionName] = $value;
        }

        $defaultedDimensionNames = [];
        foreach (array_keys($dimensions) as $dimensionName) {
            if (!isset($coordinates[$dimensionName])) {
                $defaultedDimensionNames[] = $dimensionName;
                $coordinates[$dimensionName] = (string)$defaultDimensionSpacePoint->getCoordinate(new ContentDimensionId($dimensionName));
            }
        }

        $dimensionSpacePoint = DimensionSpacePoint::fromArray($coordinates);
        if (!$this->getVariationGraph()->getDimensionSpacePoints()->contains($dimensionSpacePoint)) {
            $this->refuseCombination($dimensions, $coordinates, $defaultedDimensionNames);
        }

        return $dimensionSpacePoint;
    }

    /**
     * The dimensions a result was read or written in, in the list form the API accepts: every value
     * followed by the values it falls back to.
     *
     * @return array<string, array<int, string>>
     */
    public function describeDimensionSpacePoint(DimensionSpacePoint $dimensionSpacePoint): array
    {
        $description = [];
        foreach ($this->getContentDimensions() as $dimensionName => $dimension) {
            $value = $dimension->getValue((string)$dimensionSpacePoint->getCoordinate($dimension->id));
            if ($value !== null) {
                $description[$dimensionName] = $this->fallbackChain($dimension, $value);
            }
        }

        return $description;
    }

    /**
     * The language of a dimension space point: its value in the configured language dimension,
     * or null when the site has no such dimension.
     */
    public function languageOf(DimensionSpacePoint $dimensionSpacePoint): ?string
    {
        $language = $dimensionSpacePoint->getCoordinate(new ContentDimensionId($this->languageDimensionName ?: 'language'));

        return $language !== null && $language !== '' ? $language : null;
    }

    /**
     * Why nothing may be written into this dimension space point, or null when writing is fine.
     *
     * Sitegeist.LostInTranslation re-translates a value with `options.translationStrategy: sync`
     * from the default value each time a node is published there, which overwrites the node in the
     * sync language: a change written there is lost. Reading stays allowed.
     */
    public function findSyncPresetWriteRefusal(DimensionSpacePoint $dimensionSpacePoint, ?Site $site = null): ?string
    {
        $defaultDimensionSpacePoint = $this->getDefaultDimensionSpacePoint($site);
        foreach ($this->getContentDimensions() as $dimensionName => $dimension) {
            $value = $dimension->getValue((string)$dimensionSpacePoint->getCoordinate($dimension->id));
            $defaultValue = $dimension->getValue((string)$defaultDimensionSpacePoint->getCoordinate($dimension->id));
            if ($value === null || $defaultValue === null || !$this->isSyncPreset($value, $defaultValue)) {
                continue;
            }

            return sprintf(
                'Not applied: %1$s "%2$s" is a sync preset. It is re-translated automatically from %1$s "%3$s" each time a page '
                . 'is published there, so a change made in "%2$s" would be overwritten. Make the change in %1$s "%3$s" instead '
                . '(dimensions %4$s) and say that "%2$s" follows automatically once that page is published.',
                $dimensionName,
                $value->value,
                $defaultValue->value,
                json_encode(
                    [$dimensionName => $this->fallbackChain($dimension, $defaultValue)],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                )
            );
        }

        return null;
    }

    /**
     * The content dimensions of this installation as an API caller needs them to choose one, in
     * the shape of Neos 8 presets: one preset per value, with its label, its fallback chain, whether
     * it is kept in sync and what it cannot be combined with. Empty when the site has no content
     * dimensions.
     *
     * @return array<string, array{label: string, defaultPreset: string, presets: array<string, array<string, mixed>>}>
     */
    public function describeConfiguration(?Site $site = null): array
    {
        $defaultDimensionSpacePoint = $this->getDefaultDimensionSpacePoint($site);
        $description = [];
        foreach ($this->getContentDimensions() as $dimensionName => $dimension) {
            $defaultValue = $dimension->getValue((string)$defaultDimensionSpacePoint->getCoordinate($dimension->id));
            $presets = [];
            foreach ($dimension->values as $value) {
                $presets[$value->value] = [
                    'label' => $this->translateLabel($value->getConfigurationValue('label'), $value->value),
                    'values' => $this->fallbackChain($dimension, $value),
                    'sync' => $defaultValue !== null && $this->isSyncPreset($value, $defaultValue),
                ];
                $constraints = $this->describeConstraints($value);
                if ($constraints !== []) {
                    $presets[$value->value]['constraints'] = $constraints;
                }
            }

            $description[$dimensionName] = [
                'label' => $this->translateLabel($dimension->getConfigurationValue('label'), $dimensionName),
                'defaultPreset' => $defaultValue?->value ?? '',
                'presets' => $presets,
            ];
        }

        return $description;
    }

    protected function getContentDimensionSource(): ContentDimensionSourceInterface
    {
        return $this->contentRepositoryProvider->getContentRepository()->getContentDimensionSource();
    }

    protected function getVariationGraph(): InterDimensionalVariationGraph
    {
        return $this->contentRepositoryProvider->getContentRepository()->getVariationGraph();
    }

    /**
     * @return array<string, ContentDimension>
     */
    private function getContentDimensions(): array
    {
        $dimensions = [];
        foreach ($this->getContentDimensionSource()->getContentDimensionsOrderedByPriority() as $dimension) {
            $dimensions[$dimension->id->value] = $dimension;
        }

        return $dimensions;
    }

    /**
     * The dimension space point the Neos UI opens a site in: the site's configured
     * `contentDimensions.defaultDimensionSpacePoint` (where Neos puts the Neos 8 dimension
     * `default`), else, as without a site, the most general dimension space point.
     */
    private function getDefaultDimensionSpacePoint(?Site $site): DimensionSpacePoint
    {
        $siteDefault = $site?->getConfiguration()->defaultDimensionSpacePoint;
        if ($siteDefault !== null && $this->getVariationGraph()->getDimensionSpacePoints()->contains($siteDefault)) {
            return $siteDefault;
        }
        $rootGeneralizations = $this->getVariationGraph()->getRootGeneralizations();

        return reset($rootGeneralizations) ?: DimensionSpacePoint::createWithoutDimensions();
    }

    /**
     * @return array<string, string>
     * @throws InvalidContentDimensionsException
     */
    private function parseRequested(mixed $requested, string $fieldName): array
    {
        if ($requested === null || $requested === []) {
            return [];
        }
        if (!is_array($requested) || array_is_list($requested)) {
            throw new InvalidContentDimensionsException(
                sprintf('"%s" must be an object such as {"language": ["en"]}.', $fieldName),
                1764230403
            );
        }

        $requestedValues = [];
        foreach ($requested as $dimensionName => $values) {
            if ($values === []) {
                // named without a value: treated like a dimension that is not named
                continue;
            }
            if (is_string($values)) {
                $values = [$values];
            }
            if (!is_array($values) || !array_is_list($values)) {
                throw new InvalidContentDimensionsException(sprintf(
                    'In "%s", "%s" must be a list with the values of a preset, e.g. {"%s": ["en"]}.',
                    $fieldName,
                    $dimensionName,
                    $dimensionName
                ), 1764230404);
            }
            foreach ($values as $value) {
                if (!is_string($value) || trim($value) === '') {
                    throw new InvalidContentDimensionsException(sprintf(
                        'In "%s", the values of "%s" must be non-empty strings, e.g. {"%s": ["en"]}.',
                        $fieldName,
                        $dimensionName,
                        $dimensionName
                    ), 1764230405);
                }
            }

            $requestedValues[(string)$dimensionName] = trim($values[0]);
        }

        return $requestedValues;
    }

    /**
     * @param array<string, ContentDimension> $dimensions
     * @param array<string, string> $coordinates
     * @param array<int, string> $defaultedDimensionNames Dimensions the caller did not name
     * @throws InvalidContentDimensionsException
     */
    private function refuseCombination(array $dimensions, array $coordinates, array $defaultedDimensionNames): never
    {
        // The variation graph only answers for the whole combination; checking the pairs names the one to change.
        $dimensionNames = array_keys($dimensions);
        foreach ($dimensionNames as $index => $dimensionName) {
            foreach (array_slice($dimensionNames, $index + 1) as $otherDimensionName) {
                $value = $dimensions[$dimensionName]->getValue($coordinates[$dimensionName]);
                $otherValue = $dimensions[$otherDimensionName]->getValue($coordinates[$otherDimensionName]);
                if (
                    $value === null || $otherValue === null
                    || ($value->canBeCombinedWith($dimensions[$otherDimensionName]->id, $otherValue)
                        && $otherValue->canBeCombinedWith($dimensions[$dimensionName]->id, $value))
                ) {
                    continue;
                }

                $defaulted = array_values(array_intersect([$dimensionName, $otherDimensionName], $defaultedDimensionNames));

                throw new InvalidContentDimensionsException(sprintf(
                    'This site does not allow %s "%s" together with %s "%s".%s Choose an allowed combination.',
                    $dimensionName,
                    $value->value,
                    $otherDimensionName,
                    $otherValue->value,
                    $defaulted === [] ? '' : sprintf(
                        ' "%s" was not named, so its default preset was used.',
                        implode('" and "', $defaulted)
                    )
                ), 1764230406);
            }
        }

        throw new InvalidContentDimensionsException(
            'This site does not allow this combination of content dimensions. Choose an allowed combination.',
            1764230407
        );
    }

    /**
     * The default value is the source of the translation and never a target, whatever its own
     * strategy says.
     */
    private function isSyncPreset(ContentDimensionValue $value, ContentDimensionValue $defaultValue): bool
    {
        return $value->value !== $defaultValue->value
            && $value->getConfigurationValue('options.translationStrategy') === self::SYNC_TRANSLATION_STRATEGY;
    }

    /**
     * @return array<int, string> The value, then the values it falls back to
     */
    private function fallbackChain(ContentDimension $dimension, ContentDimensionValue $value): array
    {
        $chain = [];
        for ($current = $value; $current !== null; $current = $dimension->getGeneralization($current)) {
            $chain[] = $current->value;
        }

        return $chain;
    }

    /**
     * @return array<string, array<string, bool>> `{<otherDimension>: {<value | "*">: allowed}}`
     */
    private function describeConstraints(ContentDimensionValue $value): array
    {
        $description = [];
        foreach ($value->constraints as $dimensionName => $constraints) {
            $rules = ($constraints->isWildcardAllowed ? [] : ['*' => false]) + $constraints->identifierRestrictions;
            if ($rules !== []) {
                $description[(string)$dimensionName] = $rules;
            }
        }

        return $description;
    }

    private function describePresets(ContentDimension $dimension): string
    {
        $values = array_values($dimension->values->values);
        $descriptions = [];
        foreach (array_slice($values, 0, self::MAX_PRESETS_IN_MESSAGE) as $value) {
            $descriptions[] = sprintf(
                '%s ("%s")',
                json_encode($this->fallbackChain($dimension, $value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $this->translateLabel($value->getConfigurationValue('label'), $value->value)
            );
        }
        if (count($values) > self::MAX_PRESETS_IN_MESSAGE) {
            $descriptions[] = sprintf('%d more', count($values) - self::MAX_PRESETS_IN_MESSAGE);
        }

        return implode(', ', $descriptions);
    }

    /**
     * Labels may be XLIFF ids (`Vendor.Site:Main:language`); a caller should get the label the
     * editor sees in the dimension switcher.
     */
    private function translateLabel(mixed $label, string $fallback): string
    {
        if (!is_string($label) || trim($label) === '') {
            return $fallback;
        }
        if (preg_match('/^[\w.]+:[\w.\/]+:.+$/', $label) !== 1) {
            return $label;
        }

        try {
            $translatedLabel = (new TranslationHelper())->translate($label);
        } catch (\Throwable) {
            return $label;
        }

        return is_string($translatedLabel) && $translatedLabel !== '' ? $translatedLabel : $label;
    }
}
