import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {describe, test} from 'vitest';
import {transformSync} from 'esbuild';
import {neosSites} from '../../testing/neosSites.js';

// Neos provides these runtime imports through its host API. Compile the real
// service with the plugin's build tool and supply host adapters at that boundary.
const serviceCode = transformSync(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
    loader: 'ts', format: 'cjs', target: 'es2020'
}).code;
const identifier = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const nodeAddress = (aggregateId, workspaceName = 'user-editor', language = 'es') => JSON.stringify({
    contentRepositoryId: 'default', workspaceName, dimensionSpacePoint: {language}, aggregateId
});
const documentNode = nodeAddress('a0b1c2d3-0000-4000-8000-000000000001');
const targetNode = {
    identifier,
    contextPath: nodeAddress(identifier),
    uri: '/neos/preview?node=tunnel'
};

const contentDimensions = {
    active: {language: ['es']},
    byName: {language: {presets: {
        es: {label: 'Español', values: ['es']},
        en: {label: 'English', values: ['en']}
    }}}
};

function setup({cachedNodes = [], response = [targetNode], failure = null, singleNode = null, singleNodeFailure = null, openDocumentNode = documentNode, dimensions = contentDimensions, canvasSrc = null} = {}) {
    const dispatched = [];
    const queries = [];
    const singleNodeQueries = [];
    const action = type => (...args) => ({type, args});
    const actions = {
        UI: {
            ContentCanvas: {setSrc: action('setSrc'), reload: action('reload'), requestScrollIntoView: action('scrollIntoView')},
            FlashMessages: {add: action('flash')},
            PageTree: {focus: action('pageTreeFocus')}
        },
        CR: {Nodes: {setDocumentNode: action('setDocumentNode'), merge: action('merge'), focus: action('focus')}}
    };
    const backend = {get: () => ({
        q: context => ({find: selector => ({get: async () => {
            queries.push({context, selector});
            if (failure) throw failure;
            return response;
        }})}),
        endpoints: {getSingleNode: async (identifier, options) => {
            singleNodeQueries.push({identifier, options});
            if (singleNodeFailure) throw singleNodeFailure;
            return singleNode;
        }}
    })};
    const module = {exports: {}};
    new Function('require', 'module', 'exports', serviceCode)(name => {
        if (name === '@neos-project/neos-ui-redux-store') return {actions};
        if (name === '@neos-project/neos-ui-backend-connector') return backend;
        throw new Error(`Unexpected runtime dependency: ${name}`);
    }, module, module.exports);

    let listener;
    let currentDocumentNode = openDocumentNode;
    new module.exports.ContentCanvasService(
        {get: () => ({translate: (key, fallback) => fallback ?? key})},
        {
            getState: () => ({ui: {contentCanvas: {src: canvasSrc}}, cr: {
                nodes: {
                    documentNode: currentDocumentNode,
                    byContextPath: Object.fromEntries(cachedNodes.map(node => [node.contextPath, node]))
                },
                contentDimensions: dimensions,
                workspaces: {personalWorkspace: {name: 'user-editor'}}
            }}),
            dispatch: event => dispatched.push(event)
        },
        {listenToMessages: callback => {listener = callback;}}
    );
    return {
        dispatched, queries, singleNodeQueries,
        changeDocument: path => {currentDocumentNode = path;},
        async click(data = {documentNodeId: identifier, href: `show-document-node://${identifier}`}) {
            listener({data: {version: '1.0', eventName: 'show-document-node', data}});
            await new Promise(resolve => setImmediate(resolve));
        },
        focusContent(contentNodeId) {
            listener({data: {version: '1.0', eventName: 'show-content-node', data: {contentNodeId}}});
        }
    };
}

function assertNavigated(dispatched, node = targetNode) {
    const error = dispatched.find(event => event.type === 'flash');
    assert.equal(error, undefined, error?.args[1]);
    assert.deepEqual(dispatched.filter(event => event.type !== 'merge'), [
        {type: 'setSrc', args: [node.uri]},
        {type: 'setDocumentNode', args: [node.contextPath]}
    ]);
}

test('opens an already cached document without a backend query', async () => {
    const fixture = setup({cachedNodes: [targetNode]});
    await fixture.click();
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, []);
});

