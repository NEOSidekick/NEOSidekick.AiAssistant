import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {afterEach, test, vi} from 'vitest';
import {loadModule, nodes, flush} from '../../testing/neosUiHost.js';

const require = createRequire(import.meta.url);
// Neos UI 9.1.6 sources (GPL-3.0; final blank lines normalized), extracted from Host.js.map like
// the node-store fixtures used by neosUiHost.js. Run the actual preset reducer,
// Frame URL handling and reload saga: action spies alone miss unchanged URLs.
const hostSource = path => readFileSync(new URL('../../testing/neos-ui-9.1.6/' + path, import.meta.url), 'utf8');
const commonImports = {
    immer: require('immer'),
    'typesafe-actions': require('typesafe-actions'),
    '../../System': {actionTypes: {INIT: '@neos/neos-ui/System/INIT'}},
};
const dimensions = loadModule(hostSource('neos-ui-redux-store/src/CR/ContentDimensions/index.ts'), {
    ...commonImports,
    'lodash.mapvalues': require('lodash/mapValues'),
    'lodash.isequal': require('lodash/isEqual'),
    // Selectors are not used by this harness; the real reducer and actions are.
    reselect: {createSelector: (inputs, result) => state => result(...inputs.map(input => input(state)))},
});
const canvas = loadModule(hostSource('neos-ui-redux-store/src/UI/ContentCanvas/index.ts'), {
    ...commonImports, './selectors': {},
});
const Frame = loadModule(hostSource('react-ui-components/src/Frame/frame.tsx'), {
    react: require('react'), 'react-dom': {}, 'lodash.omit': require('lodash/omit'),
}, 'tsx').default;
const identifier = 'fad0b1c4-0328-4413-9d4c-945a1fdd677f';
const address = language => JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'editor-review', dimensionSpacePoint: {language}, aggregateId: identifier,
});
const uri = language => `https://example.test/neos/preview?node=${encodeURIComponent(address(language))}`;
afterEach(() => vi.unstubAllGlobals());

function setup() {
    const loads = [];
    let href = uri('de');
    const location = {
        get href() {return href;},
        set href(value) {href = value; loads.push(value);},
        replace(value) {this.href = value;},
    };
    const element = {
        contentWindow: {location, addEventListener() {}},
        contentDocument: {addEventListener() {}, removeEventListener() {}},
    };
    vi.stubGlobal('document', {querySelectorAll: () => [element]});
    const frame = new Frame({src: href});
    // React's renderer is replaced by a synchronous state adapter; Frame's URL
    // decision and the browser location calls themselves remain unmodified.
    frame.setState = update => {frame.state = {...frame.state, ...update};};
    frame.state = {...frame.state, location: href};
    frame.handleReference(element);
    let state = {
        cr: {
            nodes: nodes.reducer(undefined, nodes.actions.setDocumentNode(address('de'))),
            contentDimensions: {
                ...dimensions.defaultState,
                active: {language: ['de']},
                byName: {language: {presets: {de: {values: ['de']}, de_CH: {values: ['de_CH', 'de']}}}},
            },
            workspaces: {personalWorkspace: {name: 'editor-review'}},
        },
        ui: {contentCanvas: canvas.reducer(undefined, canvas.actions.setSrc(href))},
    };
    const actions = {
        CR: {Nodes: nodes.actions, ContentDimensions: dimensions.actions},
        UI: {ContentCanvas: canvas.actions, PageTree: {focus: () => ({type: 'FOCUS'})}, FlashMessages: {add: () => ({type: 'FLASH'})}},
    };
    const reduxStore = {actions, actionTypes: {UI: {ContentCanvas: canvas.actionTypes}}};
    const reload = loadModule(hostSource('neos-ui-sagas/src/UI/ContentCanvas/index.js'), {
        'redux-saga': {},
        'redux-saga/effects': {takeLatest: (_type, worker) => worker, select: selector => ({select: selector})},
        '@neos-project/neos-ui-guest-frame/src/dom': {},
        '@neos-project/neos-ui-redux-store': reduxStore,
        '@neos-project/neos-ui-error': {},
    }, 'js').watchReload().next().value;
    function dispatch(action) {
        const previousSrc = state.ui.contentCanvas.src;
        state = {
            ...state,
            cr: {...state.cr, nodes: nodes.reducer(state.cr.nodes, action), contentDimensions: dimensions.reducer(state.cr.contentDimensions, action)},
            ui: {contentCanvas: canvas.reducer(state.ui.contentCanvas, action)},
        };
        if (state.ui.contentCanvas.src !== previousSrc) {
            frame.props = {...frame.props, src: state.ui.contentCanvas.src};
            frame.componentDidUpdate();
        }
        if (action.type === canvas.actionTypes.RELOAD) {
            const worker = reload(action);
            const effect = worker.next().value;
            worker.next(effect.select(state));
        }
    }
    let listener;
    const plugin = loadModule(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-redux-store': reduxStore,
        '@neos-project/neos-ui-backend-connector': {get: () => ({
            endpoints: {getSingleNode: async (_id, {dimensions: target}) => ({
                nodeFound: true, nodeFrontendUri: uri(target.language[0]), nodeContextPath: address(target.language[0]),
            })},
            // The old document context resolves German, exactly as Neos FlowQuery does.
            q: () => ({find: () => ({get: async () => [{identifier, uri: uri('de'), contextPath: address('de')}]})}),
        })},
    });
    new plugin.ContentCanvasService({get: () => ({translate: (_key, fallback) => fallback})},
        {getState: () => state, dispatch}, {listenToMessages: callback => {listener = callback;}});
    // The real Neos preset reducer runs before its asynchronous navigation completes.
    dispatch(dimensions.actions.selectPreset({language: 'de_CH'}));
    return {
        loads,
        async click(language) {
            listener({data: {eventName: 'show-document-node', data: {documentNodeId: `${identifier}?language=${language}`}}});
            await flush();
        },
    };
}

test('a link to the selected preset loads that language while the old document is still open', async () => {
    const fixture = setup();
    await fixture.click('de_CH');
    assert.deepEqual(fixture.loads, [uri('de_CH')]);
});

test('a link back to the loaded language reloads Neos instead of leaving the selected preset inconsistent', async () => {
    const fixture = setup();
    await fixture.click('de');
    assert.deepEqual(fixture.loads, [uri('de')]);
});
