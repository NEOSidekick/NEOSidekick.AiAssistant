import React, {Component} from 'react';
import {connect} from 'react-redux';
import PropTypes from 'prop-types';
import {neos} from '@neos-project/neos-ui-decorators';
import {Button, Icon} from '@neos-project/react-ui-components';
import {actions, selectors} from '@neos-project/neos-ui-redux-store';
import {TextField} from '@neos-project/neos-ui-editors';

import {activeContentLanguage, nodeContentLanguage} from "../Service/contentDimensions";
import "./index.css";

export interface FocusKeywordEditorState {
    suggestionsState: 'none' | 'is-loading' | 'loaded',
    suggestions: string[]
}

// The inspector keys editors by node context path and property, and renders only the open tab and
// groups, so it replaces this editor while a request may still be running (tab switch, or the
// guest frame finishing a dimension switch). Requests and their results therefore live here, per
// page, property and language, and not in the state of one editor instance.
const suggestionsByKey = new Map<string, FocusKeywordEditorState>();
const listeners = new Set<() => void>();

function setSuggestions(key: string, state: FocusKeywordEditorState): void {
    suggestionsByKey.set(key, state);
    listeners.forEach(listener => listener());
}

@neos(globalRegistry => ({
    i18nRegistry: globalRegistry.get('i18n'),
    externalService: globalRegistry.get('NEOSidekick.AiAssistant').get('externalService'),
    contentService: globalRegistry.get('NEOSidekick.AiAssistant').get('contentService'),
    frontendConfiguration: globalRegistry.get('NEOSidekick.AiAssistant').get('configuration')
}))
@connect(state => {
    const node = selectors.CR.Nodes.focusedSelector(state);
    return {
        activeContentDimensions: selectors.CR.ContentDimensions.active(state),
        node: node,
        parentNode: selectors.CR.Nodes.nodeByContextPath(state)(node.parent),
    };
}, {
    addFlashMessage: actions.UI.FlashMessages.add
})
export default class FocusKeywordEditor extends Component<any> {
    static propTypes = {
        // matches TextField
        className: PropTypes.string,
        value: PropTypes.oneOfType([PropTypes.string, PropTypes.number]),
        commit: PropTypes.func.isRequired,
        options: PropTypes.object,
        onKeyPress: PropTypes.func,
        onEnterKey: PropTypes.func,
        id: PropTypes.string,

        activeContentDimensions: PropTypes.object.isRequired,
        node: PropTypes.object,
        parentNode: PropTypes.object,

        i18nRegistry: PropTypes.object.isRequired,
        externalService: PropTypes.object.isRequired,
        contentService: PropTypes.object.isRequired,
        addFlashMessage: PropTypes.func.isRequired,
        frontendConfiguration: PropTypes.object
    };

    private readonly rerender = () => this.forceUpdate();

    componentDidMount() {
        listeners.add(this.rerender);
    }

    componentWillUnmount() {
        listeners.delete(this.rerender);
    }

    private suggestionsKey(): string {
        const {node, identifier, id} = this.props;
        return JSON.stringify([node?.identifier, identifier ?? id, this.getLanguage()]);
    }

    private suggestions(): FocusKeywordEditorState {
        return suggestionsByKey.get(this.suggestionsKey()) ?? {suggestionsState: 'none', suggestions: []};
    }

    /**
     * Right after a dimension switch the Neos UI already reports the new dimension as active, while
     * the inspector and the guest frame still show the page in the previous one until it loaded.
     */
    private showsPageOfActiveDimension(): boolean {
        const {node, frontendConfiguration} = this.props;
        const language = nodeContentLanguage(node?.contextPath, frontendConfiguration);
        return language === null || language === this.getLanguage();
    }

    renderIcon(loading: boolean) {
        if (loading) {
            return <Icon icon="spinner" fixedWidth padded="right" spin={true} />
        } else {
            return <Icon icon="magic" fixedWidth padded="right" />
        }
    }

    private getLanguage(): string {
        const {activeContentDimensions, frontendConfiguration} = this.props;
        return activeContentLanguage(activeContentDimensions, frontendConfiguration);
    }