test('resolves a valid UUID absent from the UI cache in the current language and workspace', async () => {
    const fixture = setup();
    await fixture.click();
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, [{context: documentNode, selector: `#${identifier}`}]);
    assert.deepEqual(fixture.dispatched[0], {type: 'merge', args: [{[targetNode.contextPath]: targetNode}]});
});

test('reloads a cached node that has no preview URI', async () => {
    const fixture = setup({cachedNodes: [{...targetNode, uri: undefined}]});
    await fixture.click();
    assertNavigated(fixture.dispatched);
    assert.equal(fixture.queries.length, 1);
});

test('does not navigate to a cached language or workspace variant of the same UUID', async () => {
    const fixture = setup({cachedNodes: [{...targetNode, contextPath: nodeAddress(identifier, 'live', 'en'), uri: '/english'}]});
    await fixture.click();
    assertNavigated(fixture.dispatched);
    assert.equal(fixture.queries.length, 1);
});

test('also resolves legacy document paths that are not cached', async () => {
    const fixture = setup();
    await fixture.click({documentNodeId: 'document-node-path:///sites/example/references/tunnel'});
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, [{context: documentNode, selector: '/<Neos.Neos:Sites>/example/references/tunnel'}]);
});

test('resolves Neos 9 absolute document paths that are not cached', async () => {
    const fixture = setup();
    await fixture.click({documentNodeId: 'document-node-path:///<Neos.Neos:Sites>/example/references/tunnel'});
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, [{context: documentNode, selector: '/<Neos.Neos:Sites>/example/references/tunnel'}]);
});

test('decodes percent-encoded document paths', async () => {
    const fixture = setup();
    await fixture.click({href: 'document-node-path:///%3CNeos.Neos:Sites%3E/example/references/tunnel'});
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, [{context: documentNode, selector: '/<Neos.Neos:Sites>/example/references/tunnel'}]);
});

test('supports the href fallback with the current link protocol', async () => {
    const fixture = setup();
    await fixture.click({href: `show-document-node://${identifier}`});
    assertNavigated(fixture.dispatched);
    assert.deepEqual(fixture.queries, [{context: documentNode, selector: `#${identifier}`}]);
});

test('a slow lookup cannot override a later click', async () => {
    let resolve;
    const response = new Promise(done => {resolve = done;});
    const otherNode = {...targetNode, identifier: '4dbbf4c9-8c83-49f2-b35a-759d96e9b113', contextPath: nodeAddress('4dbbf4c9-8c83-49f2-b35a-759d96e9b113'), uri: '/other'};
    const fixture = setup({cachedNodes: [otherNode], response});
    await fixture.click();
    await fixture.click({documentNodeId: otherNode.identifier});
    resolve([targetNode]);
    await new Promise(done => setImmediate(done));
    assert.deepEqual(fixture.dispatched, [
        {type: 'setSrc', args: [otherNode.uri]},
        {type: 'setDocumentNode', args: [otherNode.contextPath]}
    ]);
});

test('a slow lookup cannot override a manual page or dimension change', async () => {
    let resolve;
    const response = new Promise(done => {resolve = done;});
    const fixture = setup({response});
    await fixture.click();
    fixture.changeDocument(nodeAddress('a0b1c2d3-0000-4000-8000-000000000001', 'user-editor', 'en'));
    resolve([targetNode]);
    await new Promise(done => setImmediate(done));
    assert.deepEqual(fixture.dispatched, []);
});

for (const [label, options] of [
    ['missing document', {response: []}],
    ['missing preview URI', {response: [{...targetNode, uri: ''}]}],
    ['backend rejection', {failure: new Error('Request failed')}]
]) {
    test(`reports a resolution error without navigating on ${label}`, async () => {
        const fixture = setup(options);
        await fixture.click();
        assert.equal(fixture.queries.length, 1);
        assert.equal(fixture.dispatched.filter(event => event.type === 'setSrc').length, 0);
        const errors = fixture.dispatched.filter(event => event.type === 'flash');
        assert.equal(errors.length, 1);
        assert.equal(errors[0].args[1], `An error occurred while asking NEOSidekick: Could not resolve document node path: ${identifier}`);
    });
}

