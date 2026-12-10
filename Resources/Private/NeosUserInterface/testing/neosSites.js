/**
 * The kinds of Neos 9 site the plugin runs on. Tests that build or compare node addresses run
 * against all of them, because about a third of our websites have no content dimensions.
 *
 * Without dimensions the dimension space point of a node address is empty, and PHP serializes
 * it as `{}` or as `[]`.
 */
export const neosSites = [
    {name: 'with content dimensions', dimensionSpacePoint: {language: 'de'}},
    {name: 'without content dimensions ({})', dimensionSpacePoint: {}},
    {name: 'without content dimensions ([])', dimensionSpacePoint: []},
];

export const siteWithDimensions = neosSites[0];
