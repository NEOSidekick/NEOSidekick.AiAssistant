import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {afterEach, test, vi} from 'vitest';
import {loadModule} from '../testing/neosUiHost.js';

// The page context the plugin sends to the assistant whenever the canvas changes. Neos sets
// the canvas source and merges the page's nodes once the guest frame has loaded, so a run
// that finds the canvas still loading can skip: the next action brings the loaded page.

const actionTypes = {
    UI: {ContentCanvas: {SET_SRC: 'SET_SRC', RELOAD: 'RELOAD'}},
    CR: {Nodes: {MERGE: 'MERGE'}},
};

const documentNode = {
    contextPath: '/sites/site/training/bergab@user-editor;language=de',
    identifier: 'bergab',
    nodeType: 'Neos.Neos:Document',
    properties: {title: 'Bergab'},
};

function loadWatcher({guestFrameDocument}) {
    const sagas = new Map();
    const updateWebContext = vi.fn();
    const contentService = {
        getLoadedGuestFrameDocument: vi.fn(() => guestFrameDocument.current),
        getCurrentDocumentNode: () => documentNode,
        getCurrentDocumentTargetAudience: async () => '',
        getCurrentDocumentPageBriefing: async () => '',
        getCurrentDocumentFocusKeyword: async () => '',
    };
    const nodeTypesRegistry = {getRole: () => 'Neos.Neos:Document', getSubTypesOf: () => ['Neos.Neos:Document']};
    const globalRegistry = {
        get: name => name === 'sagas'
            ? {set: (key, value) => sagas.set(key, value)}
            : nodeTypesRegistry,
    };
    const store = {
        getState: () => ({
            ui: {contentCanvas: {previewUrl: 'https://example.test/bergab'}},
            cr: {nodes: {byContextPath: {[documentNode.contextPath]: documentNode}}, workspaces: {personalWorkspace: {name: 'user-editor'}}},
        }),
    };

    const initialize = loadModule(readFileSync(new URL('./manifest.watchPageContent.tsx', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-redux-store': {
            actionTypes,
            selectors: {CR: {ContentDimensions: {active: () => ({language: ['de']})}}},
        },
        'redux-saga/effects': {takeLatest: (types, worker) => ({types, worker})},
        './Service/ContentService': {},
        './Service/IFrameApiService': {},
        './Sagas/NodeCreated': {createWatchNodeCreatedSaga: () => null},
        './Sagas/NodeRemoved': {createWatchNodeRemovedSaga: () => null},
        '@neos-project/neos-ui': {},
        // Sends at once instead of 500 ms later; the debounce has nothing to do with these tests.
        'lodash': {debounce: fn => fn},
    }).default;

    initialize(globalRegistry, store, {updateWebContext}, contentService);
    const {worker} = sagas.get('NEOSidekick.AiAssistant/watchDocumentNodeChange').saga().next().value;

    return {
        updateWebContext,
        contentService,
        run: async type => {
            const iterator = worker({type});
            for (let result = await iterator.next(); !result.done; result = await iterator.next()) {
                // The worker yields nothing; it only awaits.
            }
        },
    };
}

afterEach(() => {
    vi.useRealTimers();
});

test('a canvas that is still loading is skipped without an error and without waiting', async () => {
    vi.useFakeTimers();
    const watcher = loadWatcher({guestFrameDocument: {current: null}});

    // Before, this run polled for up to 15 s and then rejected with
    // "The page content did not finish loading.", logged as an uncaught error.
    await watcher.run('SET_SRC');

    assert.equal(watcher.updateWebContext.mock.calls.length, 0);
    assert.equal(vi.getTimerCount(), 0);
});

test('the page change seen while loading is sent with the loaded page', async () => {
    const guestFrameDocument = {current: null};
    const watcher = loadWatcher({guestFrameDocument});

    await watcher.run('SET_SRC');
    guestFrameDocument.current = {title: 'Bergab - Site', body: {innerHTML: '<h1>Bergab laufen lernen</h1>'}};
    await watcher.run('MERGE');

    assert.equal(watcher.updateWebContext.mock.calls.length, 1);
    const [isNewPage, data] = watcher.updateWebContext.mock.calls[0];
    assert.equal(isNewPage, true);
    assert.equal(data.documentNodeId, 'bergab');
    assert.equal(data.title, 'Bergab');
    assert.equal(data.content, '<h1>Bergab laufen lernen</h1>');
});

test('later updates of the same page are not page changes', async () => {
    const watcher = loadWatcher({guestFrameDocument: {current: {title: 'Bergab - Site', body: {innerHTML: '<p>x</p>'}}}});

    await watcher.run('SET_SRC');
    await watcher.run('MERGE');

    assert.deepEqual(watcher.updateWebContext.mock.calls.map(([isNewPage]) => isNewPage), [true, false]);
});
