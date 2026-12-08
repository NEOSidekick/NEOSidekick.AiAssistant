import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'vitest';
import {transformSync} from 'esbuild';

const serviceCode = transformSync(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
    loader: 'ts', format: 'cjs', target: 'es2020'
}).code;
const openIdentifier = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const otherIdentifier = '0b7c8a1e-2f4d-4c55-9a3e-6d1f0e2b9c11';
const openNodeAddress = JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'de'}, aggregateId: openIdentifier
});

const siteNodeAddress = JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'de'}, aggregateId: 'a0b1c2d3-0000-4000-8000-000000000001'
});

function setup({documentNode = openNodeAddress} = {}) {
    const events = [];
    let workspaceInfoRequests = 0;
    const backend = {get: () => ({
        endpoints: {getWorkspaceInfo: async () => {
            workspaceInfoRequests++;
            return {};
        }},
        q: () => ({neosUiDefaultNodes: () => ({getForTree: async () => [{contextPath: openNodeAddress}]})})
    })};
    const module = {exports: {}};
    new Function('require', 'module', 'exports', serviceCode)(name => {
        if (name === '@neos-project/neos-ui-redux-store') return {
            actions: {
                UI: {FlashMessages: {add: (...args) => ({type: 'flash', args})}},
                CR: {Workspaces: {update: () => ({type: 'workspaces-update'})}, Nodes: {merge: nodeMap => ({type: 'nodes-merge', nodeMap})}},
            },
            actionTypes: {UI: {ContentCanvas: {RELOAD: 'canvas-reload'}}},
        };
        if (name === '@neos-project/neos-ui-backend-connector') return backend;
        throw new Error(`Unexpected runtime dependency: ${name}`);
    }, module, module.exports);
    let handler;
    new module.exports.ContentCanvasService(
        {get: () => ({translate: (_key, fallback) => fallback})},
        {
            getState: () => ({
                cr: {nodes: {siteNode: siteNodeAddress, documentNode, byContextPath: {}}},
                ui: {contentCanvas: {src: '/neos/preview?node=contact'}}
            }),
            dispatch: event => events.push(event)
        },
        {listenToMessages: fn => {handler = fn;}}
    );
    return {
        shouldReloadContentCanvas: module.exports.shouldReloadContentCanvas,
        async reloadContent(data) {
            handler({data: {version: '1.0', eventName: 'reload-content', data}});
            await new Promise(resolve => setImmediate(resolve));
            return {
                types: events.map(event => event.type),
                workspaceInfoRequests
            };
        }
    };
}

test('reloads counter, tree and canvas when no document is named (older chat app)', async () => {
    const result = await setup().reloadContent({sourceTool: 'apply-patches', toolCallId: 'call-1'});
    assert.equal(result.workspaceInfoRequests, 1);
    assert.deepEqual(result.types, ['canvas-reload', 'workspaces-update', 'nodes-merge']);
});

test('reloads counter, tree and canvas when the open document was written', async () => {
    const result = await setup().reloadContent({sourceTool: 'apply-patches', toolCallId: 'call-1', documentNodeId: openIdentifier});
    assert.equal(result.workspaceInfoRequests, 1);
    assert.deepEqual(result.types, ['canvas-reload', 'workspaces-update', 'nodes-merge']);
});

test('refreshes counter and tree but keeps the canvas when another document was written', async () => {
    const result = await setup().reloadContent({sourceTool: 'apply-patches', toolCallId: 'call-1', documentNodeId: otherIdentifier});
    assert.equal(result.workspaceInfoRequests, 1);
    assert.deepEqual(result.types, ['workspaces-update', 'nodes-merge']);
});

test('reloads the canvas as before when the identifier of the open document is unknown', async () => {
    const result = await setup({documentNode: null}).reloadContent({documentNodeId: otherIdentifier});
    assert.deepEqual(result.types, ['canvas-reload', 'workspaces-update', 'nodes-merge']);
});

test('treats an empty or malformed document id as absent', () => {
    const {shouldReloadContentCanvas} = setup();
    for (const writtenId of [undefined, null, '', '   ', 42, {}]) {
        assert.equal(shouldReloadContentCanvas(writtenId, openIdentifier), true);
    }
    assert.equal(shouldReloadContentCanvas(` ${openIdentifier} `, openIdentifier), true);
    assert.equal(shouldReloadContentCanvas(otherIdentifier, openIdentifier), false);
    // A node address is not the identifier the content tree reports.
    assert.equal(shouldReloadContentCanvas(openNodeAddress, openIdentifier), false);
});
