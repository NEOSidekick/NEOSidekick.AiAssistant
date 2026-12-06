import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {afterEach, test, vi} from 'vitest';
import {loadModule} from '../testing/neosUiHost.js';

// What the plugin's bootstrap hands to its services and message handlers. Every service is a
// recorder here; their behaviour has tests of its own.

const frontendConfiguration = {
    'NEOSidekick.AiAssistant': {enabled: true, defaultLanguage: 'en', apiDomain: 'https://app.example.test'},
};

function createRegistry() {
    const entries = new Map();
    return {get: key => entries.get(key), set: (key, value) => entries.set(key, value)};
}

/** Runs the manifest's bootstrap like the Neos UI does and returns what it set up. */
function bootPlugin({neosUiConfiguration, isContentTreeRequest = () => true} = {}) {
    vi.stubGlobal('document', {createElement: () => ({}), head: {appendChild: () => undefined}});
    vi.stubGlobal('window', {});
    const noop = () => undefined;
    const created = {};
    const handlers = {
        embedTokenRequest: vi.fn(() => false),
        contentTreeRequest: vi.fn(isContentTreeRequest),
        silentAuthorize: vi.fn(),
    };
    let bootstrap;
    let onMessage;

    loadModule(readFileSync(new URL('./manifest.tsx', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-extensibility': {
            __esModule: true,
            default: (_name, _options, callback) => { bootstrap = callback; },
            SynchronousRegistry: function SynchronousRegistry() { return createRegistry(); },
        },
        '@neos-project/neos-ui-backend-connector': {fetchWithErrorHandling: {}},
        './Service/silentAuthorization': {
            createSilentAuthorizationService: () => ({authorize: noop}),
            createSilentAuthorizeHandler: () => handlers.silentAuthorize,
        },
        './Service/embedToken': {
            createEmbedTokenRequestHandler: () => handlers.embedTokenRequest,
            fetchEmbedToken: noop,
            prefetchEmbedToken: noop,
        },
        './Service/ApiService': {createApiService: () => ({})},
        './Service/ContentService': {createContentService: () => ({})},
        './Service/ContentCanvasService': {
            createContentCanvasService: (...parameters) => {
                created.contentCanvasService = parameters;
                return {};
            },
        },
        './Service/IFrameApiService': {
            createIFrameApiService: () => ({
                listenToMessages: listener => { onMessage = listener; },
                notifySilentAuthorizationResult: noop,
            }),
        },
        './Service/ContentTreeService': {ContentTreeService: function ContentTreeService() {}},
        './Service/contentTreeRequest': {createContentTreeRequestHandler: () => handlers.contentTreeRequest},
        './actions': {reducer: noop},
        './manifest.editors': {__esModule: true, default: noop},
        './manifest.chatSidebar': {__esModule: true, default: noop},
        './manifest.watchPageContent': {__esModule: true, default: noop},
        './manifest.richToolbarIcon': {__esModule: true, default: noop},
        './Sagas/PreloadContentTree': {createPreloadContentTreeSaga: noop},
        './manifest.chatSidebar.css': {},
    }, 'tsx');

    const globalRegistry = createRegistry();
    globalRegistry.set('reducers', createRegistry());
    globalRegistry.set('sagas', createRegistry());
    const store = {getState: () => ({})};
    bootstrap(globalRegistry, {store, frontendConfiguration, configuration: neosUiConfiguration});

    return {created, handlers, onMessage, store};
}

afterEach(() => {
    vi.unstubAllGlobals();
});

test('hands the page tree settings of the Neos UI to the content canvas service', () => {
    const nodeTree = {loadingDepth: 2, presets: {default: {baseNodeType: 'Acme.Site:Page'}}};
    const {created, store} = bootPlugin({neosUiConfiguration: {nodeTree}});

    assert.equal(created.contentCanvasService[1], store);
    assert.equal(created.contentCanvasService[3], nodeTree);
});

test('answers a content tree request of the assistant and hands it to no other handler', () => {
    const {handlers, onMessage} = bootPlugin();
    const message = {data: {version: '1.0', eventName: 'get-content-tree', data: {requestId: 'chat-1:1'}}};

    onMessage(message);

    assert.deepEqual(handlers.contentTreeRequest.mock.calls, [[message]]);
    assert.equal(handlers.silentAuthorize.mock.calls.length, 0);
});

test('hands a message that is no content tree request on to the silent authorization', () => {
    const {handlers, onMessage} = bootPlugin({isContentTreeRequest: () => false});
    const message = {data: {eventName: 'neosidekick-silent-authorize', data: {state: 'state-1'}}};

    onMessage(message);

    assert.deepEqual(handlers.silentAuthorize.mock.calls, [[message]]);
});
