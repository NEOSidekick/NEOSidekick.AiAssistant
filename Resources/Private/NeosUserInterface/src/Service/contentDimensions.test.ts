import {describe, expect, it} from 'vitest';
import {activeContentLanguage, translateContentDimensionLabels} from './contentDimensions';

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
