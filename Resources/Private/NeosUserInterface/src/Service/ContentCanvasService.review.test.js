import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {expect, test} from 'vitest';
import {appContractFixture, captureFrameMessage} from '../../testing/appContract.js';
import {IFrameApiService} from './IFrameApiService';
import {transformSync} from 'esbuild';

const serviceCode = transformSync(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
    loader: 'ts', format: 'cjs', target: 'es2020'
}).code;
const identifier = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const aboutIdentifier = '7a1d2e3f-4b5c-4d6e-8f9a-0b1c2d3e4f5a';
const siteIdentifier = 'a0b1c2d3-0000-4000-8000-000000000001';
const nodeAddress = (aggregateId, dimensionSpacePoint = {language: 'de', country: 'at'}, workspaceName = 'user-editor') => JSON.stringify({
    contentRepositoryId: 'default', workspaceName, dimensionSpacePoint, aggregateId
});
const currentPath = nodeAddress(siteIdentifier);
const page = {
    identifier,
    nodeType: 'Example:Page',
    contextPath: nodeAddress(identifier)
};
const contactPath = '/<Neos.Neos:Sites>/example/contact';

function setup({cached = [], response = [page], blocked = false, documentPath = currentPath, siteNode = currentPath, failure = false} = {}) {
    const events = [];
    const queries = [];
    const destinations = [];
    const opened = [];
    const listeners = [];
    const popup = {opener: {}, closed: false, close() { this.closed = true; }, location: {replace: url => destinations.push(url)}};
    const fakeWindow = {
        location: {href: 'https://backend.example/cms/neos/content?node=current', origin: 'https://backend.example'},
        open: (...args) => {
            opened.push(args);
            if (blocked) return null;
            if (args[0] !== 'about:blank') destinations.push(args[0]);
            return popup;
        },
        addEventListener: (...args) => listeners.push(args)
    };
    const backend = {get: () => ({endpoints: {getWorkspaceInfo: async () => ({})}, q: context => ({find: selector => ({get: async () => {
        queries.push({context, selector});
        if (failure) throw new Error('lookup failed');
        return typeof response === 'function' ? response(selector) : response;
    }}), neosUiDefaultNodes: () => ({getForTree: async () => []})})})};
    const module = {exports: {}};
    new Function('require', 'module', 'exports', 'window', serviceCode)(name => {
        if (name === '@neos-project/neos-ui-redux-store') return {
            actions: {
                UI: {FlashMessages: {add: (...args) => args}},
                CR: {Workspaces: {update: info => ({type: 'workspaces-update', info})}, Nodes: {merge: nodeMap => ({type: 'nodes-merge', nodeMap})}},
            },
            actionTypes: {UI: {ContentCanvas: {RELOAD: 'canvas-reload'}}},
        };
        if (name === '@neos-project/neos-ui-backend-connector') return backend;
        throw new Error(`Unexpected runtime dependency: ${name}`);
    }, module, module.exports, fakeWindow);
    let handler;
    const forwarded = [];
    let activePath = documentPath;
    new module.exports.ContentCanvasService(
        {get: name => name === 'i18n'
            ? {translate: (_key, fallback) => fallback}
            : {getRole: () => 'Neos.Neos:Document', getSubTypesOf: () => ['Example:Page']}},
        {getState: () => ({cr: {nodes: {
            documentNode: activePath,
            siteNode,
            byContextPath: Object.fromEntries(cached.map(n => [n.contextPath, n]))
        }}}), dispatch: event => events.push(event)},
        {listenToMessages: fn => {handler = fn;}, sendReviewResult: (...args) => forwarded.push(args)}
    );
    return {
        popup, opened, events, queries, destinations, listeners, forwarded,
        postFromPopup(data, {source = popup, origin = 'https://backend.example'} = {}) {
            listeners.find(([type]) => type === 'message')[1]({data, source, origin});
        },
        changePage: path => {activePath = path;},
        async click(id = identifier, reviewSessionId) {
            handler({data: {eventName: 'review-document-node', data: {documentNodeId: id, reviewSessionId}}});
            await new Promise(resolve => setImmediate(resolve));
        },
        async clickDocuments(documents, reviewSessionId) {
            handler({data: {eventName: 'review-document-node', data: {documents, reviewSessionId}}});
            await new Promise(resolve => setImmediate(resolve));
        }
    };
}

