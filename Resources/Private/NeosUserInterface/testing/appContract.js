/**
 * The messages the plugin sends to the assistant app are pinned by the JSON fixtures in
 * Tests/Fixtures/AppContract. The app keeps copies of them and runs its parsers against them.
 */
import {readFileSync} from 'node:fs';
import {vi} from 'vitest';

export function appContractFixture(name) {
    return JSON.parse(readFileSync(new URL(`../../../../Tests/Fixtures/AppContract/${name}.json`, import.meta.url), 'utf8'));
}

/** Runs `send` against a loaded assistant frame and returns the one message posted to it. */
export function captureFrameMessage(send) {
    const postMessage = vi.fn();
    const originalDocument = globalThis.document;
    const log = vi.spyOn(console, 'log').mockImplementation(() => undefined);
    globalThis.document = {getElementById: () => ({dataset: {loaded: ''}, contentWindow: {postMessage}})};
    try {
        send();
    } finally {
        globalThis.document = originalDocument;
        log.mockRestore();
    }
    if (postMessage.mock.calls.length !== 1) {
        throw new Error(`Expected one message to the assistant frame, got ${postMessage.mock.calls.length}`);
    }
    return postMessage.mock.calls[0][0];
}
