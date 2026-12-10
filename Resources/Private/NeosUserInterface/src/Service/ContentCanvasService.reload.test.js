import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {describe, test} from 'vitest';
import {createContentRepository, createHostStore, loadContentCanvasService, loadModule} from '../../testing/neosUiHost.js';
import {neosSites, siteWithDimensions} from '../../testing/neosSites.js';

// `reload-content` contract: data: {sourceTool, toolCallId, documentNodeIds?: string[]}, one
// message per write. Workspace info and document tree are refreshed for every message, the
// canvas only when the open page is in the list (or the list is missing or malformed). The
// store is the real Neos UI 8.4.3 node store (see testing/neosUiHost.js).

const site = '/sites/example';
const idSite = '11111111-2222-4333-8444-555555555555';
const idA = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
const idB = '0b7c8a1e-2f4d-4c55-9a3e-6d1f0e2b9c11';
const idC = '5f1d2e3c-4b5a-4987-8a6b-7c8d9e0f1a2b';
const RELOAD = 'UI.ContentCanvas.RELOAD';

describe.each(neosSites)('on a site $name', neosSite => {
    const {context, contentDimensions} = neosSite;

    function setup({open = `${site}/b/c`} = {}) {
        const repository = createContentRepository({context, pages: {
            [site]: idSite, [`${site}/a`]: idA, [`${site}/b`]: idB, [`${site}/b/c`]: idC,
        }});
        const cp = repository.contextPath;
        const host = createHostStore({repository, contentDimensions, siteNodePath: cp(site), documentNodePath: cp(open)});
        const service = loadContentCanvasService(host, repository);
        return {
            repository, host, service, cp,
            /** Sends the message and answers the tree request it causes. */
            async write(data) {
                await service.reloadContent({sourceTool: 'apply-patches', toolCallId: 'call-1', ...data});
                await repository.respond();
            },
            canvasReloads: () => host.dispatched.filter(action => action.type === RELOAD).map(action => action.payload.uri),
            canvas: () => ({src: host.state.ui.contentCanvas.src, documentNode: host.state.cr.nodes.documentNode}),
        };
    }

    test('reloads the canvas when the list names the open page', async () => {
        const fixture = setup();
        await fixture.write({documentNodeIds: [idA, idC]});

        assert.deepEqual(fixture.canvasReloads(), [fixture.repository.render(`${site}/b/c`).uri]);
        assert.equal(fixture.repository.workspaceInfoRequests, 1);
        assert.equal(fixture.repository.treeRequests.length, 1);
    });

    test('reloads the canvas at the preview address Neos keeps for the open page', async () => {
        const fixture = setup();
        const previewUrl = 'https://example.test/neos/preview?node=the-open-page';
        fixture.host.state.ui.contentCanvas = {...fixture.host.state.ui.contentCanvas, previewUrl};
        await fixture.write({documentNodeIds: [idC]});

        assert.deepEqual(fixture.canvasReloads(), [previewUrl]);
    });

    test('does not reload a canvas that has no address yet', async () => {
        const fixture = setup();
        fixture.host.state.ui.contentCanvas = {src: null};
        await fixture.write({});

        assert.deepEqual(fixture.canvasReloads(), []);
    });

    test('reloads the canvas without asking for the tree when Neos has no site node yet', async () => {
        const fixture = setup();
        fixture.host.state.cr.nodes = {...fixture.host.state.cr.nodes, siteNode: null};
        await fixture.service.reloadContent({documentNodeIds: [idC]});

        assert.equal(fixture.canvasReloads().length, 1);
        assert.equal(fixture.repository.treeRequests.length, 0);
    });

    test('keeps the canvas for a later write to other pages, after a write reloaded it', async () => {
        const fixture = setup();
        await fixture.write({documentNodeIds: [idC]});
        await fixture.write({documentNodeIds: [idA]});

        assert.equal(fixture.canvasReloads().length, 1);
    });

    test('refreshes workspace info and tree but keeps the canvas when the list names only other pages', async () => {
        const fixture = setup();
        await fixture.write({documentNodeIds: [idA, idB]});

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.equal(fixture.repository.workspaceInfoRequests, 1);
        assert.equal(fixture.repository.treeRequests.length, 1);
    });

    test('reloads the canvas as before when the list is missing, empty or not a list of identifiers', async () => {
        const messages = [
            {},
            {documentNodeIds: []},
            {documentNodeIds: idA},
            {documentNodeIds: [idA, 42]},
            {documentNodeIds: [idA, '  ']},
            {documentNodeIds: {0: idA}},
            // The single field of the previous contract is gone.
            {documentNodeId: idA},
        ];
        for (const data of messages) {
            const fixture = setup();
            await fixture.write(data);
            assert.equal(fixture.canvasReloads().length, 1, JSON.stringify(data));
        }
    });

    test('reloads the canvas as before when the identifier of the open page is unknown', () => {
        const {shouldReloadContentCanvas} = loadModule(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
            '@neos-project/neos-ui-redux-store': {},
            '@neos-project/neos-ui-backend-connector': {},
        });
        assert.equal(shouldReloadContentCanvas([idA], null), true);
        assert.equal(shouldReloadContentCanvas([` ${idA} `], idA), true);
        assert.equal(shouldReloadContentCanvas([idB], idA), false);
        // A context path is not the identifier the content tree reports.
        assert.equal(shouldReloadContentCanvas([`${site}/a@${context}`], idA), false);
    });

    test('opens the closest remaining parent page when the open page was deleted', async () => {
        const fixture = setup();
        fixture.repository.remove(`${site}/b/c`);
        await fixture.write({documentNodeIds: [idC]});

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/b`).uri, documentNode: fixture.cp(`${site}/b`)});
    });

    test('opens the closest remaining page above when a parent of the open page was deleted', async () => {
        const fixture = setup();
        fixture.repository.remove(`${site}/b`);
        await fixture.write({documentNodeIds: [idB, idC]});

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(site).uri, documentNode: fixture.cp(site)});
    });

    test('opens the open page at its new place when it was moved', async () => {
        const fixture = setup();
        fixture.repository.move(`${site}/b/c`, `${site}/a`);
        await fixture.write({documentNodeIds: [idC]});

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/a/c`).uri, documentNode: fixture.cp(`${site}/a/c`)});
    });

    test('opens the open page at its new place when a parent of it was moved', async () => {
        const fixture = setup();
        fixture.repository.move(`${site}/b`, `${site}/a`);
        await fixture.write({documentNodeIds: [idB, idC]});

        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/a/b/c`).uri, documentNode: fixture.cp(`${site}/a/b/c`)});
    });

    test('looks the moved page up when the page tree does not show its new place', async () => {
        const fixture = setup();
        fixture.repository.move(`${site}/b/c`, `${site}/a`);
        fixture.repository.omitFromTree.add(`${site}/a/c`);
        await fixture.write({documentNodeIds: [idC]});

        assert.deepEqual(fixture.repository.lookups, [{contextPaths: fixture.cp(site), selector: '#' + idC}]);
        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/a/c`).uri, documentNode: fixture.cp(`${site}/a/c`)});
        // The store knows the page it now shows, though the page tree did not load it.
        assert.equal(fixture.host.state.cr.nodes.byContextPath[fixture.cp(`${site}/a/c`)]?.identifier, idC);
    });

    test('leaves the page alone that the editor opened while the moved page was looked up', async () => {
        const fixture = setup();
        fixture.repository.move(`${site}/b/c`, `${site}/a`);
        fixture.repository.omitFromTree.add(`${site}/a/c`);
        fixture.repository.holdLookups = true;
        await fixture.write({documentNodeIds: [idC]});
        assert.equal(fixture.repository.lookups.length, 1);

        fixture.host.openPage(fixture.cp(`${site}/a`));
        await fixture.repository.answerLookup();

        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/a`).uri, documentNode: fixture.cp(`${site}/a`)});
    });

    test('lets the newest write decide where to go when it arrives while the moved page is looked up', async () => {
        const fixture = setup();
        fixture.repository.move(`${site}/b/c`, `${site}/a`);
        fixture.repository.omitFromTree.add(`${site}/a/c`);
        fixture.repository.holdLookups = true;
        await fixture.write({documentNodeIds: [idC]});

        // The next write deletes the moved page before the lookup of its new place is answered.
        fixture.repository.remove(`${site}/a/c`);
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        await fixture.repository.answerLookup();
        assert.equal(fixture.host.state.cr.nodes.documentNode, fixture.cp(`${site}/b/c`), 'the outdated lookup opens nothing');

        await fixture.repository.respond();
        await fixture.repository.answerLookup();

        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/b`).uri, documentNode: fixture.cp(`${site}/b`)});
    });

    test('moves away from a deleted open page even when the message does not name it', async () => {
        const fixture = setup();
        fixture.repository.remove(`${site}/b/c`);
        await fixture.write({documentNodeIds: [idB]});

        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/b`).uri, documentNode: fixture.cp(`${site}/b`)});
    });

    test('leaves the page alone that the editor opened while the tree was loading', async () => {
        const fixture = setup();
        fixture.repository.remove(`${site}/b/c`);
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        fixture.host.openPage(fixture.cp(`${site}/a`));
        await fixture.repository.respond();

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.equal(fixture.host.state.cr.nodes.documentNode, fixture.cp(`${site}/a`));
    });

    test('does not reload the canvas for a changed page the editor left while the tree was loading', async () => {
        const fixture = setup();
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        fixture.host.openPage(fixture.cp(`${site}/a`));
        await fixture.repository.respond();

        assert.deepEqual(fixture.canvasReloads(), []);
        assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/a`).uri, documentNode: fixture.cp(`${site}/a`)});
    });

    test('reloads the canvas once for overlapping writes, after the newest tree arrived', async () => {
        const fixture = setup();
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        await fixture.service.reloadContent({documentNodeIds: [idA]});
        assert.deepEqual(fixture.canvasReloads(), []);

        await fixture.repository.respond(0);
        assert.deepEqual(fixture.canvasReloads(), [], 'the older tree is not applied');
        await fixture.repository.respond(1);
        assert.equal(fixture.canvasReloads().length, 1);
    });

    test('waits for the newest tree when an older tree request fails', async () => {
        const fixture = setup();
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        await fixture.service.reloadContent({documentNodeIds: [idA]});

        await fixture.repository.fail(0);
        assert.deepEqual(fixture.canvasReloads(), [], 'the failure of the older request decides nothing');
        await fixture.repository.respond(1);
        assert.equal(fixture.canvasReloads().length, 1);
    });

    test('reloads the canvas when the tree cannot be loaded', async () => {
        const fixture = setup();
        await fixture.service.reloadContent({documentNodeIds: [idC]});
        await fixture.repository.fail();

        assert.equal(fixture.canvasReloads().length, 1);
    });

    // Only a site with dimensions has another language to switch to.
    if (neosSite === siteWithDimensions) {
        test('does not open the variant in another language of a deleted open page', async () => {
            const fixture = setup();
            // On the clipboard since the editor copied the page in English.
            fixture.repository.extraTreeNodes.push({
                ...fixture.repository.render(`${site}/b/c`),
                contextPath: `${site}/b/c@user-editor;language=en`,
                uri: 'https://example.test/neos/preview?node=the-english-variant',
            });
            fixture.repository.remove(`${site}/b/c`);
            await fixture.write({documentNodeIds: [idC]});

            assert.deepEqual(fixture.canvas(), {src: fixture.repository.render(`${site}/b`).uri, documentNode: fixture.cp(`${site}/b`)});
        });
    }
});
