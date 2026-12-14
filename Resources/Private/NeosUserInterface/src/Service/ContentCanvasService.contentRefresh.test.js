import assert from 'node:assert/strict';
import {describe, test} from 'vitest';
import {createContentRepository, createHostStore, loadContentCanvasService, nodes} from '../../testing/neosUiHost.js';
import {neosSites} from '../../testing/neosSites.js';

// A write of the agent to the open page changes its content on the server. The canvas reload
// alone does not bring the content tree up to date: on init the guest frame only loads nodes the
// store does not hold fully loaded yet, so the content collection keeps its old list of
// children. These tests run against the real Neos UI 8.4.3 node store (see testing/neosUiHost.js).

const site = '/sites/example';
const idSite = '11111111-2222-4333-8444-555555555555';
const idA = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const idB = '0b7c8a1e-2f4d-4c55-9a3e-6d1f0e2b9c11';
const idMain = '2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f';
const idTldr = '3d4e5f6a-7b8c-4d9e-8f0a-1b2c3d4e5f6a';
const idText = '9a8b7c6d-5e4f-4321-8fed-cba987654321';
const idNew = '4e5f6a7b-8c9d-4e0f-9a1b-2c3d4e5f6a7b';
const idMeta = '5f6a7b8c-9d0e-4f1a-8b2c-3d4e5f6a7b8c';
const RELOAD = 'UI.ContentCanvas.RELOAD';
/** The reload-content message of a write that changed the given pages. */
const write = documentNodeIds => ({sourceTool: 'apply-patches', toolCallId: 'call-1', documentNodeIds});

