import assert from 'node:assert/strict';
import {beforeEach, describe, test} from 'vitest';
import {createContentRepository, createHostStore, loadContentCanvasService, nodes} from '../../testing/neosUiHost.js';
import {neosSites, siteWithDimensions} from '../../testing/neosSites.js';

// A write from a chat the editor does not look at refreshes the document tree in the real
// Neos UI 9.1.6 node store (see testing/neosUiHost.js), while the editor keeps working.

const site = '/sites/example';
const idA = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const idB = '0b7c8a1e-2f4d-4c55-9a3e-6d1f0e2b9c11';
const idC = '5f1d2e3c-4b5a-4987-8a6b-7c8d9e0f1a2b';
const idD = '9a8b7c6d-5e4f-4321-8fed-cba987654321';
const idSite = '11111111-2222-4333-8444-555555555555';
const idMain = '2c3d4e5f-6a7b-4c8d-9e0f-1a2b3c4d5e6f';
/** The reload-content message of a write that changed the given pages. */
const write = documentNodeIds => ({sourceTool: 'apply-patches', toolCallId: 'call-1', documentNodeIds});
const nodeTreeConfiguration = {loadingDepth: 4, presets: {default: {baseNodeType: 'Neos.Neos:Document'}}};

/** The dimension space point of the site the current test runs on. */
let dimensionSpacePoint = siteWithDimensions.dimensionSpacePoint;

function setup({pages = {[site]: idSite, [`${site}/a`]: idA, [`${site}/b`]: idB, [`${site}/b/c`]: idC}, open = `${site}/a`, configuration = nodeTreeConfiguration} = {}) {
    const repository = createContentRepository({workspaceName: 'user-editor', dimensionSpacePoint, pages});
    const cp = repository.contextPath;
    const openPage = cp(open);
    const contentCollection = repository.address(idMain);
    const text = repository.address(idD);
    const host = createHostStore({
        repository,
        siteNodePath: cp(site),
        documentNodePath: openPage,
        nodeTreeConfiguration,
        // What the guest frame adds for the open page: its content, as non-document children.
        contentNodes: {
            [openPage]: {contextPath: openPage, children: [{contextPath: contentCollection, role: 'content-collection', nodeType: 'Neos.Neos:ContentCollection'}]},
            [contentCollection]: {contextPath: contentCollection, parent: openPage, identifier: idMain, children: [{contextPath: text, role: 'content', nodeType: 'Neos.NodeTypes:Text'}]},
            [text]: {contextPath: text, parent: contentCollection, identifier: idD, children: []},
        },
    });
    const service = loadContentCanvasService(host, repository, {nodeTreeConfiguration: configuration});
    return {repository, host, service, cp, text};
}

