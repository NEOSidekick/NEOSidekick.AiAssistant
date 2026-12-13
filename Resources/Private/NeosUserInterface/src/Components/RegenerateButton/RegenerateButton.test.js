import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {afterEach, beforeEach, test, vi} from 'vitest';
import {loadModule} from '../../../testing/neosUiHost.js';

const nodeTypes = {
    'Neos.Demo:Content.Tldr': {properties: {
        text: {ui: {inlineEditable: true}, options: {sidekick: {module: 'custom_prompt'}}},
        teaser: {ui: {inlineEditable: true}},
        metaDescription: {options: {sidekick: {module: 'meta_description'}}},
    }},
    'Neos.Demo:Content.Text': {properties: {text: {ui: {inlineEditable: true}}}},
};

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
});

/**
 * Mounts the button like React and react-redux do: the instance stays, the store passes new props
 * on every change. `state` holds the parts of the Neos UI store the button may read.
 */
function mount(initialState) {
    let mapStateToProps = () => ({});
    let state = initialState;
    const {default: RegenerateButton} = loadModule(readFileSync(new URL('./RegenerateButton.tsx', import.meta.url), 'utf8'), {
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
        'react-redux': {connect: mapState => component => {
            mapStateToProps = mapState;
            return component;
        }},
        'prop-types': {__esModule: true, default: {object: {}, func: {}, string: {}}},
        '@neos-project/react-ui-components': {Button: 'Button', Icon: 'Icon'},
        '@neos-project/neos-ui-decorators': {neos: () => component => component},
        '@neos-project/neos-ui-redux-store': {
            actions: {UI: {FlashMessages: {add: () => undefined}}},
            selectors: {
                CR: {Nodes: {focusedNodeTypeSelector: s => s.focusedNodeType}},
                UI: {ContentCanvas: {currentlyEditedPropertyName: s => s.currentlyEditedPropertyName}},
            },
        },
    }, 'tsx');

    const nodeTypesRegistry = {get: name => nodeTypes[name]};
    const props = () => ({
        ...mapStateToProps(state),
        nodeTypesRegistry,
        i18nRegistry: {translate: id => id},
        contentService: {getCurrentlyFocusedNodePathAndProperty: () => ({
            nodeType: state.focusedNodeType ? nodeTypesRegistry.get(state.focusedNodeType) : null,
            property: state.currentlyEditedPropertyName,
        })},
    });
    const button = new RegenerateButton(props());
    button.componentDidMount?.();

    return {
        render: () => button.render(),
        dispatch: nextState => {
            state = nextState;
            button.props = props();
        },
    };
}

const isShown = rendered => Boolean(rendered) && rendered.type === 'Button';

test('shows the button while an inline editable property with a module is edited', () => {
    const button = mount({focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: 'text'});
    vi.runAllTimers();
    assert.equal(isShown(button.render()), true);
});

// Neos 8.4 mounts the rich text toolbar (SecondaryToolbar) as soon as a content node is focused,
// for example after creating it in the content tree. The editor clicks into its text later.
test('shows the button when the editor starts editing the property after the toolbar mounted', () => {
    const button = mount({focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: ''});
    vi.advanceTimersByTime(5000);
    assert.equal(isShown(button.render()), false);

    button.dispatch({focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: 'text'});
    vi.advanceTimersByTime(5000);
    assert.equal(isShown(button.render()), true);
});

// The toolbar stays mounted when the editor moves from one text to another.
test('follows the edited property when the editor moves to another node', () => {
    const button = mount({focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: 'text'});
    vi.runAllTimers();
    assert.equal(isShown(button.render()), true);

    button.dispatch({focusedNodeType: 'Neos.Demo:Content.Text', currentlyEditedPropertyName: 'text'});
    vi.runAllTimers();
    assert.equal(isShown(button.render()), false);
});

test('hides the button for a property without a module or without inline editing', () => {
    for (const state of [
        {focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: 'teaser'},
        {focusedNodeType: 'Neos.Demo:Content.Tldr', currentlyEditedPropertyName: 'metaDescription'},
        {focusedNodeType: null, currentlyEditedPropertyName: 'text'},
    ]) {
        const button = mount(state);
        vi.runAllTimers();
        assert.equal(isShown(button.render()), false, JSON.stringify(state));
    }
});
