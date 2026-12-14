import React, {PureComponent} from 'react';
import {connect} from 'react-redux'
import PropTypes from 'prop-types';
import {Button, Icon} from '@neos-project/react-ui-components';
import {neos} from '@neos-project/neos-ui-decorators';
import {actions, selectors} from '@neos-project/neos-ui-redux-store';
import {ContentService} from "../../Service/ContentService";
import {I18nRegistry, NodeTypesRegistry} from "@neos-project/neos-ts-interfaces";

interface RegenerateButtonProps {
    contentService: ContentService;
    i18nRegistry: I18nRegistry;
    nodeTypesRegistry: NodeTypesRegistry;
    focusedNodeTypeName: string | null;
    currentlyEditedPropertyName: string;
    addFlashMessage: (code: string, message: string, severity: string) => void;
}

@neos(globalRegistry => ({
    contentService: globalRegistry.get('NEOSidekick.AiAssistant').get('contentService'),
    i18nRegistry: globalRegistry.get('i18n'),
    nodeTypesRegistry: globalRegistry.get('@neos-project/neos-ui-contentrepository'),
}))
// Neos mounts the rich text toolbar as soon as a content node is focused, often before a property
// is edited, and keeps it mounted while the editor moves between texts. So whether the button
// shows has to follow the store.
@connect((state: any) => ({
    focusedNodeTypeName: selectors.CR.Nodes.focusedNodeTypeSelector(state),
    currentlyEditedPropertyName: selectors.UI.ContentCanvas.currentlyEditedPropertyName(state),
}), {
    addFlashMessage: actions.UI.FlashMessages.add
})
export default class RegenerateButton extends PureComponent<RegenerateButtonProps> {
    static propTypes = {
        contentService: PropTypes.object.isRequired,
        i18nRegistry: PropTypes.object.isRequired,
        nodeTypesRegistry: PropTypes.object.isRequired,
        focusedNodeTypeName: PropTypes.string,
        currentlyEditedPropertyName: PropTypes.string,
        addFlashMessage: PropTypes.func.isRequired,
    };

    state = {
        enabled: true
    }

    onClick = async () => {
        const {
            addFlashMessage,
            i18nRegistry,
            contentService
        } = this.props;
        try {
            // Disable button
            this.setState({enabled: false})
            const {node, nodeType, parentNode, property} = contentService.getCurrentlyFocusedNodePathAndProperty()
            await contentService.evaluateNodeTypeConfigurationAndStartGeneration(node, property, nodeType, parentNode)
        } catch (e) {
            addFlashMessage(e?.code ?? e?.message, e?.code ? i18nRegistry.translate('NEOSidekick.AiAssistant:Error:' + e.code, e.message, {0: e.externalMessage}) : e.message, e?.severity ?? 'error')
        } finally {
            // Re-enable button after 2500ms
            setTimeout(() => {
                this.setState({enabled: true})
            }, 2500)
        }
    }

    render() {
        const {
            i18nRegistry,
            nodeTypesRegistry,
            focusedNodeTypeName,
            currentlyEditedPropertyName
        } = this.props;

        const nodeType = focusedNodeTypeName ? nodeTypesRegistry.get(focusedNodeTypeName) : null;
        const propertyConfiguration = currentlyEditedPropertyName ? nodeType?.properties?.[currentlyEditedPropertyName] : null;
        if (propertyConfiguration?.ui?.inlineEditable !== true || propertyConfiguration?.options?.sidekick?.module === undefined) {
            return null;
        }

        return (<Button disabled={!this.state.enabled} style="transparent" hoverStyle="brand" onClick={this.onClick} isActive={Boolean(this.props.isActive)} title={i18nRegistry.translate('NEOSidekick.AiAssistant:Main:generate')}>
            <Icon icon="magic" fixedWidth padded="right" />
            {i18nRegistry.translate('NEOSidekick.AiAssistant:Main:generate')}
        </Button>);
    }
}
