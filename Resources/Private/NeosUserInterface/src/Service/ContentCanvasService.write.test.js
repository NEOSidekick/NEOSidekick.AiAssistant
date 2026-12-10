import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {afterEach, test} from 'vitest';
import {loadModule} from '../../testing/neosUiHost.js';

const nodePath = JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'en'}, aggregateId: 'conclusion',
});

// Stands in for the browser: accepts only the two attribute selectors the service asks for and,
// like a browser, rejects a value with an unescaped quote.
function createGuestDocument(fields) {
    const attribute = String.raw`"((?:[^"\\]|\\.)*)"`;
    const pattern = new RegExp(String.raw`^\[data-__neos-editable-node-contextpath=${attribute}\]\[data-__neos-property=${attribute}\]$`);
    const unescape = value => value.replace(/\\(.)/g, '$1');
    return {
        querySelector: selector => {
            if (selector === '.typing-caret') {
                return null;
            }
            const match = pattern.exec(selector);
            if (!match) {
                throw new SyntaxError(`'${selector}' is not a valid selector.`);
            }
            return fields.find(field => field.nodePath === unescape(match[1]) && field.propertyName === unescape(match[2])) ?? null;
        },
    };
}

const originalDocument = globalThis.document;
const originalCss = globalThis.CSS;
afterEach(() => {
    globalThis.document = originalDocument;
    globalThis.CSS = originalCss;
});

test('writes generated text into the inline editor of a node addressed by a JSON node address', () => {
    const written = [];
    const field = {nodePath, propertyName: 'text', ckeditorInstance: {setData: value => written.push(value)}, classList: {add: () => undefined}};
    globalThis.document = {getElementsByName: () => [{contentDocument: createGuestDocument([field])}]};
    globalThis.CSS = {escape: value => value.replace(/[^a-zA-Z0-9_-]/g, character => '\\' + character)};

    const {ContentCanvasService} = loadModule(readFileSync(new URL('./ContentCanvasService.ts', import.meta.url), 'utf8'), {
        '@neos-project/neos-ui-redux-store': {actions: {}},
        '@neos-project/neos-ui-backend-connector': {},
    });
    let listener;
    new ContentCanvasService(
        {get: () => ({})},
        {getState: () => ({cr: {nodes: {byContextPath: {[nodePath]: {contextPath: nodePath}}}}}), dispatch: () => undefined},
        {listenToMessages: callback => {listener = callback;}}
    );

    listener({data: {version: '1.0', eventName: 'write-content', data: {nodePath, propertyName: 'text', value: '<p>In short</p>', isFinished: false}}});

    assert.deepEqual(written, ['<p>In short</p>']);
});
