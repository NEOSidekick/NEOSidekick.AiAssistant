// @ts-ignore
import {actionTypes, selectors} from "@neos-project/neos-ui-redux-store";
// @ts-ignore
import {takeLatest} from 'redux-saga/effects';
import {ContentService} from "./Service/ContentService";
import {IFrameApiService} from "./Service/IFrameApiService";
import {createWatchNodeCreatedSaga} from "./Sagas/NodeCreated";
import {createWatchNodeRemovedSaga} from "./Sagas/NodeRemoved";
import {Store} from "@neos-project/neos-ui";
import { debounce } from 'lodash';

function delay(timeInMilliseconds: number): Promise<void> {
    return new Promise(resolve => setTimeout(resolve, timeInMilliseconds));
}

function resolveCurrentWorkspace(state: any): string {
    const workspaceCandidates = [
        state?.cr?.workspaces?.currentWorkspaceName,
        state?.cr?.workspaces?.personalWorkspace?.name,
        state?.cr?.workspaces?.personalWorkspaceName,
    ];

    for (const workspaceCandidate of workspaceCandidates) {
        if (typeof workspaceCandidate === 'string' && workspaceCandidate.trim() !== '') {
            return workspaceCandidate.trim();
        }
    }

    return 'live';
}

export default (globalRegistry: object, store: Store, iFrameApiService: IFrameApiService, contentService: ContentService) => {
    let requiredChangedEvent = false;
    let updateWebContextDebounce = debounce((requiredChangedEvent, data) => iFrameApiService.updateWebContext(requiredChangedEvent, data), 500);

    const watchDocumentNodeChange = function * () {
        yield takeLatest([actionTypes.UI.ContentCanvas.SET_SRC, actionTypes.UI.ContentCanvas.RELOAD, actionTypes.CR.Nodes.MERGE], async function * (action) {
            if (action.type === actionTypes.UI.ContentCanvas.SET_SRC) {
                requiredChangedEvent = true;
            }

            // While the canvas is loading there is no page to describe yet. Skip instead of
            // waiting: Neos sets the source again once the page has loaded, which runs this
            // again, and a page change seen here stays marked until then.
            const guestFrameDocument = contentService.getLoadedGuestFrameDocument();
            if (!guestFrameDocument) {
                return;
            }

            const nodeTypesRegistry = globalRegistry.get('@neos-project/neos-ui-contentrepository')
            const state = store.getState();

            const previewUrl = state?.ui?.contentCanvas?.previewUrl
            const currentDocumentNode = contentService.getCurrentDocumentNode()
            const currentDocumentNodePath = currentDocumentNode?.contextPath
            const currentWorkspace = resolveCurrentWorkspace(state)
            const activeContentDimensions = selectors.CR.ContentDimensions.active(state) || {};
            const documentRole = nodeTypesRegistry.getRole('document');
            if (!documentRole) {
                throw new Error('Document role is not loaded!');
            }
            const documentSubNodeTypes = nodeTypesRegistry.getSubTypesOf(documentRole);
            const nodesByContextPath = state?.cr?.nodes?.byContextPath || {};
            const isContentOfCurrentDocument = (node: any): boolean => {
                for (let parent = nodesByContextPath[node?.parent]; parent; parent = nodesByContextPath[parent.parent]) {
                    if (parent.contextPath === currentDocumentNodePath) {
                        return true;
                    }
                    if (documentSubNodeTypes.includes(parent.nodeType)) {
                        return false;
                    }
                }
                return false;
            };
            const relevantNodes = currentDocumentNodePath ? Object.values(nodesByContextPath).filter((node: any) =>
                node.contextPath === currentDocumentNodePath ||
                (!documentSubNodeTypes.includes(node.nodeType) && isContentOfCurrentDocument(node))
            ) : [];

            const data = {
                'url': previewUrl,
                'title': currentDocumentNode?.properties?.title || guestFrameDocument.title,
                'content': guestFrameDocument.body?.innerHTML ?? '',
                'structuredContent': relevantNodes,
                'targetAudience': await contentService.getCurrentDocumentTargetAudience(),
                'pageBriefing': await contentService.getCurrentDocumentPageBriefing(),
                'focusKeyword': await contentService.getCurrentDocumentFocusKeyword(),
                'documentNodeId': currentDocumentNode?.identifier || '',
                'workspace': currentWorkspace,
                'dimensions': activeContentDimensions,
                'pageRevision': String(Date.now())
            };
            updateWebContextDebounce(requiredChangedEvent, data);
            requiredChangedEvent = false;
        });
    }

    const sagasRegistry = globalRegistry.get('sagas')
    sagasRegistry.set('NEOSidekick.AiAssistant/watchDocumentNodeChange', {saga: watchDocumentNodeChange})
    sagasRegistry.set('NEOSidekick.AiAssistant/watchNodeCreated', {saga: createWatchNodeCreatedSaga(globalRegistry, store)})
    sagasRegistry.set('NEOSidekick.AiAssistant/watchNodeRemoved', {saga: createWatchNodeRemovedSaga(globalRegistry, store)})
}
