import React, {PureComponent} from 'react';
import {connect} from "react-redux";
import PropTypes from "prop-types";
import {selectors} from "@neos-project/neos-ui-redux-store";
import {neos} from "@neos-project/neos-ui-decorators";
import {I18nRegistry} from "@neos-project/neos-ts-interfaces";
import {SidekickFrontendConfiguration} from "../../interfaces";
import {ContentTreeService} from "../../Service/ContentTreeService";
import {takeEmbedTokenForFrameLoad} from "../../Service/embedToken";
import {createFrameLoadWatch, FrameLoadPhase} from "../../Service/frameLoadWatch";
import {activeContentLanguage} from "../../Service/contentDimensions";
import FramePlaceholder from "./FramePlaceholder";

// Slightly longer than the placeholder's CSS fade, so it is unmounted only once invisible.
const PLACEHOLDER_FADE_OUT_MS = 300;

interface SidekickIFrameProps {
    configuration: SidekickFrontendConfiguration;
    contentTreeService: ContentTreeService;
    i18nRegistry: I18nRegistry;
    activeContentDimensions: any;
    interfaceLanguage: any;
    className: string;
}

interface SidekickIFrameState {
    // Null while the embed token for this attempt is still on its way.
    src: string | null;
    // Counts the retries; as the iframe's key it makes every retry a new frame.
    attempt: number;
    loadPhase: FrameLoadPhase;
    placeholderMounted: boolean;
}
/**
 * This component is expected to exist only once.
 */
@neos((globalRegistry: any) => ({
    configuration: globalRegistry.get('NEOSidekick.AiAssistant').get('configuration'),
    contentTreeService: globalRegistry.get('NEOSidekick.AiAssistant').get('contentTreeService'),
    i18nRegistry: globalRegistry.get('i18n'),
}))
@connect(state => ({
    activeContentDimensions: selectors.CR.ContentDimensions.active(state),
    interfaceLanguage: state.user?.preferences?.interfaceLanguage,
}), {})
export default class SidekickIFrame extends PureComponent<SidekickIFrameProps, SidekickIFrameState> {
    static propTypes = {
        configuration: PropTypes.object.isRequired,
        contentTreeService: PropTypes.object.isRequired,
        i18nRegistry: PropTypes.object.isRequired,
        activeContentDimensions: PropTypes.object.isRequired,
        interfaceLanguage: PropTypes.string.isRequired,
        // API:
        className: PropTypes.string,
    };

    state: SidekickIFrameState = {
        src: null,
        attempt: 0,
        loadPhase: 'loading',
        placeholderMounted: true,
    };

    private unmounted = false;

    private placeholderFadeOutHandle: number | null = null;

    private loadWatch = createFrameLoadWatch({
        onPhaseChange: (loadPhase) => this.handleLoadPhaseChange(loadPhase),
    });

    componentDidMount() {
        this.loadWatch.start();
        this.prepareFrame(this.state.attempt);
    }

    componentWillUnmount() {
        this.unmounted = true;
        this.loadWatch.stop();
        this.clearPlaceholderFadeOut();
    }

    // Get an embed token before the iframe loads, so the initial bootstrap can release the
    // authBindingToken in one round trip. The first attempt takes the token prefetched at
    // plugin boot, a retry fetches a new one. Neither rejects and the fetch is
    // timeout-bounded (6 s), so the frame is delayed at most that long and NEVER blocked on
    // a failure: settling with null just builds the src without the param, and the assistant
    // then obtains a token on demand through the postMessage channel. This bodyless fetch
    // never pushes the signing key; only the handshake replies do.
    //
    // The src is built once per attempt: a changed src would reload the chat - and drop the
    // open conversation - every time the editor switches the language. The assistant reads
    // the live dimensions from the page context messages instead. The token frozen into the
    // src is single-use by design - it must never be treated as fresh after the first load.
    private prepareFrame(attempt: number) {
        takeEmbedTokenForFrameLoad().then((embedToken) => {
            if (!this.unmounted && this.state.attempt === attempt) {
                this.setState({src: this.getUri(embedToken).toString()});
            }
        });
    }

    private handleLoadPhaseChange(loadPhase: FrameLoadPhase) {
        if (this.unmounted) {
            return;
        }

        this.clearPlaceholderFadeOut();

        if (loadPhase !== 'loaded') {
            this.setState({loadPhase, placeholderMounted: true});
            return;
        }

        // The placeholder fades out over the frame first and leaves the DOM afterwards.
        this.setState({loadPhase});
        this.placeholderFadeOutHandle = window.setTimeout(() => {
            this.placeholderFadeOutHandle = null;
            this.setState({placeholderMounted: false});
        }, PLACEHOLDER_FADE_OUT_MS);
    }