const englishNode = {
    nodeFound: true,
    nodeFrontendUri: '/neos/preview?node=tunnel-en',
    nodeContextPath: nodeAddress(identifier, 'user-editor', 'en')
};

test('opens the page in another language in the personal workspace', async () => {
    const fixture = setup({singleNode: englishNode});
    await fixture.click({documentNodeId: `${identifier}?language=en`});
    assert.deepEqual(fixture.singleNodeQueries, [
        {identifier, options: {dimensions: {language: ['en']}, workspaceName: 'user-editor'}}
    ]);
    assert.deepEqual(fixture.dispatched, [
        {type: 'setSrc', args: [englishNode.nodeFrontendUri]},
        {type: 'pageTreeFocus', args: [englishNode.nodeContextPath]}
    ]);
    assert.deepEqual(fixture.queries, []);
});

test('resolves an explicit language even when it names the active dimensions', async () => {
    const fixture = setup({singleNode: {nodeFound: true, nodeFrontendUri: targetNode.uri, nodeContextPath: targetNode.contextPath}});
    await fixture.click({documentNodeId: `${identifier}?language=es`});
    assert.deepEqual(fixture.singleNodeQueries, [
        {identifier, options: {dimensions: {language: ['es']}, workspaceName: 'user-editor'}}
    ]);
    assert.equal(fixture.dispatched.find(event => event.type === 'setSrc')?.args[0], targetNode.uri);
    assert.deepEqual(fixture.queries, []);
});

test('resynchronizes a selected language when the requested document URI is already loaded', async () => {
    const fixture = setup({
        openDocumentNode: targetNode.contextPath,
        dimensions: {...contentDimensions, active: {language: ['en']}},
        canvasSrc: targetNode.uri,
        singleNode: {nodeFound: true, nodeFrontendUri: targetNode.uri, nodeContextPath: targetNode.contextPath},
    });
    await fixture.click({documentNodeId: `${identifier}?language=es`});
    assert.equal(fixture.dispatched.find(event => event.type === 'reload')?.args[0], targetNode.uri,
        'Setting the unchanged URI alone cannot rerun guest-frame initialization to restore the requested language.');
});

test('does not reload an already loaded document whose language and context agree', async () => {
    const fixture = setup({
        openDocumentNode: targetNode.contextPath,
        canvasSrc: targetNode.uri,
        singleNode: {nodeFound: true, nodeFrontendUri: targetNode.uri, nodeContextPath: targetNode.contextPath},
    });
    await fixture.click({documentNodeId: `${identifier}?language=es`});
    assert.deepEqual(fixture.dispatched, [
        {type: 'setSrc', args: [targetNode.uri]},
        {type: 'pageTreeFocus', args: [targetNode.contextPath]},
    ]);
});

test('a language link resolves its language while the selected preset is ahead of the loaded document', async () => {
    // Neos SELECT_PRESET updates active before its asynchronous canvas navigation finishes.
    const fixture = setup({
        dimensions: {...contentDimensions, active: {language: ['en']}},
        singleNode: englishNode,
    });
    await fixture.click({documentNodeId: `${identifier}?language=en`});
    assert.equal(fixture.dispatched.find(event => event.type === 'setSrc')?.args[0], englishNode.nodeFrontendUri);
    assert.deepEqual(fixture.queries, [], 'The old document must not supply the language of an explicit link.');
});

test('rejects a language that is not configured without navigating', async () => {
    const fixture = setup({singleNode: englishNode});
    await fixture.click({documentNodeId: `${identifier}?language=fr`});
    assert.deepEqual(fixture.singleNodeQueries, []);
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
});

test('reports a page that has no variant in the requested language', async () => {
    const fixture = setup({singleNode: {nodeFound: false}});
    await fixture.click({documentNodeId: `${identifier}?language=en`});
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
    assert.equal(fixture.dispatched[0].args[1], 'This page does not exist in English yet.');
});

test('reports a failed variant lookup without navigating', async () => {
    const fixture = setup({singleNodeFailure: new Error('Request failed')});
    await fixture.click({documentNodeId: `${identifier}?language=en`});
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
    assert.equal(fixture.dispatched[0].args[1], 'Could not open the page in the requested language or dimension. Please try the link again.');
});

