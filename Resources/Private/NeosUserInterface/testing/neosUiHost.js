/**
 * Test harness that runs the plugin against the real Neos UI 8.4.3 node store.
 *
 * The files under ./neos-ui-8.4.3 are unmodified copies of the neos/neos-ui 8.4.3 sources
 * (GPL-3.0), taken from the `sourcesContent` of
 * Neos.Neos.Ui.Compiled/Resources/Public/Build/Host.js.map:
 * - neos-ui-redux-store/src/CR/Nodes/index.ts and helpers.ts: the `cr.nodes` reducer and actions
 * - neos-ui-sagas/src/CR/NodeOperations/reloadState.js: the saga behind `reloadState`
 *
 * Tests that only record dispatched action types cannot see what the host does with them
 * (for example `reloadState({merge: true})` resets the open page and clears the selection),
 * so the reload tests dispatch into this store instead.
 */
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {transformSync} from 'esbuild';

const require = createRequire(import.meta.url);
const hostFile = path => readFileSync(new URL('./neos-ui-8.4.3/' + path, import.meta.url), 'utf8');

export function loadModule(code, imports, loader = 'ts') {
    const module = {exports: {}};
    const js = transformSync(code, {loader, format: 'cjs', target: 'es2020'}).code;
    new Function('module', 'exports', 'require', js)(module, module.exports, name => {
        if (name in imports) {
            return imports[name];
        }
        throw new Error('Missing import: ' + name);
    });
    return module.exports;
}

const neosTsInterfaces = {
    isNode: node => Boolean(typeof node === 'object' && node.contextPath),
    SelectionModeTypes: {SINGLE_SELECT: 'SINGLE_SELECT', MULTIPLE_SELECT: 'MULTIPLE_SELECT', RANGE_SELECT: 'RANGE_SELECT'},
    ClipboardMode: {COPY: 'Copy', MOVE: 'Move'},
    InsertPosition: {INTO: 'into', BEFORE: 'before', AFTER: 'after'},
};

export const nodes = loadModule(hostFile('neos-ui-redux-store/src/CR/Nodes/index.ts'), {
    'immer': require('immer'),
    'lodash.defaultsdeep': require('lodash/defaultsDeep'),
    'typesafe-actions': require('typesafe-actions'),
    '../../System': {actionTypes: {INIT: '@neos/neos-ui/System/INIT'}},
    '../../UI/EditPreviewMode': {actionTypes: {SET: '@neos/neos-ui/UI/EditPreviewMode/SET'}},
    './selectors': {},
    './helpers': loadModule(hostFile('neos-ui-redux-store/src/CR/Nodes/helpers.ts'), {
        '@neos-project/neos-ts-interfaces': neosTsInterfaces,
    }),
    '@neos-project/neos-ts-interfaces': neosTsInterfaces,
});

const get = (path, subject) => {
    const read = target => String(path).split('.').reduce((value, key) => value?.[key], target);
    return subject === undefined ? read : read(subject);
};

/**
 * An in-memory page tree that answers the page tree queries like Neos.Neos.Ui's
 * BackendServiceController: every request is computed when it is made and answered when the
 * test says so, so tests can reorder responses. Node data is shaped like PAGE_TREE output
 * (no isFullyLoaded, children with role "document").
 */
