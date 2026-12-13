import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {transformSync} from 'esbuild';
import {beforeEach, test} from 'vitest';

// The Neos UI keys inspector editors by `node.contextPath + propertyId`
// (neos-ui/src/Containers/RightSideBar/Inspector/PropertyGroup/index.js in 9.1.6 and 8.4.3), and
// renders only the open tab and the open groups. So the inspector throws the editor away and
// mounts a new one when the editor switches tabs or groups, and when the guest frame finishes
// loading the page in another dimension (`setDocumentNode`: a new context path for the same node).
// A request that is still running when that happens must not be lost.

const require = createRequire(import.meta.url);

function loadEditor() {
    const code = transformSync(readFileSync(new URL('./FocusKeywordEditor.tsx', import.meta.url), 'utf8'), {
        loader: 'tsx',
        format: 'cjs',
        target: 'es2020',
        tsconfigRaw: {compilerOptions: {experimentalDecorators: true}},
    }).code;
    const imports = {
        'react': require('react'),
        'react-redux': {connect: () => component => component},
        'prop-types': require('prop-types'),
        '@neos-project/neos-ui-decorators': {neos: () => component => component},
        '@neos-project/react-ui-components': {Button: 'Button', Icon: 'Icon'},
        '@neos-project/neos-ui-redux-store': {actions: {UI: {FlashMessages: {add: () => undefined}}}, selectors: {}},
        '@neos-project/neos-ui-editors': {TextField: 'TextField'},
        '../Service/contentDimensions': require('../Service/contentDimensions.ts'),
        './index.css': {},
    };
    const module = {exports: {}};
    new Function('module', 'exports', 'require', code)(module, module.exports, name => {
        if (name in imports) {
            return imports[name];
        }
        throw new Error('Missing import: ' + name);
    });
    return module.exports.default;
}

/**
 * Mounts the editor like React does: it renders on mount, on setState and on forceUpdate while it is
 * mounted, and updates are dropped once it is unmounted (React ignores them on an unmounted class
 * component). Assertions read the last rendered output, so an editor that is not told about a change
 * keeps showing the old one.
 */
function mount(Editor, props) {
    let mounted = true;
    let updatesAfterUnmount = 0;
    let rendered;
    const instance = new Editor(props);
    instance.props = props;
    const render = () => {
        rendered = instance.render();
    };
    instance.updater = {
        isMounted: () => mounted,
        enqueueSetState(component, partialState) {
            if (!mounted) {
                updatesAfterUnmount++;
                return;
            }
            const update = typeof partialState === 'function' ? partialState(component.state, component.props) : partialState;
            component.state = {...component.state, ...update};
            render();
        },
        enqueueForceUpdate() {
            if (!mounted) {
                updatesAfterUnmount++;
                return;
            }
            render();
        },
        enqueueReplaceState() {},
    };
    render();
    instance.componentDidMount?.();
    const find = className => {
        const found = [];
        const walk = element => {
            if (Array.isArray(element)) {
                element.forEach(walk);
            } else if (element && typeof element === 'object' && element.props) {
                if (element.props.className === className) {
                    found.push(element);
                }
                walk(element.props.children);
            }
        };
        walk(rendered);
        return found;
    };
    return {
        updatesAfterUnmount: () => updatesAfterUnmount,
        unmount() {
            instance.componentWillUnmount?.();
            mounted = false;
        },
        generateButton: () => find('neosidekick__editor__generate-button')[0],
        suggestions: () => find('neosidekick__editor__suggestion-button').map(button => button.props.children),
    };
}

const flush = async () => {
    for (let i = 0; i < 10; i++) {
        await new Promise(resolve => setTimeout(resolve, 0));
    }
};

const pageId = 'cfd828ae-4540-4ad1-852f-36a2a2324fde';
/** A Neos 9 context path: the serialized node address, which names the dimension space point. */
const contextPath = language => JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language}, aggregateId: pageId});
const page = language => ({contextPath: contextPath(language), identifier: pageId, parent: null, properties: {}});

let Editor;
let requests;
let currentDocument;
let flashMessages;