describe.each(neosSites)('on a site $name', neosSite => {
    const {context, contentDimensions} = neosSite;

    function setup() {
        const repository = createContentRepository({
            context,
            pages: {[site]: idSite, [`${site}/a`]: idA, [`${site}/b`]: idB},
            content: {
                [`${site}/a/main`]: {identifier: idMain, nodeType: 'Neos.Neos:ContentCollection'},
                [`${site}/a/main/tldr`]: {identifier: idTldr, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'TL;DR'}},
                [`${site}/a/main/text`]: {identifier: idText, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'Old text', tags: ['x', 'y', 'z']}},
                // Not content and not a content collection: the content queries leave it out.
                [`${site}/a/main/meta`]: {identifier: idMeta, nodeType: 'Acme.Site:Metadata', properties: {}},
            },
        });
        const cp = repository.contextPath;
        const host = createHostStore({
            contentDimensions,
            repository,
            siteNodePath: cp(site),
            documentNodePath: cp(`${site}/a`),
            // What the Neos UI holds once the open page is loaded: its content, fully loaded.
            contentNodes: repository.renderContentOf(`${site}/a`),
        });
        const service = loadContentCanvasService(host, repository);
        return {
            repository, host, cp,
            service,
            /** Sends the message and answers the page tree request it causes. */
            async write(documentNodeIds) {
                await service.reloadContent(write(documentNodeIds));
                await repository.respond();
            },
            node: path => host.state.cr.nodes.byContextPath[cp(path)],
        };
    }

    test('removes a content node the agent deleted from the content tree of the open page', async () => {
        const {repository, host, cp, write, node} = setup();
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        assert.deepEqual(host.childPaths(cp(`${site}/a/main`)), [cp(`${site}/a/main/text`), cp(`${site}/a/main/meta`)]);
        assert.equal(node(`${site}/a/main/tldr`), undefined);
    });

    test('adds a content node the agent created to the content tree of the open page', async () => {
        const {repository, host, cp, write, node} = setup();
        repository.putContent(`${site}/a/main/new`, {identifier: idNew, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'New text'}});
        await write([idA]);

        assert.deepEqual(host.childPaths(cp(`${site}/a/main`)), [cp(`${site}/a/main/tldr`), cp(`${site}/a/main/text`), cp(`${site}/a/main/meta`), cp(`${site}/a/main/new`)]);
        assert.equal(node(`${site}/a/main/new`)?.properties?.text, 'New text');
    });

    test('shows the properties the agent changed on a content node of the open page', async () => {
        const {repository, write, node} = setup();
        repository.putContent(`${site}/a/main/text`, {identifier: idText, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'New text', title: 'Renamed'}});
        await write([idA]);

        assert.equal(node(`${site}/a/main/text`).properties.text, 'New text');
        assert.equal(node(`${site}/a/main/text`).label, 'Renamed');
    });

    test('refreshes the content when the message does not say which pages changed', async () => {
        const {repository, host, cp, write} = setup();
        repository.remove(`${site}/a/main/tldr`);
        await write(undefined);

        assert.deepEqual(host.childPaths(cp(`${site}/a/main`)), [cp(`${site}/a/main/text`), cp(`${site}/a/main/meta`)]);
    });

    test('keeps the focus on a content node that still exists', async () => {
        const {repository, host, cp, write} = setup();
        host.store.dispatch(nodes.actions.focus(cp(`${site}/a/main/text`), 'page/main/text'));
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        assert.deepEqual(host.state.cr.nodes.focused, {fusionPath: 'page/main/text', contextPaths: [cp(`${site}/a/main/text`)]});
    });

    test('drops the focus on a content node the agent deleted', async () => {
        const {repository, host, cp, write} = setup();
        host.store.dispatch(nodes.actions.focus(cp(`${site}/a/main/tldr`), 'page/main/tldr'));
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        assert.deepEqual(host.state.cr.nodes.focused, {fusionPath: null, contextPaths: []});
    });

    test('keeps the page tree and reloads the canvas', async () => {
        const {repository, host, cp, write} = setup();
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`), cp(`${site}/b`)]);
        assert.equal(host.dispatched.filter(action => action.type === RELOAD).length, 1);
        assert.equal(host.state.cr.nodes.documentNode, cp(`${site}/a`));
    });

    test('leaves the content of the open page alone when the write changed other pages', async () => {
        const {repository, host, cp, write} = setup();
        repository.remove(`${site}/a/main/tldr`);
        await write([idB]);

        assert.deepEqual(repository.contentRequests, []);
        assert.deepEqual(host.childPaths(cp(`${site}/a/main`)), [cp(`${site}/a/main/tldr`), cp(`${site}/a/main/text`), cp(`${site}/a/main/meta`)]);
    });

    test('does not load the content of a page the agent deleted', async () => {
        const {repository, host, cp, write} = setup();
        repository.remove(`${site}/a`);
        await write([idA, idSite]);

        assert.deepEqual(repository.contentRequests, []);
        assert.equal(host.state.cr.nodes.documentNode, cp(site));
    });

    test('replaces a list property the agent shortened instead of merging it', async () => {
        const {repository, write, node} = setup();
        repository.putContent(`${site}/a/main/text`, {identifier: idText, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'Old text', tags: ['x']}});
        await write([idA]);

        assert.deepEqual(node(`${site}/a/main/text`).properties.tags, ['x']);
    });

    test('replaces a list property of the focused node and keeps the focus', async () => {
        const {repository, host, cp, write, node} = setup();
        host.store.dispatch(nodes.actions.focus(cp(`${site}/a/main/text`), 'page/main/text'));
        repository.putContent(`${site}/a/main/text`, {identifier: idText, nodeType: 'Neos.NodeTypes:Text', properties: {text: 'Old text', tags: []}});
        await write([idA]);

        assert.deepEqual(node(`${site}/a/main/text`).properties.tags, []);
        assert.deepEqual(host.state.cr.nodes.focused, {fusionPath: 'page/main/text', contextPaths: [cp(`${site}/a/main/text`)]});
    });

    test('keeps what Neos loaded later for a node, like its policy', async () => {
        const {host, cp, write, node} = setup();
        const policy = {canEdit: true, canRemove: true, disallowedNodeTypes: [], disallowedProperties: []};
        host.store.dispatch(nodes.actions.merge({[cp(`${site}/a/main/text`)]: {policy}}));
        await write([idA]);

        assert.deepEqual(node(`${site}/a/main/text`).policy, policy);
    });

    test('keeps a child that is neither content nor a content collection', async () => {
        const {repository, write, node} = setup();
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        assert.equal(node(`${site}/a/main/meta`)?.identifier, idMeta);
    });

    test('asks only for the document when it no longer exists', async () => {
        const {repository, service} = setup();
        repository.remove(`${site}/a`);
        // Without a page tree the canvas reloads and the content is loaded for the open document.
        await service.reloadContent(write([idA]));
        await repository.fail();

        assert.deepEqual(repository.contentRequests.map(request => request.operation), ['get']);
    });

    test('runs one content refresh at a time and loads the content once more after it', async () => {
        const {repository, host, cp, write, node} = setup();
        repository.holdContent = true;
        await write([idA]);
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);
        await write([idA]);

        assert.equal(repository.heldContentQueries, 1, 'the later writes wait for the running refresh');
        // The running refresh answers with the content before the deletion; it is outdated.
        const dispatchedBefore = host.dispatched.length;
        while (repository.heldContentQueries > 0) {
            await repository.answerContent();
        }

        assert.deepEqual(repository.contentRequests.map(request => request.operation), ['get', 'get', 'children', 'find']);
        assert.equal(host.dispatched.slice(dispatchedBefore).filter(action => action.type === nodes.actionTypes.ADD).length, 1);
        assert.deepEqual(host.childPaths(cp(`${site}/a/main`)), [cp(`${site}/a/main/text`), cp(`${site}/a/main/meta`)]);
        assert.equal(node(`${site}/a/main/tldr`), undefined);
    });

    test('does not apply the content of a page the editor left while it was loading', async () => {
        const {repository, host, cp, write, node} = setup();
        repository.holdContent = true;
        repository.remove(`${site}/a/main/tldr`);
        await write([idA]);

        host.openPage(cp(`${site}/b`));
        const dispatchedBefore = host.dispatched.length;
        while (repository.heldContentQueries > 0) {
            await repository.answerContent();
        }

        assert.deepEqual(host.dispatched.slice(dispatchedBefore), []);
        assert.equal(node(`${site}/a/main/tldr`)?.identifier, idTldr);
    });
});
