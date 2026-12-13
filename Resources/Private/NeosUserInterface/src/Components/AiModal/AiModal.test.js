import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'vitest';
import {loadModule} from '../../../testing/neosUiHost.js';

const nodeTypes = {
    // An inline editable property without a `ui.inline` block is valid in Neos: the UI falls back
    // to empty formatting (NodeTypesRegistry.getInlineEditorOptionsForProperty).
    'Neos.Demo:Content.Tldr': {properties: {
        text: {ui: {inlineEditable: true}},
    }},
    'Neos.Demo:Content.Text': {properties: {
        text: {ui: {inlineEditable: true, inline: {editorOptions: {formatting: {strong: true, em: false, a: true}}}}},
    }},
};

function setup(nodeType) {
    const {default: AiModal} = loadModule(readFileSync(new URL('./AiModal.tsx', import.meta.url), 'utf8'), {
        'react': {
            __esModule: true,
            default: {createElement: (type, props, ...children) => ({type, props, children})},
            PureComponent: class {
                constructor(props) {
                    this.props = props;
                }

                setState(update) {
                    this.state = {...this.state, ...update};
                }
            },
        },
        'prop-types': {__esModule: true, default: {object: {}, func: {}, string: {}, bool: {}}},
        'react-redux': {connect: () => component => component},
        '@neos-project/neos-ui-decorators': {neos: () => component => component},
        '@neos-project/react-ui-components': {},
        '@neos-project/neos-ui-i18n': {__esModule: true, default: 'I18n'},
        '@neos-project/neos-ui-redux-store': {actions: {UI: {FlashMessages: {add: () => undefined}}}, selectors: {}},
        '../../actions': {actions: {}, selectors: {}},
        '../CKEditor/CKEditor': {__esModule: true, default: 'CKEditor'},
        './AiModal.css': {},
    }, 'tsx');

    const calls = [];
    const node = {contextPath: '/sites/example/main/node-1@user-editor', nodeType};
    const modal = new AiModal({
        node,
        fullText: 'Some text',
        selectedText: '',
        nodeTypesRegistry: {get: name => nodeTypes[name]},
        configuration: {modifyTextModalPreferCustomPrompt: false},
        contentService: {getCurrentlyFocusedNodePathAndProperty: () => ({node, property: 'text'})},
        iFrameApiService: {callModule: data => calls.push(data), cancelCallModule: () => undefined},
        i18nRegistry: {translate: id => id},
        addFlashMessage: () => undefined,
    });

    return {modal, calls};
}

test('rephrases a property that has no inline editor options', async () => {
    const {modal, calls} = setup('Neos.Demo:Content.Tldr');

    await modal.handleGenerate('rephrase');

    assert.equal(calls.length, 1);
    assert.equal(calls[0].module, 'modify_selected_text');
    assert.equal(calls[0].arguments.allowedMarkdownFormattingOptions, '');
    assert.equal(modal.state.generationState, 'loading');
});

test('tells the assistant which formatting the property allows', async () => {
    const {modal, calls} = setup('Neos.Demo:Content.Text');

    await modal.handleGenerate('rephrase');

    assert.equal(calls[0].arguments.allowedMarkdownFormattingOptions, 'strong, link');
});
