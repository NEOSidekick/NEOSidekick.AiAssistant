import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {afterEach, test, vi} from 'vitest';
import {loadModule} from '../../testing/neosUiHost.js';

// When the plugin may read the page in the content canvas.

class AiAssistantError extends Error {
    constructor(message, code) {
        super(message);
        this.code = code;
    }
}

function createContentService(guestFrame) {
    vi.stubGlobal('document', {getElementsByName: name => (name === 'neos-content-main' && guestFrame ? [guestFrame] : [])});
    const {ContentService} = loadModule(readFileSync(new URL('./ContentService.ts', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-backend-connector': {default: {}},
        '../AiAssistantError': {__esModule: true, default: AiAssistantError},
        '@neos-project/neos-ui-redux-store': {actions: {}, selectors: {UI: {Inspector: {transientValues: () => ({})}}}},
        'immer': {produce: () => undefined},
        'lodash.mapvalues': () => undefined,
        './ApiService': {},
    });
    const registry = {get: () => ({get: () => undefined})};
    return new ContentService(registry, {getState: () => ({})});
}

const frameWith = (contentDocument) => ({contentDocument});
const page = {readyState: 'complete', location: {href: 'https://example.test/bergab'}, title: 'Bergab - Site', body: {innerHTML: '<h1>Bergab</h1>'}};

afterEach(() => {
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

test('there is no page to read before the canvas exists, on its blank document and while the page is parsed', () => {
    assert.equal(createContentService(null).getLoadedGuestFrameDocument(), null);
    assert.equal(createContentService(frameWith(null)).getLoadedGuestFrameDocument(), null);
    assert.equal(createContentService(frameWith({...page, location: {href: 'about:blank'}})).getLoadedGuestFrameDocument(), null);
    assert.equal(createContentService(frameWith({...page, readyState: 'loading'})).getLoadedGuestFrameDocument(), null);
});

test('a parsed page can be read, also when it has no title', () => {
    assert.equal(createContentService(frameWith(page)).getLoadedGuestFrameDocument(), page);
    const untitled = {...page, readyState: 'interactive', title: ''};
    assert.equal(createContentService(frameWith(untitled)).getLoadedGuestFrameDocument(), untitled);
});

test('a generation waits for the page and gives up with an error after 15 s', async () => {
    vi.useFakeTimers();
    const guestFrame = frameWith({...page, readyState: 'loading'});
    const contentService = createContentService(guestFrame);

    const title = contentService.getGuestFrameDocumentTitle();
    await vi.advanceTimersByTimeAsync(1000);
    guestFrame.contentDocument = page;
    await vi.advanceTimersByTimeAsync(100);
    assert.equal(await title, 'Bergab - Site');

    guestFrame.contentDocument = null;
    const content = contentService.getGuestFrameDocumentHtml();
    const failure = assert.rejects(content, {message: 'The page content did not finish loading.'});
    await vi.advanceTimersByTimeAsync(15200);
    await failure;
});

test('SidekickClientEval:DocumentUri() reads the URI of the loaded page', async () => {
    const node = {properties: {}};
    const withMeta = {...page, URL: 'https://example.test/bergab?preview', querySelector: () => ({content: 'https://example.test/bergab'})};
    assert.equal(await createContentService(frameWith(withMeta)).processClientEval('SidekickClientEval:DocumentUri()', node, node), 'https://example.test/bergab');
    const withoutMeta = {...withMeta, querySelector: () => null};
    assert.equal(await createContentService(frameWith(withoutMeta)).processClientEval('SidekickClientEval:DocumentUri()', node, node), 'https://example.test/bergab?preview');
});