    private clearPlaceholderFadeOut() {
        if (this.placeholderFadeOutHandle !== null) {
            window.clearTimeout(this.placeholderFadeOutHandle);
            this.placeholderFadeOutHandle = null;
        }
    }

    private handleFrameLoad = (event: React.SyntheticEvent<HTMLIFrameElement>) => {
        event.currentTarget.dataset.loaded = "true";
        this.loadWatch.markLoaded();
    };

    // A new frame with a new token: the one in the failed attempt's src may already be spent.
    private handleRetry = () => {
        const attempt = this.state.attempt + 1;
        this.setState({src: null, attempt}, () => {
            this.loadWatch.start();
            this.prepareFrame(attempt);
        });
    };

    getUri(embedToken: string | null) {
        const {configuration, contentTreeService, activeContentDimensions, interfaceLanguage} = this.props;
        const iframeSrc = new URL(`${configuration.apiDomain}/agentic-chat/`);
        iframeSrc.searchParams.append('contentLanguage', activeContentLanguage(activeContentDimensions, configuration));
        iframeSrc.searchParams.append('languageDimensionName', configuration.languageDimensionName || 'language');
        iframeSrc.searchParams.append('interfaceLanguage', interfaceLanguage);
        iframeSrc.searchParams.append('userId', configuration.userId);
        iframeSrc.searchParams.append('sessionsIsSameSite', configuration.sessionsIsSameSite ? 'true' : 'false');
        iframeSrc.searchParams.append('plattform', 'neos');
        iframeSrc.searchParams.append('domain', configuration.domain);
        iframeSrc.searchParams.append('siteName', configuration.siteName)
        // The website whose settings the assistant uses: the site the editor works on when the
        // frame loads (each content tree answer names the current one), and the site that owns
        // the address the backend is served on, empty when the plugin cannot tell.
        iframeSrc.searchParams.append('siteNodeName', contentTreeService.getSiteNodeName());
        iframeSrc.searchParams.append('addressSite', configuration.addressSite ?? '');
        // The Neos backend page's real browser origin. `domain` above is the *site's* public base
        // URI, which may differ from where the backend is served; the assistant needs the actual
        // parent origin to target postMessage back at this window.
        iframeSrc.searchParams.append('parentOrigin', window.location.origin);
        // Purely for server-side rollout segmentation. Omitted when the version is unresolvable
        // (dev checkouts), which the receiving side tolerates.
        if (configuration?.pluginVersion) {
            iframeSrc.searchParams.append('pluginVersion', configuration.pluginVersion);
        }
        // Neos 9 addresses nodes by JSON node addresses, Neos 8 (no parameter) by context paths.
        iframeSrc.searchParams.append('nodeAddressing', 'nodeAddress');
        if (configuration?.referrer) {
            iframeSrc.searchParams.append('referral', configuration?.referrer);
        }
        if (configuration?.apiKey) {
            iframeSrc.searchParams.append('apikey', configuration?.apiKey);
        }
        if (embedToken) {
            iframeSrc.searchParams.append('embedToken', embedToken);
        }
        return iframeSrc;
    }

    render() {
        const {className, i18nRegistry} = this.props;
        const {src, attempt, loadPhase, placeholderMounted} = this.state;

        // The container carries the incoming className, so the sidebar's open/hidden rules
        // apply to frame and placeholder alike. The placeholder lies above the frame from
        // the first render - also while the src cannot be built yet - until the frame has
        // loaded, so the editor sees one loading state instead of an empty panel.
        return (
            <div className={`${className} neosidekick__frame`}>
                {src !== null && (
                    <iframe
                        key={attempt}
                        id="neosidekickAssistant"
                        className="neosidekick__frame-document"
                        src={src}
                        allow="clipboard-write"
                        onLoad={this.handleFrameLoad}
                    />
                )}
                {placeholderMounted && (
                    <FramePlaceholder
                        state={loadPhase === 'loaded' ? 'leaving' : loadPhase}
                        labels={{
                            loading: i18nRegistry.translate('NEOSidekick.AiAssistant:Main:assistantFrame.loading', 'The assistant is loading…'),
                            slow: i18nRegistry.translate('NEOSidekick.AiAssistant:Main:assistantFrame.slow', 'This is taking longer than usual…'),
                            failed: i18nRegistry.translate('NEOSidekick.AiAssistant:Main:assistantFrame.failed', 'The assistant could not be loaded.'),
                            retry: i18nRegistry.translate('NEOSidekick.AiAssistant:Main:assistantFrame.retry', 'Try again'),
                        }}
                        onRetry={this.handleRetry}
                    />
                )}
            </div>
        );
    }
}