for (const neosSite of neosSites) describe(neosSite.name, () => {
    beforeEach(() => {
        dimensionSpacePoint = neosSite.dimensionSpacePoint;
    });

    test('keeps the page the editor opened while a background tree refresh is in flight', async () => {
        const {repository, host, service, cp} = setup();
        await service.reloadContent(write([idC]));
        assert.equal(repository.openRequests, 1);

        host.openPage(cp(`${site}/b`));
        await repository.respond();

        assert.equal(host.state.cr.nodes.documentNode, cp(`${site}/b`));
    });

    test('removes a deleted first child from the document tree', async () => {
        const {repository, host, service, cp} = setup({open: `${site}/b/c`});
        repository.remove(`${site}/a`);
        await service.reloadContent(write([idA, idSite]));
        await repository.respond();

        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/b`)]);
    });

    test('removes a deleted last child from the document tree', async () => {
        const {repository, host, service, cp} = setup();
        repository.remove(`${site}/b`);
        await service.reloadContent(write([idB, idC, idSite]));
        await repository.respond();

        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`)]);
    });

    test('removes a deleted only child from the document tree', async () => {
        const {repository, host, service, cp} = setup();
        repository.remove(`${site}/b/c`);
        await service.reloadContent(write([idC, idB]));
        await repository.respond();

        assert.deepEqual(host.childPaths(cp(`${site}/b`)), []);
    });

    test('shows a moved page only under its new parent', async () => {
        const {repository, host, service, cp} = setup();
        const movedPage = cp(`${site}/b/c`);
        repository.move(`${site}/b/c`, site);
        await service.reloadContent(write([idC, idB, idSite]));
        await repository.respond();

        assert.deepEqual(host.childPaths(cp(`${site}/b`)), []);
        // A node address does not change when the node moves.
        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`), cp(`${site}/b`), movedPage]);
        assert.equal(host.state.cr.nodes.byContextPath[movedPage].parent, cp(site));
    });

    test('keeps the editor selection and the content of the open page', async () => {
        const {repository, host, service, cp, text} = setup();
        host.store.dispatch(nodes.actions.focus(text, 'page/main/text'));
        await service.reloadContent(write([idC]));
        await repository.respond();

        assert.deepEqual(host.state.cr.nodes.focused, {fusionPath: 'page/main/text', contextPaths: [text]});
        assert.deepEqual(host.childPaths(cp(`${site}/a`)), [repository.address(idMain)]);
    });

    test('asks for the nodes the Neos page tree shows', async () => {
        const {repository, host, service, cp} = setup();
        host.state.ui.pageTree.toggled = [cp(`${site}/b`)];
        host.store.dispatch(nodes.actions.copy(cp(`${site}/b/c`)));
        await service.reloadContent(write([idC]));

        assert.deepEqual(repository.treeRequests, [{
            contextPaths: [cp(site), cp(`${site}/a`)],
            args: ['Neos.Neos:Document', 4, [cp(`${site}/b`)], [cp(`${site}/b/c`)]],
            usage: 'PAGE_TREE',
        }]);
    });

    test('asks with the loading depth and the base node type the page tree is configured with', async () => {
        const {repository, service} = setup({configuration: {loadingDepth: 2, presets: {default: {baseNodeType: 'Acme.Site:Page'}}}});
        await service.reloadContent(write([idC]));

        assert.deepEqual(repository.treeRequests[0].args.slice(0, 2), ['Acme.Site:Page', 2]);
    });

    test('asks with the defaults of Neos when the page tree is not configured', async () => {
        const {repository, service} = setup({configuration: {}});
        await service.reloadContent(write([idC]));

        assert.deepEqual(repository.treeRequests[0].args.slice(0, 2), ['Neos.Neos:Document', 4]);
    });

    // Switches languages, which a site without dimensions cannot.
    test.runIf(neosSite === siteWithDimensions)('does nothing with the tree of a language the editor has left while it was loading', async () => {
        const {repository, host, service} = setup();
        repository.remove(`${site}/b`);
        await service.reloadContent(write([idB, idC, idSite]));

        // A language switch gives the store another site node and another open page.
        const english = identifier => JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'en'}, aggregateId: identifier});
        host.store.dispatch(nodes.actions.setDocumentNode(english(idA), english(idSite)));
        const dispatchedBefore = host.dispatched.length;
        await repository.respond();

        assert.deepEqual(host.dispatched.slice(dispatchedBefore), []);
    });

    test('applies only the newest tree response when an older one arrives last', async () => {
        const {repository, host, service, cp} = setup();
        await service.reloadContent(write([idB]));
        repository.remove(`${site}/b`);
        await service.reloadContent(write([idB, idC, idSite]));

        await repository.respond(1);
        await repository.respond(0);

        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`)]);
    });

    test('ignores an older tree response that arrives before the newest one', async () => {
        const {repository, host, service, cp} = setup();
        repository.move(`${site}/b/c`, site);
        await service.reloadContent(write([idC]));
        repository.remove(`${site}/c`);
        await service.reloadContent(write([idC]));

        await repository.respond(0);
        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`), cp(`${site}/b`)], 'the older response is not applied');
        await repository.respond(1);
        assert.deepEqual(host.childPaths(cp(site)), [cp(`${site}/a`), cp(`${site}/b`)]);
        assert.deepEqual(host.childPaths(cp(`${site}/b`)), []);
    });
});
