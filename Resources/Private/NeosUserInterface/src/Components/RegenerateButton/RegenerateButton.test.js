import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'vitest';
import {loadModule} from '../../../testing/neosUiHost.js';

const nodeTypes = {
    'Neos.Demo:Content.Conclusion': {properties: {
        text: {ui: {inlineEditable: true}, options: {sidekick: {module: 'page_conclusion_writer'}}},
        teaser: {ui: {inlineEditable: true}},
        metaDescription: {options: {sidekick: {module: 'meta_description'}}},
    }},
    'Neos.Demo:Content.Text': {properties: {text: {ui: {inlineEditable: true}}}},
};

function setup() {
    let mapStateToProps;
    const {default: RegenerateButton} = loadModule(readFileSync(new URL('./RegenerateButton.tsx', import.meta.url), 'utf8'), {
        'react': {
            __esModule: true,
            default: {createElement: (type, props, ...children) => ({type, props, children})},
            PureComponent: class {
                constructor(props) {
                    this.props = props;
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
                CR: {Nodes: {focusedNodeTypeSelector: state => state.focusedNodeType}},
                UI: {ContentCanvas: {currentlyEditedPropertyName: state => state.currentlyEditedPropertyName}},
            },
        },
    }, 'tsx');

    return state => new RegenerateButton({
        ...mapStateToProps(state),
        nodeTypesRegistry: {get: name => nodeTypes[name]},
        i18nRegistry: {translate: id => id},
        contentService: {},
    }).render();
}

test('shows the button while an inline editable property with a module is edited', () => {
    const render = setup();
    const button = render({focusedNodeType: 'Neos.Demo:Content.Conclusion', currentlyEditedPropertyName: 'text'});
    assert.equal(button.type, 'Button');
});

// The Neos 9 toolbar mounts the button once, before any node is focused.
test('follows the edited property after it was rendered without one', () => {
    const render = setup();
    assert.equal(render({focusedNodeType: 'Neos.Demo:Document.Page', currentlyEditedPropertyName: ''}), null);
    assert.equal(render({focusedNodeType: 'Neos.Demo:Content.Conclusion', currentlyEditedPropertyName: 'text'}).type, 'Button');
    assert.equal(render({focusedNodeType: 'Neos.Demo:Content.Text', currentlyEditedPropertyName: 'text'}), null);
});

test('hides the button for a property without a module or without inline editing', () => {
    const render = setup();
    assert.equal(render({focusedNodeType: 'Neos.Demo:Content.Conclusion', currentlyEditedPropertyName: 'teaser'}), null);
    assert.equal(render({focusedNodeType: 'Neos.Demo:Content.Conclusion', currentlyEditedPropertyName: 'metaDescription'}), null);
    assert.equal(render({focusedNodeType: null, currentlyEditedPropertyName: 'text'}), null);
});
