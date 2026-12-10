/**
 * The two kinds of Neos 8 site the plugin runs on. Tests that parse or build context paths run
 * against both, because about a third of our websites have no content dimensions.
 *
 * Without dimensions, Neos 8 ends a context path with the workspace (`/sites/example@user-editor`),
 * and PHP serializes the empty dimension maps as `[]` or `{}`.
 */
export const neosSites = [
    {
        name: 'with content dimensions',
        context: 'user-editor;language=de',
        contentDimensions: {
            byName: {language: {label: 'Language', presets: {de: {label: 'Deutsch', values: ['de']}}}},
            active: {language: ['de']},
        },
    },
    {
        name: 'without content dimensions ([])',
        context: 'user-editor',
        contentDimensions: {byName: [], active: []},
    },
    {
        name: 'without content dimensions ({})',
        context: 'user-editor',
        contentDimensions: {byName: {}, active: {}},
    },
];

export const siteWithDimensions = neosSites[0];
