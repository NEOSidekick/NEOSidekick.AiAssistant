import {readFileSync} from 'node:fs';
import {afterEach, expect, test, vi} from 'vitest';
import {loadModule} from '../../../testing/neosUiHost.js';
import * as contentDimensions from '../../Service/contentDimensions';

const passThroughDecorator = () => component => component;

function loadSidekickIFrame() {
    return loadModule(readFileSync(new URL('./SidekickIFrame.tsx', import.meta.url), 'utf8'), {
        'react': {PureComponent: class {constructor(props) { this.props = props; }}},
        'react-redux': {connect: passThroughDecorator},
        'prop-types': {__esModule: true, default: new Proxy({}, {get: () => ({isRequired: {}})})},
        '@neos-project/neos-ui-redux-store': {selectors: {}},
        '@neos-project/neos-ui-decorators': {neos: passThroughDecorator},
        '@neos-project/neos-ts-interfaces': {},
        '../../interfaces': {},
        '../../Service/ContentTreeService': {},
        '../../Service/contentDimensions': contentDimensions,
        '../../Service/embedToken': {takeEmbedTokenForFrameLoad: async () => null},
        '../../Service/frameLoadWatch': {createFrameLoadWatch: () => ({start() {}, stop() {}, markLoaded() {}})},
        './FramePlaceholder': {},
    }, 'tsx').default;
}

afterEach(() => {
    vi.unstubAllGlobals();
});

test('the iframe URL tells the assistant that nodes are addressed by Neos 9 node addresses', () => {
    vi.stubGlobal('window', {location: {origin: 'https://backend.example'}});
    const SidekickIFrame = loadSidekickIFrame();
    const frame = new SidekickIFrame({
        configuration: {apiDomain: 'https://app.example', userId: 'u', domain: 'https://example.com', siteName: 'Example', addressSite: 'example', defaultLanguage: 'de', languageDimensionName: 'lang', pluginVersion: '4.0.0'},
        contentTreeService: {getSiteNodeName: () => 'example'},
        activeContentDimensions: {lang: ['en'], language: ['de']},
        interfaceLanguage: 'en',
    });

    const uri = frame.getUri(null);

    expect(uri.searchParams.get('nodeAddressing')).toBe('nodeAddress');
    expect(uri.searchParams.get('pluginVersion')).toBe('4.0.0');
    expect(uri.searchParams.get('contentLanguage')).toBe('en');
    expect(uri.searchParams.get('languageDimensionName')).toBe('lang');
    expect(uri.searchParams.get('siteNodeName')).toBe('example');
    expect(uri.searchParams.get('addressSite')).toBe('example');
});