export function createContentRepository({context, pages}) {
    // pages: {path: identifier}, paths without context, e.g. '/sites/example/a'
    let byPath = {...pages};
    const pending = [];
    const heldLookups = [];
    const contextPath = path => `${path}@${context}`;
    const parentPath = path => path.substring(0, path.lastIndexOf('/'));
    const render = path => ({
        contextPath: contextPath(path),
        identifier: byPath[path],
        name: path.split('/').pop(),
        nodeType: 'Neos.Neos:Document',
        parent: contextPath(parentPath(path)),
        uri: `https://example.test/neos/preview?node=${encodeURIComponent(contextPath(path))}`,
        properties: {title: path.split('/').pop()},
        children: Object.keys(byPath)
            .filter(candidate => parentPath(candidate) === path)
            .map(child => ({contextPath: contextPath(child), nodeType: 'Neos.Neos:Document', role: 'document'})),
    });
    const repository = {
        contextPath,
        render,
        renderAll: () => Object.keys(byPath).map(render),
        treeRequests: [],
        workspaceInfoRequests: 0,
        /** Paths the page tree query leaves out, like collapsed parts of a large tree. */
        omitFromTree: new Set(),
        /**
         * Nodes the page tree query returns besides the page tree: Neos adds the nodes on the
         * clipboard, in the language they were copied in (NeosUiDefaultNodesOperation).
         */
        extraTreeNodes: [],
        lookups: [],
        /** Lookups by identifier wait until the test answers them (see answerLookup). */
        holdLookups: false,
        /** Answers the oldest lookup that was held back, with what it found when it was made. */
        async answerLookup() {
            heldLookups.shift()();
            await flush();
        },
        remove(path) {
            byPath = Object.fromEntries(Object.entries(byPath).filter(([candidate]) => candidate !== path && !candidate.startsWith(path + '/')));
        },
        move(path, newParentPath) {
            const newPath = newParentPath + '/' + path.split('/').pop();
            byPath = Object.fromEntries(Object.entries(byPath).map(([candidate, identifier]) =>
                candidate === path || candidate.startsWith(path + '/') ? [newPath + candidate.substring(path.length), identifier] : [candidate, identifier]));
            return newPath;
        },
        /** Answers the request with the given index (default: the oldest open one). */
        async respond(index = pending.findIndex(request => request !== null)) {
            const request = pending[index];
            pending[index] = null;
            request.resolve(request.nodes);
            await flush();
        },
        async fail(index = pending.findIndex(request => request !== null)) {
            const request = pending[index];
            pending[index] = null;
            request.reject(new Error('Request failed'));
            await flush();
        },
        get openRequests() {
            return pending.filter(request => request !== null).length;
        },
        backend: {
            get: () => ({
                endpoints: {getWorkspaceInfo: async () => {
                    repository.workspaceInfoRequests++;
                    return {};
                }},
                q: contextPaths => ({
                    neosUiDefaultNodes: (...args) => ({
                        getForTree: usage => {
                            repository.treeRequests.push({contextPaths, args, usage});
                            // Context paths that do not resolve are ignored, as in flowQueryAction.
                            const nodes = [
                                ...Object.keys(byPath).filter(path => !repository.omitFromTree.has(path)).map(render),
                                ...repository.extraTreeNodes,
                            ];
                            let resolve, reject;
                            const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
                            pending.push({nodes, resolve, reject});
                            return promise;
                        },
                    }),
                    find: selector => ({
                        get: async () => {
                            repository.lookups.push({contextPaths, selector});
                            const nodes = Object.keys(byPath).filter(path => '#' + byPath[path] === selector).map(render);
                            if (repository.holdLookups) {
                                await new Promise(resolve => heldLookups.push(resolve));
                            }
                            return nodes;
                        },
                    }),
                }),
            }),
        },
    };
    return repository;
}

export const flush = async () => {
    for (let i = 0; i < 5; i++) {
        await new Promise(resolve => setImmediate(resolve));
    }
};

/**
 * A store with the real `cr.nodes` reducer. RELOAD_STATE runs the real host saga (with
 * takeLatest semantics), so a plugin that still dispatched it would be tested against what the
 * host really does. The page tree starts as Neos loads it: a MERGE of the page tree nodes.
 */