function assertReview(fixture, documents) {
    assert.equal(fixture.destinations.length, 1);
    const url = new URL(fixture.destinations[0]);
    assert.equal(url.origin, 'https://backend.example');
    assert.equal(url.pathname, '/cms/neos/management/workspace-review');
    assert.deepEqual([...url.searchParams], [
        ['moduleArguments[@action]', 'show'],
        ['moduleArguments[workspace]', 'user-editor'],
        ['moduleArguments[presentation]', 'popup'],
        ...documents.map(document => ['moduleArguments[documents][]', document])
    ]);
    // Kept: the popup reports its results through it.
    assert.notEqual(fixture.popup.opener, null);
    assert.equal(fixture.opened[0][2], 'popup,width=1200,height=900');
    const focusListener = fixture.listeners.find(([type]) => type === 'focus');
    assert.deepEqual(focusListener[2], {once: true});
    assert.deepEqual(fixture.events, []);
}

test('opens the cached page review in a separate window with the exact workspace and dimensions', async () => {
    const fixture = setup({cached: [page]});
    await fixture.click();
    assertReview(fixture, [page.contextPath]);
    assert.match(new URL(fixture.destinations[0]).search, /%7B%22contentRepositoryId%22/);
    assert.deepEqual(fixture.queries, []);
});

test('keeps several pages and languages independent of the active language', async () => {
    const fixture = setup({documentPath: nodeAddress(siteIdentifier, {language: 'fr', country: 'ch'})});
    await fixture.clickDocuments([
        nodeAddress(identifier, {language: 'de', country: 'at'}, 'user-author'),
        nodeAddress(identifier, {language: 'en', country: 'at'}, 'user-author'),
        aboutIdentifier,
        aboutIdentifier,
    ]);
    assertReview(fixture, [
        nodeAddress(identifier, {language: 'de', country: 'at'}),
        nodeAddress(identifier, {language: 'en', country: 'at'}),
        aboutIdentifier,
    ]);
    assert.equal(fixture.opened[0][0], fixture.destinations[0]);
    assert.deepEqual(fixture.queries, []);
});

test('all-dimension review keeps the page id without inserting the current language', async () => {
    const fixture = setup();
    await fixture.clickDocuments([identifier]);
    assertReview(fixture, [identifier]);
});

test('accepts the node address of a website without content dimensions', async () => {
    const withoutDimensions = aggregateId => `{"contentRepositoryId":"default","workspaceName":"user-editor","dimensionSpacePoint":[],"aggregateId":"${aggregateId}"}`;
    const fixture = setup({documentPath: withoutDimensions(siteIdentifier)});
    await fixture.clickDocuments([withoutDimensions(identifier)]);
    assertReview(fixture, [nodeAddress(identifier, {})]);
});

test('resolves node paths of the agent to the page id, and Neos 8 context paths to a node address', async () => {
    const about = {identifier: aboutIdentifier, nodeType: 'Example:Page', contextPath: nodeAddress(aboutIdentifier)};
    const fixture = setup({response: selector => selector === contactPath ? [page] : [about]});
    await fixture.clickDocuments([
        contactPath + '@user-author;language=en_US,en&country=at',
        '/sites/example/contact@user-author;language=de&country=at',
        '/sites/example/about',
        aboutIdentifier,
    ]);
    assert.equal(fixture.opened[0][0], 'about:blank');
    assertReview(fixture, [
        nodeAddress(identifier, {language: 'en_US', country: 'at'}),
        nodeAddress(identifier, {language: 'de', country: 'at'}),
        aboutIdentifier,
    ]);
    assert.deepEqual(fixture.queries, [
        {context: nodeAddress(siteIdentifier, {language: 'en_US', country: 'at'}), selector: contactPath},
        {context: nodeAddress(siteIdentifier, {language: 'de', country: 'at'}), selector: contactPath},
        {context: currentPath, selector: '/<Neos.Neos:Sites>/example/about'},
    ]);
});

for (const [label, response] of [
    ['missing page', []],
    ['content element', [{...page, nodeType: 'Example:Text'}]],
]) {
    test(`never opens a review when a node path leads to a ${label}`, async () => {
        const fixture = setup({response});
        await fixture.clickDocuments([identifier, contactPath]);
        assert.deepEqual(fixture.destinations, []);
        assert.equal(fixture.popup.closed, true);
        assert.equal(fixture.events.length, 1);
    });
}

