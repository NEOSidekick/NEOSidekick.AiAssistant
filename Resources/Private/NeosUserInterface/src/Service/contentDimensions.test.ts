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

// A Neos 8 context path: `path@workspace;dimension=value,fallback&dimension=value`. Neos does
// not URL-encode it.
describe('nodeDimensionValues', () => {
    it('reads the dimension values with their fallbacks', () => {
        expect(nodeDimensionValues('/sites/example/home@user-editor;language=de_CH,de')).toEqual({language: ['de_CH', 'de']});
    });

    it('reads every dimension', () => {
        expect(nodeDimensionValues('/sites/example/home@user-editor;country=ch&language=de_CH,de')).toEqual({country: ['ch'], language: ['de_CH', 'de']});
    });

    it('reads dimensions with custom names', () => {
        expect(nodeDimensionValues('/sites/example/home@user-editor;lang=fr')).toEqual({lang: ['fr']});
    });

    it('reads values as they are', () => {
        expect(nodeDimensionValues('/sites/example/home@user-editor;language=100%,de')).toEqual({language: ['100%', 'de']});
    });

    it('returns null when the context path names no dimensions', () => {
        expect(nodeDimensionValues(undefined)).toBeNull();
        expect(nodeDimensionValues('/sites/example/home@user-editor')).toBeNull();
    });
});

describe('showsActiveDimensions', () => {
    it('accepts a node in the active dimensions', () => {
        expect(showsActiveDimensions('/sites/example/home@user-editor;country=ch&language=de_CH,de', {country: ['ch'], language: ['de_CH', 'de']})).toBe(true);
    });

    it('refuses a node in another value of any dimension', () => {
        expect(showsActiveDimensions('/sites/example/home@user-editor;country=ch&language=de', {country: ['at'], language: ['de']})).toBe(false);
        expect(showsActiveDimensions('/sites/example/home@user-editor;lang=de', {lang: ['en']})).toBe(false);
    });

    it('accepts nodes without dimensions and context paths it cannot read', () => {
        expect(showsActiveDimensions('/sites/example/home@user-editor', {})).toBe(true);
        expect(showsActiveDimensions(undefined, {language: ['de']})).toBe(true);
    });

    it('does not throw for values that are not URL-encoded', () => {
        expect(showsActiveDimensions('/sites/example/home@user-editor;language=100%,de', {language: ['100%']})).toBe(true);
    });
});
