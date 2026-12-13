import {describe, expect, it} from 'vitest';
import {activeContentLanguage, nodeDimensionValues, showsActiveDimensions, translateContentDimensionLabels} from './contentDimensions';

describe('translateContentDimensionLabels', () => {
    const translations: Record<string, string> = {
        'Vendor.Site:Main:dimension.language': 'Sprachen',
        'Vendor.Site:Main:language.de': 'Deutsch',
    };
    const translate = (label: string): string => translations[label] ?? label;

    it('translates dimension and preset labels and keeps the rest of the configuration', () => {
        const contentDimensions = {
            language: {
                label: 'Vendor.Site:Main:dimension.language',
                defaultPreset: 'de',
                presets: {
                    de: {label: 'Vendor.Site:Main:language.de', values: ['de'], uriSegment: 'de'},
                    en: {label: 'English', values: ['en'], options: {translationStrategy: 'sync'}},
                    removed: null,
                },
            },
        };

        expect(translateContentDimensionLabels(contentDimensions, translate)).toEqual({
            language: {
                label: 'Sprachen',
                defaultPreset: 'de',
                presets: {
                    de: {label: 'Deutsch', values: ['de'], uriSegment: 'de'},
                    en: {label: 'English', values: ['en'], options: {translationStrategy: 'sync'}},
                    removed: null,
                },
            },
        });
    });

    it('keeps a label the registry cannot handle', () => {
        const failingTranslate = (): string => {
            throw new Error('Malformed translation id');
        };

        expect(translateContentDimensionLabels({language: {label: 'Sprache: alle', presets: {}}}, failingTranslate))
            .toEqual({language: {label: 'Sprache: alle', presets: {}}});
    });

    it('reports no configuration for installations without content dimensions', () => {
        expect(translateContentDimensionLabels(undefined, translate)).toBeNull();
        expect(translateContentDimensionLabels([], translate)).toBeNull();
    });
});

describe('activeContentLanguage', () => {
    it('reads the language from the configured language dimension', () => {
        expect(activeContentLanguage({lang: ['de_CH', 'de'], language: ['fr']}, {languageDimensionName: 'lang', defaultLanguage: 'en'})).toBe('de_CH');
    });

    it('reads the language dimension when no name is configured', () => {
        expect(activeContentLanguage({language: ['fr']}, {defaultLanguage: 'en'})).toBe('fr');
    });

    it('falls back to the default language without a language dimension', () => {
        expect(activeContentLanguage({country: ['at']}, {languageDimensionName: 'lang', defaultLanguage: 'en'})).toBe('en');
    });

    it('falls back to the default language when the language dimension has no value', () => {
        expect(activeContentLanguage({language: []}, {defaultLanguage: 'en'})).toBe('en');
    });
});

// A Neos 9 context path is the serialized node address; an empty dimension space point is
// serialized by PHP as [].
const nodeAddress = (dimensionSpacePoint: unknown): string => JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint, aggregateId: 'cfd828ae-4540-4ad1-852f-36a2a2324fde'});

describe('nodeDimensionValues', () => {
    it('reads the dimension space point of a node address', () => {
        expect(nodeDimensionValues(nodeAddress({language: 'de_CH'}))).toEqual({language: ['de_CH']});
    });

    it('reads every dimension', () => {
        expect(nodeDimensionValues(nodeAddress({country: 'ch', language: 'de_CH'}))).toEqual({country: ['ch'], language: ['de_CH']});
    });

    it('reads dimensions with custom names', () => {
        expect(nodeDimensionValues(nodeAddress({lang: 'fr'}))).toEqual({lang: ['fr']});
    });

    it('reads the empty dimension space point', () => {
        expect(nodeDimensionValues(nodeAddress([]))).toEqual({});
        expect(nodeDimensionValues(nodeAddress({}))).toEqual({});
    });

    it('returns null when the context path is no node address', () => {
        expect(nodeDimensionValues(undefined)).toBeNull();
        expect(nodeDimensionValues('/sites/example@user-editor;language=de')).toBeNull();
        expect(nodeDimensionValues(JSON.stringify({aggregateId: 'x'}))).toBeNull();
    });
});

describe('showsActiveDimensions', () => {
    it('accepts a node in the active dimensions', () => {
        expect(showsActiveDimensions(nodeAddress({country: 'ch', language: 'de_CH'}), {country: ['ch'], language: ['de_CH', 'de']})).toBe(true);
    });

    it('refuses a node in another value of any dimension', () => {
        expect(showsActiveDimensions(nodeAddress({country: 'ch', language: 'de'}), {country: ['at'], language: ['de']})).toBe(false);
        expect(showsActiveDimensions(nodeAddress({lang: 'de'}), {lang: ['en']})).toBe(false);
    });

    it('accepts nodes without dimensions and context paths it cannot read', () => {
        expect(showsActiveDimensions(nodeAddress([]), {})).toBe(true);
        expect(showsActiveDimensions(undefined, {language: ['de']})).toBe(true);
    });
});