test('a slow variant lookup cannot override a manual page or dimension change', async () => {
    let resolve;
    const fixture = setup({singleNode: new Promise(done => {resolve = done;})});
    const click = fixture.click({documentNodeId: `${identifier}?language=en`});
    fixture.changeDocument(nodeAddress('a0b1c2d3-0000-4000-8000-000000000001', 'user-editor', 'en'));
    resolve(englishNode);
    await click;
    await new Promise(done => setImmediate(done));
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
    assert.equal(fixture.dispatched[0].args[1], 'Navigation was cancelled because another page or language was selected. Please click the link again.');
});

const contentIdentifier = '0b2f4f8e-0c55-4d57-9c43-3b7c3f0ad0e1';
const otherDocumentIdentifier = 'b0b1c2d3-0000-4000-8000-000000000002';

// A page with a `main` collection holding one content node, as the UI store keeps it.
function pageNodes(documentIdentifier, language) {
    const document = nodeAddress(documentIdentifier, 'user-editor', language);
    const main = nodeAddress(`${documentIdentifier.slice(0, -1)}9`, 'user-editor', language);
    return [
        {identifier: documentIdentifier, contextPath: document, parent: null},
        {identifier: 'main', contextPath: main, parent: document},
        {identifier: contentIdentifier, contextPath: nodeAddress(contentIdentifier, 'user-editor', language), parent: main}
    ];
}

const openDocumentIdentifier = JSON.parse(documentNode).aggregateId;

test('focuses the content node of the active dimensions on the open page', () => {
    const fixture = setup({cachedNodes: [...pageNodes(openDocumentIdentifier, 'en'), ...pageNodes(openDocumentIdentifier, 'es')]});
    fixture.focusContent(contentIdentifier);
    assert.deepEqual(fixture.dispatched[0], {type: 'focus', args: [nodeAddress(contentIdentifier)]});
});

test('does not focus a content node of the open page in other dimensions', () => {
    const fixture = setup({cachedNodes: [
        {identifier: openDocumentIdentifier, contextPath: documentNode, parent: null},
        ...pageNodes(openDocumentIdentifier, 'en')
    ]});
    fixture.focusContent(contentIdentifier);
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
});

test('does not focus a content node of the active dimensions on another page', () => {
    const fixture = setup({cachedNodes: [
        {identifier: openDocumentIdentifier, contextPath: documentNode, parent: null},
        ...pageNodes(otherDocumentIdentifier, 'es')
    ]});
    fixture.focusContent(contentIdentifier);
    assert.deepEqual(fixture.dispatched.map(event => event.type), ['flash']);
});

describe.each(neosSites)('on a site $name', ({dimensionSpacePoint}) => {
    const address = aggregateId => JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint, aggregateId});
    const openDocumentNode = address('a0b1c2d3-0000-4000-8000-000000000001');
    const dimensions = Object.keys(dimensionSpacePoint).length > 0 ? contentDimensions : {active: {}, byName: {}};
    const page = {...targetNode, contextPath: address(identifier)};

    test('opens a cached page from a chat link by its identifier', async () => {
        const fixture = setup({openDocumentNode, dimensions, cachedNodes: [page]});
        await fixture.click();
        assertNavigated(fixture.dispatched, page);
        assert.deepEqual(fixture.queries, []);
    });

    test('looks an uncached page up by its identifier in the current context', async () => {
        const fixture = setup({openDocumentNode, dimensions, response: [page]});
        await fixture.click();
        assertNavigated(fixture.dispatched, page);
        assert.deepEqual(fixture.queries, [{context: openDocumentNode, selector: `#${identifier}`}]);
    });

    test('focuses a content element of the open page', () => {
        const contentIdentifier = '0b2f4f8e-0c55-4d57-9c43-3b7c3f0ad0e1';
        const text = {identifier: contentIdentifier, contextPath: address(contentIdentifier), parent: openDocumentNode};
        const fixture = setup({openDocumentNode, dimensions, cachedNodes: [{contextPath: openDocumentNode}, text]});
        fixture.focusContent(contentIdentifier);
        assert.deepEqual(fixture.dispatched[0], {type: 'focus', args: [text.contextPath]});
    });
});