export function createHostStore({repository, contentDimensions, siteNodePath, documentNodePath, contentNodes = {}, nodeTreeConfiguration = {loadingDepth: 4, presets: {default: {baseNodeType: 'Neos.Neos:Document'}}}}) {
    const configuration = {nodeTree: nodeTreeConfiguration};
    const dispatched = [];
    const state = {
        cr: {nodes: nodes.reducer(undefined, {type: 'INIT'}), workspaces: {}, contentDimensions},
        ui: {pageTree: {toggled: [], loading: []}, contentCanvas: {src: null}},
    };
    const pageTreeActions = {
        setAsLoading: contextPath => ({type: 'UI.PageTree.SET_AS_LOADING', payload: {contextPath}}),
        setAsLoaded: contextPath => ({type: 'UI.PageTree.SET_AS_LOADED', payload: {contextPath}}),
    };
    const reduxStore = {
        actions: {
            CR: {Nodes: nodes.actions, Workspaces: {update: info => ({type: 'CR.Workspaces.UPDATE', payload: info})}},
            UI: {
                PageTree: pageTreeActions,
                ContentCanvas: {setSrc: src => ({type: 'UI.ContentCanvas.SET_SRC', payload: {src}})},
                FlashMessages: {add: (id, message, severity) => ({type: 'UI.FlashMessages.ADD', payload: {id, message, severity}})},
            },
        },
        actionTypes: {CR: {Nodes: nodes.actionTypes}, UI: {ContentCanvas: {RELOAD: 'UI.ContentCanvas.RELOAD'}}},
        selectors: {CR: {Nodes: {clipboardNodesContextPathsSelector: get('cr.nodes.clipboard')}}},
    };

    const saga = loadModule(hostFile('neos-ui-sagas/src/CR/NodeOperations/reloadState.js'), {
        'redux-saga/effects': {takeLatest: (_type, worker) => worker, select: selector => ({select: selector}), put: action => ({put: action})},
        'plow-js': {$get: get},
        '@neos-project/neos-ui-backend-connector': repository.backend,
        '@neos-project/neos-ui-redux-store': reduxStore,
    }, 'js').default;
    const reloadStateWorker = saga({configuration}).next().value;
    let latestReloadState = 0;
    const runReloadState = async action => {
        const run = ++latestReloadState;
        const generator = reloadStateWorker(action);
        let step = generator.next();
        while (!step.done) {
            if (run !== latestReloadState) {
                return; // takeLatest cancels the older run
            }
            const effect = step.value;
            let result;
            if (effect?.select) {
                result = effect.select(state);
            } else if (effect?.put) {
                dispatch(effect.put);
            } else {
                result = await effect;
            }
            step = generator.next(result);
        }
    };

    function dispatch(action) {
        dispatched.push(action);
        state.cr.nodes = nodes.reducer(state.cr.nodes, action);
        if (action.type === 'UI.ContentCanvas.SET_SRC') {
            state.ui.contentCanvas = {...state.ui.contentCanvas, src: action.payload.src};
        }
        if (action.type === nodes.actionTypes.RELOAD_STATE) {
            runReloadState(action);
        }
    }

    // What the Neos UI has after loading: the page tree, the open page and its content.
    const pageTree = Object.fromEntries(repository.renderAll().map(node => [node.contextPath, node]));
    dispatch(nodes.actions.merge(pageTree));
    dispatch(nodes.actions.merge(contentNodes));
    dispatch(nodes.actions.setDocumentNode(documentNodePath, siteNodePath));
    state.ui.contentCanvas = {src: pageTree[documentNodePath]?.uri};
    dispatched.length = 0;

    return {
        state,
        dispatched,
        reduxStore,
        store: {getState: () => state, dispatch},
        /** What a page tree click does (Containers/LeftSideBar/NodeTree/index.js). */
        openPage(contextPath) {
            dispatch(reduxStore.actions.UI.ContentCanvas.setSrc(state.cr.nodes.byContextPath[contextPath].uri));
            dispatch(nodes.actions.setDocumentNode(contextPath));
        },
        childPaths: contextPath => (state.cr.nodes.byContextPath[contextPath]?.children || []).map(child => child.contextPath),
    };
}

/** Loads ContentCanvasService.ts against the given store harness and repository. */
export function loadContentCanvasService(host, repository, {nodeTreeConfiguration} = {}) {
    const code = readFileSync(new URL('../src/Service/ContentCanvasService.ts', import.meta.url), 'utf8');
    const service = loadModule(code, {
        '@neos-project/neos-ui-redux-store': host.reduxStore,
        '@neos-project/neos-ui-backend-connector': repository.backend,
    });
    let handler;
    new service.ContentCanvasService(
        {get: () => ({translate: (_key, fallback) => fallback})},
        host.store,
        {listenToMessages: fn => { handler = fn; }},
        nodeTreeConfiguration
    );
    return {
        async reloadContent(data) {
            handler({data: {version: '1.0', eventName: 'reload-content', data}});
            await flush();
        },
    };
}