function editorProps({node, activeLanguage}) {
    return {
        id: '__neos__editor__property---focusKeyword',
        identifier: 'focusKeyword',
        value: '',
        commit: () => undefined,
        options: {module: 'focus_keyword_generator', arguments: {content: 'SidekickClientEval:documentContent'}},
        activeContentDimensions: {language: [activeLanguage]},
        node,
        parentNode: null,
        i18nRegistry: {translate: (id, fallback) => fallback ?? id},
        externalService: {
            generate: (module, language, userInput) => new Promise((resolve, reject) => {
                requests.push({module, language, userInput, resolve, reject});
            }),
        },
        contentService: {
            processObjectWithClientEval: async () => ({content: '<p>Page</p>'}),
            getCurrentDocumentNode: () => currentDocument,
        },
        addFlashMessage: (...message) => flashMessages.push(message),
        frontendConfiguration: {defaultLanguage: 'de', languageDimensionName: 'language'},
    };
}

beforeEach(() => {
    // A fresh module per test: suggestions must not leak between tests.
    Editor = loadEditor();
    requests = [];
    currentDocument = page('en');
    flashMessages = [];
});

test('shows the suggestions on the editor the inspector mounted while the request was running', async () => {
    const first = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    first.generateButton().props.onClick();
    await flush();
    assert.equal(requests.length, 1);

    // e.g. the editor switched inspector tabs and back: same node, new editor instance
    first.unmount();
    const second = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));

    requests[0].resolve(['seo tools', 'keyword research']);
    await flush();

    assert.deepEqual(second.suggestions(), ['seo tools', 'keyword research']);
    assert.equal(first.updatesAfterUnmount(), 0, 'the unmounted editor must stop listening');
});

test('keeps the generate button disabled on the remounted editor while the request is running', async () => {
    const first = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    first.generateButton().props.onClick();
    await flush();
    first.unmount();

    const second = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));

    assert.equal(second.generateButton().props.disabled, true);
    second.generateButton().props.onClick();
    await flush();
    assert.equal(requests.length, 1, 'the remounted editor must not start a second request');
});

test('does not calculate for the previous page while the page of the selected dimension is still loading', async () => {
    // Right after the editor picks English in the dimension switcher, the Neos UI already reports
    // English as active, but the inspector (and the guest frame) still show the German page.
    currentDocument = page('de');
    const stale = mount(Editor, editorProps({node: page('de'), activeLanguage: 'en'}));

    assert.equal(stale.generateButton().props.disabled, true);
    stale.generateButton().props.onClick();
    await flush();
    assert.equal(requests.length, 0);

    // The guest frame finished loading the English page: the inspector mounts a new editor for it.
    stale.unmount();
    currentDocument = page('en');
    const english = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    assert.equal(english.generateButton().props.disabled, false);
    english.generateButton().props.onClick();
    await flush();

    assert.equal(requests.length, 1);
    assert.equal(requests[0].language, 'en');
    requests[0].resolve(['seo tools']);
    await flush();
    assert.deepEqual(english.suggestions(), ['seo tools']);
});

test('does not show the suggestions of one language on the page in another language', async () => {
    const english = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    english.generateButton().props.onClick();
    await flush();
    requests[0].resolve(['seo tools']);
    await flush();
    english.unmount();
    currentDocument = page('de');

    const german = mount(Editor, editorProps({node: page('de'), activeLanguage: 'de'}));

    assert.deepEqual(german.suggestions(), []);
    assert.equal(german.generateButton().props.disabled, false);
});

test('calculates on sites without a language dimension', async () => {
    const node = {contextPath: JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: [], aggregateId: pageId}), identifier: pageId, parent: null, properties: {}};
    currentDocument = node;
    const editor = mount(Editor, {...editorProps({node, activeLanguage: 'en'}), activeContentDimensions: {}});

    assert.equal(editor.generateButton().props.disabled, false);
    editor.generateButton().props.onClick();
    await flush();
    assert.equal(requests[0].language, 'de');
});

