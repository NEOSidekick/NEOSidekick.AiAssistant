import {readFileSync} from 'node:fs';
import {afterEach, describe, expect, it, vi} from 'vitest';
// @ts-ignore
import {loadModule} from '../../testing/neosUiHost.js';
// @ts-ignore
import {appContractFixture, captureFrameMessage} from '../../testing/appContract.js';

import {createContentTreeRequestHandler} from './contentTreeRequest';
import {createIFrameApiService} from './IFrameApiService';

const ASSISTANT_ORIGIN = 'https://app.example.test';

/**
 * Several chats can ask for the content tree at the same time. The request carries
 * data.requestId, and the response echoes it as data.requestId so each chat takes only the
 * answer to its own request.
 */
describe('get-content-tree', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    const request = (data?: {requestId?: unknown}) => {
        const postMessage = vi.fn();
        vi.stubGlobal('document', {getElementById: () => ({dataset: {loaded: ''}, contentWindow: {postMessage}})});
        vi.spyOn(console, 'log').mockImplementation(() => undefined);
        const handle = createContentTreeRequestHandler({
            contentTreeService: {getDocumentContentTree: () => ({rootNode: {id: 'abc'}}), getSiteNodeName: () => 'academy'},
            store: {getState: () => ({cr: {contentDimensions: {byName: {}, active: {language: ['de']}}}})},
            contentDimensions: {},
            translate: (label: string) => label,
            iFrameApiService: createIFrameApiService(ASSISTANT_ORIGIN),
        });

        const handled = handle({data: {version: '1.0', eventName: 'get-content-tree', ...(data === undefined ? {} : {data})}});

        return {handled, response: postMessage.mock.calls[0]?.[0]};
    };

    it('echoes the request id in the response', () => {
        const {handled, response} = request({requestId: 'chat-2:7'});

        expect(handled).toBe(true);
        expect(response).toEqual({
            version: '1.0',
            eventName: 'content-tree-response',
            data: {
                requestId: 'chat-2:7',
                contentTree: {rootNode: {id: 'abc'}},
                siteNodeName: 'academy',
                contentDimensions: {},
                activeDimensions: {language: ['de']},
            },
        });
    });

    it('echoes the request id verbatim', () => {
        expect(request({requestId: ' a b '}).response.data.requestId).toBe(' a b ');
    });

    it.each([
        ['no data', undefined],
        ['no request id', {}],
        ['an empty request id', {requestId: ''}],
        ['a request id that is not a string', {requestId: 7}],
        ['a request id object', {requestId: {id: 'x'}}],
    ])('omits the request id for a request with %s', (_label, data) => {
        const {handled, response} = request(data);

        expect(handled).toBe(true);
        expect(response.eventName).toBe('content-tree-response');
        expect(response.data).not.toHaveProperty('requestId');
        expect(response.data.contentTree).toEqual({rootNode: {id: 'abc'}});
    });

    it('leaves other messages to other handlers', () => {
        const postMessage = vi.fn();
        vi.stubGlobal('document', {getElementById: () => ({dataset: {loaded: ''}, contentWindow: {postMessage}})});
        const handle = createContentTreeRequestHandler({
            contentTreeService: {getDocumentContentTree: () => null, getSiteNodeName: () => ''},
            store: {getState: () => ({})},
            contentDimensions: null,
            translate: (label: string) => label,
            iFrameApiService: createIFrameApiService(ASSISTANT_ORIGIN),
        });

        expect(handle({data: {eventName: 'neosidekick-silent-authorize', data: {requestId: 'x'}}})).toBe(false);
        expect(postMessage).not.toHaveBeenCalled();
    });
});

/**
 * The Neos UI 9 store has no default preset and no fallback chains. The assistant gets the
 * dimensions as the plugin describes them for it (the shape of document-nodes'
 * contentDimensions), with labels the server could not translate translated here.
 */
