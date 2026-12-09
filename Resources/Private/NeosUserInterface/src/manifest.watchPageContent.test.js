import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {expect, test, vi} from 'vitest';
import {loadModule} from '../testing/neosUiHost.js';
import {appContractFixture, captureFrameMessage} from '../testing/appContract.js';
import {IFrameApiService} from './Service/IFrameApiService';

const address = aggregateId => JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'en'}, aggregateId,
});

const documentNodeTypes = ['Neos.Neos:Document', 'Neos.Demo:Document.Page'];

function storeNode(aggregateId, nodeType, parentAggregateId) {
    return {
        contextPath: address(aggregateId),
        identifier: aggregateId,
        nodeType,
        parent: parentAggregateId ? address(parentAggregateId) : null,
        properties: {},
    };
}

/** Runs the page content saga once for the open page and returns the web context it sends. */
async function sendWebContext(nodes, documentAggregateId, {previewUrl, activeDimensions = {language: 'en'}, contentService: contentServiceOverrides = {}} = {}) {
    const byContextPath = Object.fromEntries(nodes.map(node => [node.contextPath, node]));
    const state = {cr: {nodes: {byContextPath}, workspaces: {personalWorkspace: {name: 'user-editor'}}}, ui: {contentCanvas: {previewUrl}}};
    const sagas = new Map();
    const sent = [];
    const actionTypes = {
        UI: {ContentCanvas: {SET_SRC: 'SET_SRC', RELOAD: 'RELOAD'}},
        CR: {Nodes: {MERGE: 'MERGE'}},
    };

    const register = loadModule(readFileSync(new URL('./manifest.watchPageContent.tsx', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-redux-store': {actionTypes, selectors: {CR: {ContentDimensions: {active: () => activeDimensions}}}},
        'redux-saga/effects': {takeLatest: (_types, worker) => ({worker})},
        'lodash': {debounce: callback => callback},
        './Sagas/NodeCreated': {createWatchNodeCreatedSaga: () => undefined},
        './Sagas/NodeRemoved': {createWatchNodeRemovedSaga: () => undefined},
    }, 'tsx').default;

    const globalRegistry = {
        get: key => ({
            '@neos-project/neos-ui-contentrepository': {
                getRole: role => role === 'document' ? 'Neos.Neos:Document' : undefined,
                getSubTypesOf: () => documentNodeTypes,
            },
            sagas: {set: (name, {saga}) => sagas.set(name, saga)},
        })[key],
    };
    const contentService = {
        getCurrentDocumentNode: () => byContextPath[address(documentAggregateId)],
        getGuestFrameDocumentTitle: async () => '',
        getGuestFrameDocumentHtml: async () => '',
        getCurrentDocumentTargetAudience: async () => '',
        getCurrentDocumentPageBriefing: async () => '',
        getCurrentDocumentFocusKeyword: async () => '',
        ...contentServiceOverrides,
    };
    register(globalRegistry, {getState: () => state}, {updateWebContext: (_isNewPage, data) => sent.push(data)}, contentService);

    const {worker} = sagas.get('NEOSidekick.AiAssistant/watchDocumentNodeChange')().next().value;
    await worker({type: 'SET_SRC'}).next();

    return sent[0];
}

test('the web context carries the content of the open page, addressed by Neos 9 node addresses', async () => {
    const nodes = [
        storeNode('site', 'Neos.Neos:Site', null),
        storeNode('page', 'Neos.Demo:Document.Page', 'site'),
        storeNode('page-main', 'Neos.Neos:ContentCollection', 'page'),
        storeNode('page-text', 'Neos.Demo:Content.Text', 'page-main'),
        storeNode('page-columns', 'Neos.Demo:Content.Columns', 'page-main'),
        storeNode('page-column-text', 'Neos.Demo:Content.Text', 'page-columns'),
        storeNode('subpage', 'Neos.Demo:Document.Page', 'page'),
        storeNode('subpage-main', 'Neos.Neos:ContentCollection', 'subpage'),
        storeNode('subpage-text', 'Neos.Demo:Content.Text', 'subpage-main'),
        storeNode('sibling-page', 'Neos.Demo:Document.Page', 'site'),
        storeNode('sibling-text', 'Neos.Demo:Content.Text', 'sibling-page'),
    ];

    const webContext = await sendWebContext(nodes, 'page');

    assert.deepEqual(
        webContext.structuredContent.map(node => node.identifier),
        ['page', 'page-main', 'page-text', 'page-columns', 'page-column-text']
    );
});

test('the page-changed message matches the app contract fixture', async () => {
    const fixture = appContractFixture('page-changed');
    const nodes = fixture.data.structuredContent;
    vi.spyOn(Date, 'now').mockReturnValue(Number(fixture.data.pageRevision));
    try {
        const webContext = await sendWebContext(nodes, fixture.data.documentNodeId, {
            previewUrl: fixture.data.url,
            activeDimensions: fixture.data.dimensions,
            contentService: {
                getCurrentDocumentNode: () => nodes.find(node => node.identifier === fixture.data.documentNodeId),
                getGuestFrameDocumentHtml: async () => fixture.data.content,
                getCurrentDocumentTargetAudience: async () => fixture.data.targetAudience,
                getCurrentDocumentPageBriefing: async () => fixture.data.pageBriefing,
                getCurrentDocumentFocusKeyword: async () => fixture.data.focusKeyword,
            },
        });

        expect(captureFrameMessage(() => new IFrameApiService('https://app.example').updateWebContext(true, webContext))).toEqual(fixture);
    } finally {
        vi.restoreAllMocks();
    }
});
