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
 * The language a node was read in, from its context path (`path@workspace;language=de,mul`: the
 * first value is the one shown), or null if the context path names no language.
 */
export function nodeContentLanguage(
    contextPath: string | undefined,
    configuration: {languageDimensionName?: string}
): string | null {
    const dimensions = contextPath?.split(';')[1] ?? '';
    const dimensionName = configuration.languageDimensionName || 'language';
    const values = dimensions.split('&').find(dimension => dimension.split('=')[0] === dimensionName)?.split('=')[1];
    return values ? decodeURIComponent(values.split(',')[0]) : null;
}

/**
 * The content dimension configuration as the Neos UI holds it (`cr.contentDimensions.byName`),
 * with dimension and preset labels translated: they may be XLIFF ids, and the assistant should
 * get the labels the editor sees in the dimension switcher.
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