describe('content dimensions of get-content-tree', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('are the configured description, not the Neos UI store', () => {
        const postMessage = vi.fn();
        vi.stubGlobal('document', {getElementById: () => ({dataset: {loaded: ''}, contentWindow: {postMessage}})});
        vi.spyOn(console, 'log').mockImplementation(() => undefined);
        const handle = createContentTreeRequestHandler({
            contentTreeService: {getDocumentContentTree: () => null, getSiteNodeName: () => 'example'},
            store: {getState: () => ({cr: {contentDimensions: {
                byName: {language: {label: 'Store', presets: {de_CH: {values: ['de_CH']}}}},
                active: {language: ['de_CH']},
            }}})},
            contentDimensions: {
                language: {
                    label: 'Vendor.Site:Main:dimension.language',
                    defaultPreset: 'de',
                    presets: {
                        de: {label: 'Deutsch', values: ['de'], sync: false},
                        de_CH: {label: 'Schweizerdeutsch', values: ['de_CH', 'de'], sync: false},
                    },
                },
            },
            translate: (label: string) => label === 'Vendor.Site:Main:dimension.language' ? 'Sprache' : label,
            iFrameApiService: createIFrameApiService(ASSISTANT_ORIGIN),
        });

        handle({data: {version: '1.0', eventName: 'get-content-tree'}});

        expect(postMessage.mock.calls[0][0].data.contentDimensions).toEqual({
            language: {
                label: 'Sprache',
                defaultPreset: 'de',
                presets: {
                    de: {label: 'Deutsch', values: ['de'], sync: false},
                    de_CH: {label: 'Schweizerdeutsch', values: ['de_CH', 'de'], sync: false},
                },
            },
        });
        expect(postMessage.mock.calls[0][0].data.activeDimensions).toEqual({language: ['de_CH']});
    });
});

describe('the content-tree-response message', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('matches the app contract fixture', () => {
        const fixture = appContractFixture('content-tree-response');
        const {contentTree} = fixture.data;
        const pageAddress = contentTree.documentContextPath;
        const address = (aggregateId: string) => JSON.stringify({...JSON.parse(pageAddress), aggregateId});
        const page = contentTree.rootNode;
        const main = page.children.main;
        const text = main.nodes[0];
        const siteAddress = address('a0b1c2d3-0000-4000-8000-000000000001');
        const byContextPath = {
            [siteAddress]: {identifier: 'a0b1c2d3-0000-4000-8000-000000000001', name: fixture.data.siteNodeName, nodeType: 'Neos.Demo:Document.HomePage', properties: {}, children: []},
            [pageAddress]: {identifier: page.id, name: 'about', nodeType: page.nodeType, properties: {...page.properties, _hiddenInMenu: false}, children: [
                {contextPath: address(main.id), nodeType: main.nodeType},
            ]},
            [address(main.id)]: {identifier: main.id, name: 'main', nodeType: main.nodeType, properties: {}, children: [
                {contextPath: address(text.id), nodeType: text.nodeType},
            ]},
            [address(text.id)]: {identifier: text.id, name: 'text-1', nodeType: text.nodeType, properties: text.properties, children: []},
        };
        const state = {cr: {
            nodes: {documentNode: pageAddress, siteNode: siteAddress, byContextPath},
            contentDimensions: {byName: {}, active: fixture.data.activeDimensions},
        }};
        const nodeTypes: Record<string, object> = {'Neos.Neos:ContentCollection': {constraints: {nodeTypes: {'*': false, [text.nodeType]: true}}}};
        const roles: Record<string, string[]> = {content: [text.nodeType], contentCollection: [main.nodeType]};
        const {ContentTreeService} = loadModule(readFileSync(new URL('./ContentTreeService.ts', import.meta.url), 'utf8'), {
            '@neos-project/neos-ui-backend-connector': {},
            '@neos-project/neos-ui-redux-store': {actions: {}, selectors: {CR: {Nodes: {siteNodeSelector: (s: typeof state) => s.cr.nodes.byContextPath[s.cr.nodes.siteNode]}}}},
        });
        const contentTreeService = new ContentTreeService({getState: () => state}, {
            getRole: (role: string) => role,
            hasRole: (nodeType: string, role: string) => roles[role]?.includes(nodeType) ?? false,
            get: (nodeType: string) => nodeTypes[nodeType] ?? null,
        });
        vi.useFakeTimers({toFake: ['Date'], now: new Date(contentTree.generatedAt)});
        const handle = createContentTreeRequestHandler({
            contentTreeService,
            store: {getState: () => state},
            contentDimensions: fixture.data.contentDimensions,
            translate: (label: string) => label,
            iFrameApiService: createIFrameApiService(ASSISTANT_ORIGIN),
        });

        const message = captureFrameMessage(() => handle({data: {version: '1.0', eventName: 'get-content-tree', data: {requestId: fixture.data.requestId}}}));

        expect(message).toEqual(fixture);
    });
});