test('resolves a Neos 8 context path that ends after the workspace on a site without content dimensions', async () => {
    const sitePath = nodeAddress(siteIdentifier, {});
    const fixture = setup({documentPath: sitePath, siteNode: sitePath, response: [{...page, contextPath: nodeAddress(identifier, {})}]});
    await fixture.clickDocuments(['/sites/example/contact@user-author']);
    assertReview(fixture, [nodeAddress(identifier, {})]);
    assert.deepEqual(fixture.queries, [{context: sitePath, selector: contactPath}]);
});

test('rejects a context path that ends after the workspace on a site with content dimensions', async () => {
    const fixture = setup();
    await fixture.clickDocuments([identifier, '/sites/example/contact@user-editor']);
    assert.deepEqual(fixture.opened, []);
    assert.equal(fixture.events[0][1], 'The review link contains an invalid page or dimension selection.');
});

test('rejects malformed lists and incomplete dimension contexts as a whole', async () => {
    for (const documents of [
        [], null, 'not-an-array', [null],
        [identifier, 'https://evil.example'],
        [identifier.toUpperCase()],
        [identifier + ',' + aboutIdentifier],
        ['{"aggregateId":"' + identifier + '"}'],
        [nodeAddress(identifier).replace('"default"', '"other"')],
        [nodeAddress(identifier, {language: ['de', 'en']})],
        [nodeAddress(identifier, {language: ''})],
        [nodeAddress('../other')],
        [nodeAddress(identifier) + 'x'],
        ['/sites/example@user-editor'],
        ['/sites/example@user-editor;'],
        ['/sites/example@user-editor;language='],
        ['/sites/example@user-editor;language=de,'],
        ['/sites/example@user-editor;language=de&language=en'],
        ['/sites/example@user-editor;language=de&country='],
        ['/sites/example/../other'],
        ['/sites'],
        ['/other/example'],
    ]) {
        const fixture = setup();
        await fixture.clickDocuments(documents);
        assert.deepEqual(fixture.opened, [], JSON.stringify(documents));
        assert.equal(fixture.events.length, 1);
    }
});

test('explicit selections cannot open reviews from the live workspace', async () => {
    const fixture = setup({documentPath: nodeAddress(siteIdentifier, {language: 'de'}, 'live')});
    await fixture.clickDocuments([identifier]);
    assert.deepEqual(fixture.opened, []);
});

test('resolves an uncached page using its id in the current workspace and dimensions', async () => {
    const fixture = setup({cached: [{...page, contextPath: nodeAddress(identifier, {language: 'en'}, 'live')}]});
    await fixture.click();
    assertReview(fixture, [page.contextPath]);
    assert.deepEqual(fixture.queries, [{context: currentPath, selector: '#' + identifier}]);
});

for (const [label, response] of [
    ['missing page', []],
    ['content element', [{...page, nodeType: 'Example:Text'}]],
    ['other language', [{...page, contextPath: nodeAddress(identifier, {language: 'en', country: 'at'})}]],
    ['other workspace', [{...page, contextPath: nodeAddress(identifier, undefined, 'live')}]],
    ['different page', [{...page, identifier: 'other'}]]
]) {
    test(`never opens an unfiltered workspace review for a ${label}`, async () => {
        const fixture = setup({response});
        await fixture.click();
        assert.deepEqual(fixture.destinations, []);
        assert.equal(fixture.popup.closed, true);
        assert.equal(fixture.events.length, 1);
    });
}

test('closes the placeholder and reports a failed lookup', async () => {
    const fixture = setup({failure: true});
    await fixture.click();
    assert.equal(fixture.popup.closed, true);
    assert.deepEqual(fixture.destinations, []);
});

test('opens the placeholder before waiting and cancels if the active page changes', async () => {
    let resolve;
    const response = new Promise(done => {resolve = done;});
    const fixture = setup({response});
    await fixture.click();
    assert.equal(fixture.opened.length, 1);
    assert.deepEqual(fixture.destinations, []);
    fixture.changePage(nodeAddress(siteIdentifier, {language: 'de'}, 'other-workspace'));
    resolve([page]);
    await new Promise(done => setImmediate(done));
    assert.equal(fixture.popup.closed, true);
    assert.deepEqual(fixture.destinations, []);
});

