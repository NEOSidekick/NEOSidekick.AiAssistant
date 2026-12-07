import {afterEach, describe, expect, it, vi} from 'vitest';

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
            translate: (label: string) => label,
            iFrameApiService: createIFrameApiService(ASSISTANT_ORIGIN),
        });

        expect(handle({data: {eventName: 'neosidekick-silent-authorize', data: {requestId: 'x'}}})).toBe(false);
        expect(postMessage).not.toHaveBeenCalled();
    });
});