test('calculates again when the suggestions are shown', async () => {
    const editor = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    editor.generateButton().props.onClick();
    await flush();
    requests[0].resolve(['seo tools']);
    await flush();
    assert.deepEqual(editor.suggestions(), ['seo tools']);

    assert.equal(editor.generateButton().props.disabled, false);
    editor.generateButton().props.onClick();
    await flush();
    assert.equal(requests.length, 2);
    requests[1].resolve(['keyword research']);
    await flush();

    assert.deepEqual(editor.suggestions(), ['keyword research']);
});

test('keeps the suggestions shown when calculating again fails', async () => {
    const editor = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    editor.generateButton().props.onClick();
    await flush();
    requests[0].resolve(['seo tools']);
    await flush();

    editor.generateButton().props.onClick();
    await flush();
    requests[1].reject(new Error('Service unavailable'));
    await flush();

    assert.deepEqual(editor.suggestions(), ['seo tools']);
    assert.equal(flashMessages.length, 1);
});

test('drops the answer when the guest frame shows another page by the time it arrives', async () => {
    const editor = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    editor.generateButton().props.onClick();
    await flush();

    currentDocument = {...page('en'), contextPath: contextPath('en').replace(pageId, 'another-page'), identifier: 'another-page'};
    requests[0].resolve(['keywords of another page']);
    await flush();

    assert.deepEqual(editor.suggestions(), []);
    assert.equal(editor.generateButton().props.disabled, false);
    assert.equal(flashMessages.length, 0);
});

test('does not retry for another page than the one the request started on', async () => {
    const editor = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    editor.generateButton().props.onClick();
    await flush();

    currentDocument = {...page('en'), contextPath: contextPath('en').replace(pageId, 'another-page'), identifier: 'another-page'};
    requests[0].resolve([]);
    await flush();

    assert.equal(requests.length, 1);
    assert.equal(editor.generateButton().props.disabled, false);
});

test('does not send content read while the guest frame switched to another page', async () => {
    const props = editorProps({node: page('en'), activeLanguage: 'en'});
    props.contentService.processObjectWithClientEval = async () => {
        currentDocument = {...page('en'), contextPath: contextPath('en').replace(pageId, 'another-page'), identifier: 'another-page'};
        return {content: '<p>Another page</p>'};
    };
    const editor = mount(Editor, props);
    editor.generateButton().props.onClick();
    await flush();

    assert.equal(requests.length, 0);
    assert.equal(editor.generateButton().props.disabled, false);
});

test('keeps showing the suggestions of the page while the page in the selected dimension loads', async () => {
    currentDocument = page('de');
    const german = mount(Editor, editorProps({node: page('de'), activeLanguage: 'de'}));
    german.generateButton().props.onClick();
    await flush();
    requests[0].resolve(['suchmaschinenoptimierung']);
    await flush();
    german.unmount();

    // English picked in the dimension switcher, the German page is still shown
    const stale = mount(Editor, editorProps({node: page('de'), activeLanguage: 'en'}));

    assert.deepEqual(stale.suggestions(), ['suchmaschinenoptimierung']);
    assert.equal(stale.generateButton().props.disabled, true);
});

test('does not calculate while the page in another dimension than language is still loading', async () => {
    const swissPage = {...page('de'), contextPath: JSON.stringify({contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'de', country: 'ch'}, aggregateId: pageId})};
    currentDocument = swissPage;
    const editor = mount(Editor, {...editorProps({node: swissPage, activeLanguage: 'de'}), activeContentDimensions: {language: ['de'], country: ['at']}});

    assert.equal(editor.generateButton().props.disabled, true);
    editor.generateButton().props.onClick();
    await flush();
    assert.equal(requests.length, 0);
});

test('does not show the suggestions of the page in another workspace', async () => {
    const editor = mount(Editor, editorProps({node: page('en'), activeLanguage: 'en'}));
    editor.generateButton().props.onClick();
    await flush();
    requests[0].resolve(['seo tools']);
    await flush();
    editor.unmount();

    const otherWorkspacePage = {...page('en'), contextPath: contextPath('en').replace('user-editor', 'user-other')};
    currentDocument = otherWorkspacePage;
    const other = mount(Editor, editorProps({node: otherWorkspacePage, activeLanguage: 'en'}));

    assert.deepEqual(other.suggestions(), []);
});
