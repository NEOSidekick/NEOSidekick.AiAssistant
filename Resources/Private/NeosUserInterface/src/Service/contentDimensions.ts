type Translate = (label: string) => string;

/**
 * The active content language: the first value of the configured language dimension
 * (`language` when the configuration does not name one), else the plugin's default language.
 */
export function activeContentLanguage(
    activeContentDimensions: Record<string, string[] | undefined>,
    configuration: {languageDimensionName?: string; defaultLanguage: string}
): string {
    const languageValues = activeContentDimensions[configuration.languageDimensionName || 'language'];
    return languageValues?.[0] ?? configuration.defaultLanguage;
}

/**
 * The dimension values a node was read in, from its context path (in Neos 9 the serialized node
 * address), or null if the context path is no node address.
 */
export function nodeDimensionValues(contextPath: string | undefined): Record<string, string[]> | null {
    let dimensionSpacePoint: unknown;
    try {
        dimensionSpacePoint = JSON.parse(contextPath ?? '')?.dimensionSpacePoint;
    } catch {
        return null;
    }
    if (Array.isArray(dimensionSpacePoint)) {
        // PHP serializes the empty dimension space point as []
        return dimensionSpacePoint.length === 0 ? {} : null;
    }
    if (!isRecord(dimensionSpacePoint)) {
        return null;
    }
    return Object.fromEntries(Object.entries(dimensionSpacePoint).map(([name, value]) => [name, [String(value)]]));
}

/**
 * Whether a node is in the active content dimensions. Right after a dimension switch the Neos UI
 * already reports the new dimensions as active while it still shows the node in the previous ones.
 * A context path that cannot be read counts as matching.
 */
export function showsActiveDimensions(
    contextPath: string | undefined,
    activeContentDimensions: Record<string, string[] | undefined>
): boolean {
    const dimensionValues = nodeDimensionValues(contextPath);
    return dimensionValues === null || Object.entries(dimensionValues).every(([name, values]) => activeContentDimensions[name]?.[0] === values[0]);
}

/**
 * The content dimension configuration with dimension and preset labels translated: they may be
 * XLIFF ids the server could not translate, and the assistant should get the labels the editor
 * sees in the dimension switcher.
 */
export function translateContentDimensionLabels(contentDimensions: unknown, translate: Translate): unknown {
    if (!isRecord(contentDimensions)) {
        return null;
    }

    const translateLabel = (configuration: Record<string, unknown>): Record<string, unknown> => {
        if (typeof configuration.label !== 'string') {
            return configuration;
        }
        try {
            return {...configuration, label: translate(configuration.label)};
        } catch {
            return configuration;
        }
    };

    return mapRecords(contentDimensions, dimension => {
        const translatedDimension = translateLabel(dimension);
        return isRecord(dimension.presets)
            ? {...translatedDimension, presets: mapRecords(dimension.presets, translateLabel)}
            : translatedDimension;
    });
}

function mapRecords(records: Record<string, unknown>, map: (record: Record<string, unknown>) => unknown): Record<string, unknown> {
    return Object.fromEntries(Object.entries(records).map(([key, value]) => [key, isRecord(value) ? map(value) : value]));
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}
