import manifest, {SynchronousMetaRegistry, SynchronousRegistry} from "@neos-project/neos-ui-extensibility";
import {fetchWithErrorHandling} from "@neos-project/neos-ui-backend-connector";

import {SidekickFrontendConfiguration} from "./interfaces";
import {createSilentAuthorizationService, createSilentAuthorizeHandler} from './Service/silentAuthorization';
import {createEmbedTokenRequestHandler, fetchEmbedToken, prefetchEmbedToken} from './Service/embedToken';
import {createApiService} from './Service/ApiService';
import {createContentService} from './Service/ContentService';
import {createContentCanvasService} from "./Service/ContentCanvasService";
import {createIFrameApiService} from "./Service/IFrameApiService";
import {ContentTreeService} from "./Service/ContentTreeService";
import {translateContentDimensionLabels} from "./Service/contentDimensions";
import {reducer} from './actions';

import initializeEditor from './manifest.editors';
import initializeChatSidebar from './manifest.chatSidebar';
import initializeWatchPageContent from './manifest.watchPageContent';
import initializeRichToolbarIcon from './manifest.richToolbarIcon';
import {createPreloadContentTreeSaga} from './Sagas/PreloadContentTree';

import "./manifest.chatSidebar.css";

interface IframeIncomingMessage {
    origin: string;
    source: {postMessage: (message: object, targetOrigin: string) => void} | null;
    data?: {
        eventName?: unknown;
        type?: unknown;
        requestId?: unknown;
        data?: {
            state?: unknown;
        };
    };
}

// Coalesces duplicate triggers for the same state (e.g. React StrictMode double-invoking the iframe
// effect in dev, or the iframe re-asking) onto one in-flight do-authorize, while still answering
// every trigger.
const silentAuthorizationService = createSilentAuthorizationService({fetcher: fetchWithErrorHandling});

// Opens the connection to the assistant's host while the Neos UI is still booting. A hint
// only: browsers that partition connections per frame (Chrome) may not reuse it for the
// frame's own request, and nothing depends on it.
const preconnectTo = (origin: string): void => {
    const link = document.createElement('link');
    link.rel = 'preconnect';
    link.href = origin;
    document.head.appendChild(link);
};

manifest("NEOSidekick.AiAssistant", {}, (globalRegistry: SynchronousMetaRegistry<any>, {store, frontendConfiguration, configuration: neosUiConfiguration}) => {
    const configuration = frontendConfiguration['NEOSidekick.AiAssistant'] as SidekickFrontendConfiguration;
    initializeEditor(globalRegistry, configuration?.enabled);

    if (!configuration?.enabled) {
        return;
    }

    if (!configuration.hasOwnProperty('defaultLanguage') || !configuration['defaultLanguage']) {
        console.error('Could not initialize AiAssistant: defaultLanguage is not configured correctly, see README.')
        return;
    }

    // The assistant frame needs an embed token before it can load, and the Neos UI takes a
    // while from here until it renders the frame: ask for the token now, not on mount.
    prefetchEmbedToken();

    globalRegistry.get('reducers').set('NEOSidekick.AiAssistant', { reducer });

    // initialize services
    globalRegistry.set('NEOSidekick.AiAssistant', new SynchronousRegistry(""));
    const neosidekickRegistry = globalRegistry.get('NEOSidekick.AiAssistant');
    neosidekickRegistry.set('configuration', configuration);
    const externalService = createApiService(configuration);
    neosidekickRegistry.set('externalService', externalService);
    const contentService = createContentService(globalRegistry, store);
    neosidekickRegistry.set('contentService', contentService);
    const assistantFrameOrigin = new URL(configuration.apiDomain).origin;
    preconnectTo(assistantFrameOrigin);
    const iFrameApiService = createIFrameApiService(assistantFrameOrigin);
    neosidekickRegistry.set('iFrameApiService', iFrameApiService);
    const contentCanvasService = createContentCanvasService(globalRegistry, store, iFrameApiService, neosUiConfiguration?.nodeTree);
    neosidekickRegistry.set('contentCanvasService', contentCanvasService);
    const nodeTypesRegistry = globalRegistry.get('@neos-project/neos-ui-contentrepository');
    const contentTreeService = new ContentTreeService(store, nodeTypesRegistry);
    neosidekickRegistry.set('contentTreeService', contentTreeService);

    // A duplicate trigger must never be dropped silently: the service shares the in-flight attempt
    // for a given state, so no second do-authorize is fired against an already-consumed state, but
    // every trigger is answered once that attempt settles. Without an answer the iframe's poller
    // would wait out its full budget.
    const handleSilentAuthorize = createSilentAuthorizeHandler({
        authorize: (state: string) => silentAuthorizationService.authorize(state),
        notifyResult: iFrameApiService.notifySilentAuthorizationResult,
    });

    // On-demand embed-token issuance for the assistant's re-bootstrap. Registered once at
    // plugin boot inside the single listenToMessages listener (idempotent across iframe
    // re-renders), which already verifies event.source === the assistant iframe's
    // contentWindow AND event.origin === assistantFrameOrigin before dispatching here;
    // the handler replies via event.source.postMessage with event.origin as the explicit
    // target origin.
    const handleEmbedTokenRequest = createEmbedTokenRequestHandler({
        fetchToken: (options) => fetchEmbedToken(options),
    });

    iFrameApiService.listenToMessages((message: IframeIncomingMessage) => {
        if (handleEmbedTokenRequest(message)) {
            return;
        }

        const eventName = message.data?.eventName;

        if (eventName === 'get-content-tree') {
            const contentTree = contentTreeService.getDocumentContentTree();
            // The active dimensions are only the assistant's fallback for when no tree could be
            // built: while Neos switches the language they already name the new one, so the
            // assistant prefers the dimensions of the tree's own documentContextPath.
            const contentDimensions = store.getState()?.cr?.contentDimensions;
            const i18nRegistry = globalRegistry.get('i18n');
            iFrameApiService.respondWithContentTree(
                contentTree,
                contentTreeService.getSiteNodeName(),
                translateContentDimensionLabels(contentDimensions?.byName, (label: string) => i18nRegistry.translate(label)),
                contentDimensions?.active ?? null
            );
            return;
        }

        handleSilentAuthorize(message);
    });

    const sagasRegistry = globalRegistry.get('sagas');
    sagasRegistry.set('NEOSidekick.AiAssistant/preloadContentTree', {
        saga: createPreloadContentTreeSaga(contentTreeService)
    });

    // Expose to window for browser console testing
    (window as any).__neosidekick_contentTreeService = contentTreeService;

    initializeChatSidebar(globalRegistry, configuration);
    initializeWatchPageContent(globalRegistry, store, iFrameApiService, contentService);
    initializeRichToolbarIcon(globalRegistry);
});