    private async fetchSuggestions(retries = 3): Promise<void> {
        if (!this.showsPageOfActiveDimension() || this.suggestions().suggestionsState !== 'none') {
            return;
        }
        // Read everything now: the inspector may replace this editor before the request returns.
        const {externalService, contentService, addFlashMessage, i18nRegistry, node, parentNode, options} = this.props;
        const module = options.module;
        const sidekickArguments = options.arguments ?? {};
        const language = this.getLanguage();
        const key = this.suggestionsKey();
        setSuggestions(key, {suggestionsState: 'is-loading', suggestions: []});
        try {
            let generatedValue;
            for (let attempt = 0; attempt <= retries; attempt++) {
                // Process SidekickClientEval und ClientEval
                let userInput = await contentService.processObjectWithClientEval(sidekickArguments, node, parentNode);
                // Map to external format
                // @ts-ignore
                userInput = Object.keys(userInput).map((identifier: string) => ({'identifier': identifier, 'value': userInput[identifier]}));
                generatedValue = await externalService.generate(module, language, userInput);
                if (Array.isArray(generatedValue) && generatedValue.length > 0) {
                    break;
                }
            }

            if (!Array.isArray(generatedValue) || generatedValue.length === 0) {
                throw new Error(i18nRegistry.translate('NEOSidekick.AiAssistant:Editors.FocusKeywordEditor:suggestionsFailed', 'Could not calculate focus keyword suggestions for the page.'));
            }

            setSuggestions(key, {
                suggestionsState: 'loaded',
                suggestions: generatedValue
            });
        } catch (e) {
            setSuggestions(key, {
                suggestionsState: 'none',
                suggestions: []
            });
            addFlashMessage(e?.code ?? e?.message, e?.code ? i18nRegistry.translate('NEOSidekick.AiAssistant:Error:' + e.code, e.message, {0: e.externalMessage}) : e.message, e?.severity ?? 'error')
        }
    }

    render () {
        const {value, commit, i18nRegistry} = this.props;
        const {suggestionsState, suggestions} = this.suggestions();
        const ahrefsLink = `https://app.ahrefs.com/keywords-explorer/google/${this.getLanguage().replace('en', 'uk')}/overview?keyword=${value}`
        const googleLink = `https://ads.google.com/aw/keywordplanner/plan/keywords/historical`;

        return (
            <div style={{display: 'flex', flexDirection: 'column'}}>
                <div>
                    <TextField {...this.props}/>
                </div>
                {(suggestionsState === 'none' || suggestionsState === 'is-loading') &&
                    <div style={{marginTop: '5px'}}>
                        <Button
                            className="neosidekick__editor__generate-button"
                            size="regular"
                            icon={suggestionsState === 'is-loading' ? 'hourglass' : 'magic'}
                            style="neutral"
                            hoverStyle="clean"
                            disabled={suggestionsState === 'is-loading' || !this.showsPageOfActiveDimension()}
                            onClick={() => this.fetchSuggestions()}
                        >
                            {i18nRegistry.translate('NEOSidekick.AiAssistant:Main:calculateWithSidekick', 'Calculate with Sidekick')}&nbsp;
                            {this.renderIcon(suggestionsState === 'is-loading')}
                        </Button>
                    </div>
                }
                {suggestionsState === 'loaded' &&
                    <div style={{padding: '1rem', background: 'gray'}}>
                        {i18nRegistry.translate('NEOSidekick.AiAssistant:Editors.FocusKeywordEditor:suggestionsIntro', `Our page content analysis points one of the following phrases as focus keyword. If this does not fit at all, customising the text for SEO could be helpful.`)}
                        {suggestions.map((suggestion) => (
                            <Button
                                key={suggestion}
                                className="neosidekick__editor__suggestion-button"
                                size="small"
                                style="lighter"
                                hoverStyle="brand"
                                onClick={() => commit(suggestion)}>
                                {suggestion}
                            </Button>
                        ))}
                    </div>
                }
                {(suggestionsState === 'loaded' || value) &&
                    <p style={{marginBottom: '16px'}}>
                        {i18nRegistry.translate('NEOSidekick.AiAssistant:Editors.FocusKeywordEditor:checkSearchVolume', `Check search volume:`)}
                        &nbsp;
                        <a href={ahrefsLink} target="_blank"
                           style={{textDecoration: 'underline', color: 'white'}}>Ahrefs</a>
                        &nbsp;|&nbsp;
                        <a href={googleLink} target="_blank"
                           style={{textDecoration: 'underline', color: 'white'}}>Google</a>
                    </p>
                }
            </div>
        )
    }
}