test('reports blocked popups without performing a lookup', async () => {
    const fixture = setup({blocked: true});
    await fixture.click();
    assert.equal(fixture.events.length, 1);
    assert.deepEqual(fixture.queries, []);
});

test('rejects non-UUID links and the live workspace before opening a window', async () => {
    for (const id of ['https://evil.example', '/sites/example/contact', '', null]) {
        const fixture = setup();
        await fixture.click(id);
        assert.deepEqual(fixture.opened, []);
    }
    const fixture = setup({documentPath: nodeAddress(siteIdentifier, {language: 'de'}, 'live')});
    await fixture.click();
    assert.deepEqual(fixture.opened, []);
});

const reviewResult = (resultId = 'r1') => ({
    type: 'workspace-review:result',
    version: 1,
    result: {resultId, action: 'published', remainingInScope: 0, scopeResolved: true, changes: []},
});

test('forwards a result of its own review popup to the assistant once and refreshes the editor', async () => {
    const fixture = setup();
    await fixture.clickDocuments([identifier]);
    fixture.postFromPopup(reviewResult());
    fixture.postFromPopup(reviewResult());
    assert.equal(fixture.forwarded.length, 1);
    const [reviewSessionId, result] = fixture.forwarded[0];
    assert.equal(typeof reviewSessionId, 'string');
    assert.equal(result.resultId, 'r1');
    // Workspace info, document tree and canvas are refreshed.
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(fixture.events.some(event => event.type === 'workspaces-update'));

    fixture.postFromPopup(reviewResult('r2'));
    assert.equal(fixture.forwarded.length, 2);
    assert.equal(fixture.forwarded[1][0], reviewSessionId);
});

test('ignores results from other windows, other origins and unknown messages', async () => {
    const fixture = setup();
    await fixture.clickDocuments([identifier]);
    fixture.postFromPopup(reviewResult(), {source: {}});
    fixture.postFromPopup(reviewResult(), {origin: 'https://evil.example'});
    fixture.postFromPopup({...reviewResult(), version: 2});
    fixture.postFromPopup({type: 'something-else'});
    assert.deepEqual(fixture.forwarded, []);
});

test('hands the dimension space point of each change to the assistant as lists of values', async () => {
    const fixture = setup();
    await fixture.clickDocuments([identifier]);
    const message = reviewResult();
    message.result.changes = [
        {nodeIdentifier: identifier, nodeAddress: page.contextPath, dimensions: {language: 'de', country: 'at'}},
        {nodeIdentifier: aboutIdentifier, dimensions: []},
    ];
    fixture.postFromPopup(message);
    assert.deepEqual(fixture.forwarded[0][1].changes, [
        {nodeIdentifier: identifier, nodeAddress: page.contextPath, dimensions: {language: ['de'], country: ['at']}},
        {nodeIdentifier: aboutIdentifier, dimensions: []},
    ]);
});

test('returns the chat correlation ID for exact-context and legacy review buttons', async () => {
    const sessionId = 'd5fbb203-84cc-4139-bc22-d3c148c73935';
    for (const legacy of [false, true]) {
        const fixture = setup();
        if (legacy) await fixture.click(identifier, sessionId);
        else await fixture.clickDocuments([page.contextPath], sessionId);
        fixture.postFromPopup(reviewResult());
        assert.equal(fixture.forwarded[0][0], sessionId);
    }
});

test('ignores malformed correlation IDs while keeping the review usable', async () => {
    const fixture = setup();
    await fixture.clickDocuments([page.contextPath], {not: 'a string'});
    fixture.postFromPopup(reviewResult());
    assert.equal(typeof fixture.forwarded[0][0], 'string');
});

test('the review-result message matches the app contract fixture', async () => {
    const fixture = appContractFixture('review-result');
    const {reviewSessionId, result} = fixture.data;
    const setupFixture = setup();
    await setupFixture.clickDocuments([identifier], reviewSessionId);
    setupFixture.postFromPopup({
        type: 'workspace-review:result',
        version: 1,
        result: {
            ...result,
            // Workspace Review 2.x reports the dimension space point of a change
            changes: result.changes.map(change => ({...change, dimensions: {language: change.dimensions.language[0]}})),
        },
    });

    const [forwardedSessionId, forwardedResult] = setupFixture.forwarded[0];
    expect(captureFrameMessage(() => new IFrameApiService('https://app.example').sendReviewResult(forwardedSessionId, forwardedResult))).toEqual(fixture);
});
