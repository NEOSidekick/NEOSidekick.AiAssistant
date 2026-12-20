import {SynchronousMetaRegistry} from "@neos-project/neos-ui-extensibility";
// @ts-ignore
import {Store} from 'react-redux'
// @ts-ignore
import {actions, actionTypes} from '@neos-project/neos-ui-redux-store'
import backend from '@neos-project/neos-ui-backend-connector';
import {IFrameApiService} from "./IFrameApiService";
import {ServerStreamMessage} from "../interfaces";

const DOCUMENT_NODE_PATH_PROTOCOL = 'document-node-path://';
const CONTENT_NODE_PATH_PROTOCOL = 'content-node-path://';
const UUID_REGEX = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const AGGREGATE_ID_REGEX = /^[a-z0-9-]{1,64}$/;

interface NodeAddress {
    contentRepositoryId: string;
    workspaceName: string;
    dimensionSpacePoint: Record<string, string>;
    aggregateId: string;
}

interface ReviewDocumentPath {
    path: string;
    dimensionSpacePoint: Record<string, string> | null;
}
/** Posted by the review package's popup mode to the window that opened it. */
const REVIEW_RESULT_MESSAGE_TYPE = 'workspace-review:result';

/**
 * Whether a `reload-content` message should reload the content canvas. The message lists the
 * documents the write changed (`data.documentNodeIds`, node identifiers as the content tree
 * reports them as `rootNode.id`). Other chats may write to pages the editor does not look at, so
 * the canvas only reloads when the list names the open document. A message without the list,
 * with an empty list or with anything but a list of identifiers, and an open document whose
 * identifier is unknown, reload as before.
 */
export const shouldReloadContentCanvas = (writtenDocumentNodeIds: unknown, openDocumentNodeId: string | null | undefined): boolean => {
    if (!Array.isArray(writtenDocumentNodeIds) || writtenDocumentNodeIds.length === 0 ||
        !writtenDocumentNodeIds.every(id => typeof id === 'string' && id.trim() !== '')) {
        return true;
    }
    if (!openDocumentNodeId) {
        return true;
    }
    return writtenDocumentNodeIds.some(id => id.trim() === openDocumentNodeId);
}

interface TreeNode {
    contextPath: string;
    uri?: string;
}

/** `configuration.nodeTree` of the Neos UI, the settings of its page tree. */
export interface NodeTreeConfiguration {
    loadingDepth?: number;
    presets?: {default?: {baseNodeType?: string}};
}

export const createContentCanvasService = (globalRegistry: SynchronousMetaRegistry<any>, store: Store, iFrameApiService: IFrameApiService, nodeTreeConfiguration?: NodeTreeConfiguration): ContentCanvasService => {
    return new ContentCanvasService(globalRegistry, store, iFrameApiService, nodeTreeConfiguration);
}

export class ContentCanvasService {
    private globalRegistry: SynchronousMetaRegistry<any>;
    private store: Store;
    private iFrameApiService: IFrameApiService;
    private currentlyHandledNodePath: string | null = null;
    private documentNavigationRequest: number = 0;
    private workspaceInfoRefreshPromise: Promise<void> | null = null;
    private workspaceInfoRefreshQueued: boolean = false;
    /** The review popups this window opened, each with the id of its review session. */
    private reviewWindows: Map<Window, string> = new Map();
    /** Results already forwarded; a page view of the popup reports each one once, this guards the rest. */
    private forwardedReviewResults: Set<string> = new Set();
    private listensToReviewPopups: boolean = false;
    private nodeTreeConfiguration?: NodeTreeConfiguration;
    /** Counts the document tree refreshes; only the response of the newest one is applied. */
    private documentNodeTreeRefresh: number = 0;
    /** A write changed the open document; the canvas reloads once the tree shows it still exists. */
    private contentCanvasReloadPending: boolean = false;
    /** A content refresh of the open document is running. */
    private documentContentRefreshInFlight: boolean = false;
    /** The document of the one content refresh that waits for the running one, if any. */
    private documentContentRefreshQueuedFor: string | null = null;

    constructor(globalRegistry: SynchronousMetaRegistry<any>, store: Store, iFrameApiService: IFrameApiService, nodeTreeConfiguration?: NodeTreeConfiguration) {
        this.globalRegistry = globalRegistry;
        this.store = store;
        this.iFrameApiService = iFrameApiService;
        this.nodeTreeConfiguration = nodeTreeConfiguration;

        this.iFrameApiService.listenToMessages(this.handleMessage);
    }

    /**
     * Results of the review popups this window opened (Workspace Review package, presentation
     * "popup"). The popup is a page of this Neos instance, so only messages of this origin from
     * a window opened here are accepted. Each result refreshes the editor at once - the popup may
     * close right after - and goes to the assistant.
     */
    private handleReviewPopupMessage = (event: MessageEvent): void => {
        if (event.origin !== window.location.origin || event.data?.type !== REVIEW_RESULT_MESSAGE_TYPE) {
            return;
        }
        const reviewSessionId = event.source ? this.reviewWindows.get(event.source as Window) : undefined;
        const result = event.data?.result;
        const resultId = result?.resultId;
        if (!reviewSessionId || event.data?.version !== 1 || typeof resultId !== 'string' || this.forwardedReviewResults.has(resultId)) {
            return;
        }
        this.forwardedReviewResults.add(resultId);
        this.reloadAfterContentChange();
        this.iFrameApiService.sendReviewResult(reviewSessionId, this.withDimensionValueLists(result));
    }

    /**
     * The assistant reads the dimensions of a change as the Neos 8 lists of values. Workspace
     * Review on Neos 9 reports a dimension space point, with one value per dimension.
     */
    private withDimensionValueLists(result: any): object {
        if (!Array.isArray(result.changes)) {
            return result;
        }
        const isDimensionSpacePoint = (dimensions: unknown): dimensions is Record<string, unknown> =>
            typeof dimensions === 'object' && dimensions !== null && !Array.isArray(dimensions);
        return {
            ...result,
            changes: result.changes.map((change: any) => isDimensionSpacePoint(change?.dimensions)
                ? {...change, dimensions: Object.fromEntries(Object.entries(change.dimensions).map(
                    ([name, value]) => [name, typeof value === 'string' ? [value] : value]
                ))}
                : change),
        };
    }

    private registerReviewWindow(reviewWindow: Window, requestedSessionId?: string): void {
        if (!this.listensToReviewPopups) {
            window.addEventListener('message', this.handleReviewPopupMessage);
            this.listensToReviewPopups = true;
        }
        // A popup the editor closed sends nothing any more.
        this.reviewWindows.forEach((_, knownWindow) => {
            if (knownWindow.closed) {
                this.reviewWindows.delete(knownWindow);
            }
        });
        // The chat generates an ID per click and binds it to the originating message/thread.
        // Older chat clients omit it and retain the previous uncorrelated result behavior.
        const reviewSessionId = typeof requestedSessionId === 'string' && UUID_REGEX.test(requestedSessionId)
            ? requestedSessionId
            : typeof crypto?.randomUUID === 'function'
                ? crypto.randomUUID()
                : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
        this.reviewWindows.set(reviewWindow, reviewSessionId);
    }

    streamGenerationIntoInlineProperty = (nodePath: string, propertyName: string, data: object): void => {
        this.iFrameApiService.callModule({
            'target': {
                'nodePath': nodePath,
                'propertyName': propertyName
            },
            ...data
        }, () => this.currentlyHandledNodePath = nodePath);
    }

    onNodeRemoved = (nodePath: string): void => {
        if (this.currentlyHandledNodePath === nodePath) {
            this.iFrameApiService.cancelCallModule();
            this.unsetCurrentlyHandledNodePath();
        }
    }

    private unsetCurrentlyHandledNodePath(): void {
        this.currentlyHandledNodePath = null;
    }

    private handleMessage = (message: ServerStreamMessage): void => {
        const eventName = message?.data?.eventName;
        // if no eventName is present in the message data,
        // we assume it's not an event of our own and we ignore it.
        // This bug was found by using the BitWarden browser extension
        // which triggered own messages in the iFrame
        if (!eventName) {
            return;
        }
        switch (eventName) {
            case 'write-content':
                const {nodePath, propertyName, value, isFinished} = message?.data?.data;
                // Make sure the handledNodePath is set while we alter the content
                if (nodePath && propertyName) { // is this a message for the content canvas?
                    console.info(nodePath + ': ' + value);
                    this.setPropertyValue(nodePath, propertyName, value || '', isFinished || false);
                    if (isFinished) {
                        this.handleStreamingFinished();
                    }
                }
                break;
            case 'stopped-generation':
                this.handleStreamingFinished();
                break;
            case 'error':
                let errorMessage = message?.data?.data?.message;
                this.addFlashMessage('1688158257149', 'An error occurred while asking NEOSidekick: ' + errorMessage, 'error', errorMessage);
                this.handleStreamingFinished();
                break;
            case 'reload-content':
                this.reloadAfterContentChange(message?.data?.data?.documentNodeIds);
                break;
            case 'show-document-node':
                this.navigateToDocumentNodePath(message?.data?.data?.documentNodeId || message?.data?.data?.href);
                break;
            case 'show-content-node':
                this.focusContentNodePath(message?.data?.data?.contentNodeId || message?.data?.data?.href);
                break;
            case 'review-document-node':
                this.openDocumentReview(message?.data?.data?.documentNodeId, message?.data?.data?.documents, message?.data?.data?.reviewSessionId);
                break;
            case 'get-content-tree':
            case 'neosidekick-silent-authorize':
                // handled in manifest.tsx; this service only handles canvas-modification events
                break;
            default:
                const errorMessage2 = 'Unknown message event: ' + message?.data?.eventName;
                this.addFlashMessage('1688158257149', 'An error occurred while asking NEOSidekick: ' + errorMessage2, 'error', errorMessage2);
                this.handleStreamingFinished();
        }
    }

    private handleStreamingFinished = () => {
        this.resetTypingCaret();
        this.unsetCurrentlyHandledNodePath();
        this.iFrameApiService.setStreamingFinished();
    }

    /**
     * @param writtenDocumentNodeIds Identifiers of the documents that were changed; without them
     *        the open document is assumed.
     */
    private reloadAfterContentChange(writtenDocumentNodeIds?: unknown): void {
        this.refreshWorkspaceInfo();
        this.reloadDocumentNodeTree(shouldReloadContentCanvas(writtenDocumentNodeIds, this.getOpenDocumentNodeIdentifier()));
    }

    private getOpenDocumentNodeIdentifier(): string | null {
        return this.parseNodeAddress(this.store.getState()?.cr?.nodes?.documentNode)?.aggregateId ?? null;
    }

    private refreshWorkspaceInfo(): void {
        if (this.workspaceInfoRefreshPromise) {
            // A refresh is already in flight. Its response was computed before the content
            // change that triggered THIS call, so simply returning would leave the publish
            // state stale (the canvas/tree reloads run unconditionally, but this one would
            // be dropped). Queue exactly one trailing refresh instead.
            this.workspaceInfoRefreshQueued = true;
            return;
        }

        const {getWorkspaceInfo} = backend.get().endpoints;

        this.workspaceInfoRefreshPromise = getWorkspaceInfo()
            .then((workspaceInfo: unknown) => {
                this.store.dispatch(actions.CR.Workspaces.update(workspaceInfo));
            })
            .catch((error: unknown) => {
                console.error('Could not refresh Neos workspace info after NEOSidekick content update.', error);
            })
            .finally(() => {
                this.workspaceInfoRefreshPromise = null;
                if (this.workspaceInfoRefreshQueued) {
                    this.workspaceInfoRefreshQueued = false;
                    this.refreshWorkspaceInfo();
                }
            });
    }

    /**
     * Loads the nodes the page tree shows, with the same query as the Neos UI's own reload
     * (neos-ui-sagas CR/NodeOperations/reloadState.js), and merges them into the store.
     *
     * The host's `reloadState` is not used: its SET_STATE sets the open page back to the one
     * open when the request started and clears the selection, and with `merge` it merges child
     * lists index by index, so deleted and moved pages stay in the tree. The writes come from
     * chats the editor may not look at, while the editor works on. MERGE replaces the document
     * children of each node it gets, keeps their content children and leaves the open page
     * and the selection alone.
     *
     * Writes of several chats overlap; only the response of the newest refresh is applied, so
     * an older tree never replaces a newer one. The page tree loading indicator is not set:
     * the host keeps it as a list of node paths and SET_AS_LOADED removes every entry of a
     * path, so the plugin would end the host's own indicator on the site node (shown while it
     * loads the parents of a page the editor opened) early.
     *
     * @param reloadContentCanvas The write changed the open document. The canvas is reloaded
     *        after the tree arrived: if the document was deleted, its address no longer
     *        resolves, and another page is opened instead (see openReplacementOf).
     */
    private reloadDocumentNodeTree(reloadContentCanvas: boolean): void {
        this.contentCanvasReloadPending = this.contentCanvasReloadPending || reloadContentCanvas;
        const refresh = ++this.documentNodeTreeRefresh;
        const state = this.store.getState();
        const siteNodeContextPath = state?.cr?.nodes?.siteNode;
        const documentNodeContextPath = state?.cr?.nodes?.documentNode;
        if (!siteNodeContextPath) {
            this.settleContentCanvas();
            return;
        }
        const baseNodeType = this.nodeTreeConfiguration?.presets?.default?.baseNodeType || 'Neos.Neos:Document';
        const loadingDepth = this.nodeTreeConfiguration?.loadingDepth ?? 4;
        const {q} = backend.get();

        q([siteNodeContextPath, documentNodeContextPath]).neosUiDefaultNodes(
            baseNodeType,
            loadingDepth,
            state?.ui?.pageTree?.toggled || [],
            state?.cr?.nodes?.clipboard || []
        ).getForTree('PAGE_TREE')
            .then((nodes: TreeNode[]) => {
                // A newer refresh is under way, or the editor switched to another site or
                // language: this response is outdated.
                if (refresh !== this.documentNodeTreeRefresh || this.store.getState()?.cr?.nodes?.siteNode !== siteNodeContextPath) {
                    return;
                }
                const nodeMap = nodes.reduce((map: Record<string, TreeNode>, node) => {
                    map[node.contextPath] = node;
                    return map;
                }, {});
                this.store.dispatch(actions.CR.Nodes.merge(nodeMap));
                this.settleContentCanvas(nodeMap, siteNodeContextPath, documentNodeContextPath);
            })
            .catch((error: unknown) => {
                console.error('Could not refresh the Neos document tree after NEOSidekick content update.', error);
                if (refresh === this.documentNodeTreeRefresh) {
                    this.settleContentCanvas();
                }
            });
    }

    /**
     * Brings the canvas up to date after the newest tree refresh. The tree query always returns
     * the document it was asked for if that still exists, so a missing one was deleted.
     * Without a tree (no site node, failed request) the canvas reloads if a write asked for it.
     */
    private settleContentCanvas(nodeMap?: Record<string, TreeNode>, siteNodeContextPath?: string, documentNodeContextPath?: string): void {
        const reloadContentCanvas = this.contentCanvasReloadPending;
        this.contentCanvasReloadPending = false;
        if (!nodeMap || !siteNodeContextPath || !documentNodeContextPath) {
            if (reloadContentCanvas) {
                this.reloadContentCanvas();
                this.reloadDocumentContent(this.store.getState()?.cr?.nodes?.documentNode);
            }
            return;
        }
        // The editor opened another page meanwhile, which was loaded after the write.
        if (this.store.getState()?.cr?.nodes?.documentNode !== documentNodeContextPath) {
            return;
        }
        if (nodeMap[documentNodeContextPath]) {
            if (reloadContentCanvas) {
                this.reloadContentCanvas();
                this.reloadDocumentContent(documentNodeContextPath);
            }
            return;
        }
        this.openReplacementOf(documentNodeContextPath, nodeMap, siteNodeContextPath);
    }

    /**
     * The open document was deleted (itself or a page above it), so its address in the canvas no
     * longer resolves. Like Neos after a delete in the UI, the closest page above it that still
     * exists is opened. A moved document keeps its node address and stays in the tree.
     */
    private openReplacementOf(documentNodeContextPath: string, nodeMap: Record<string, TreeNode>, siteNodeContextPath: string): void {
        const byContextPath = this.store.getState()?.cr?.nodes?.byContextPath || {};
        let ancestorContextPath = byContextPath[documentNodeContextPath]?.parent;
        while (ancestorContextPath && !nodeMap[ancestorContextPath]?.uri) {
            ancestorContextPath = byContextPath[ancestorContextPath]?.parent;
        }
        const target = (ancestorContextPath && nodeMap[ancestorContextPath]) || nodeMap[siteNodeContextPath];
        if (!target?.uri) {
            return;
        }
        this.store.dispatch(actions.UI.ContentCanvas.setSrc(target.uri));
        this.store.dispatch(actions.CR.Nodes.setDocumentNode(target.contextPath));
    }

    /**
     * Loads the open document and all its content collections and content nodes, with the same
     * queries as the Neos UI's own content tree reload (neos-ui-sagas UI/ContentTree reloadTree),
     * and puts them into the store. Content nodes that no longer exist are removed.
     *
     * The canvas reload alone leaves the content tree stale: on init the guest frame only loads
     * the nodes the store does not hold fully loaded yet, so a content collection keeps its old
     * list of children and a content node its old properties.
     *
     * Writes come in bursts. While a refresh runs, exactly one follow-up is queued; it loads the
     * content again once the running refresh ended, whose response is then outdated and dropped.
     */
    private reloadDocumentContent(documentNodeContextPath?: string | null): void {
        if (!documentNodeContextPath) {
            return;
        }
        if (this.documentContentRefreshInFlight) {
            this.documentContentRefreshQueuedFor = documentNodeContextPath;
            return;
        }
        this.documentContentRefreshInFlight = true;
        this.loadDocumentContent(documentNodeContextPath).finally(() => {
            this.documentContentRefreshInFlight = false;
            const queuedFor = this.documentContentRefreshQueuedFor;
            this.documentContentRefreshQueuedFor = null;
            this.reloadDocumentContent(queuedFor);
        });
    }

    /**
     * The nodes are put into the store with ADD, not MERGE: MERGE deep-merges the properties,
     * index by index for lists, so a list property the agent shortened would keep its old
     * entries. Each node replaces the stored one; what Neos loaded later for it and the content
     * query does not return (its policy, for example) is kept. The focus stays unless its node
     * was removed, which is what Neos does when the editor deletes the focused node.
     */
    private async loadDocumentContent(documentNodeContextPath: string): Promise<void> {
        const isOpen = () => this.store.getState()?.cr?.nodes?.documentNode === documentNodeContextPath;
        // A newer refresh is queued, or the editor opened another page: a response is outdated.
        const isOutdated = () => this.documentContentRefreshQueuedFor !== null || !isOpen();
        if (!isOpen()) {
            return;
        }
        const nodeTypesRegistry = this.getNodeTypesRegistry();
        // The content the store holds now; nodes the editor adds while the request runs stay.
        const previousContentNodes = this.collectContentNodeContextPaths(documentNodeContextPath, nodeTypesRegistry);
        try {
            const {q} = backend.get();
            const filter = this.contentNodeTypeFilter(nodeTypesRegistry);
            const self: TreeNode[] = await q(documentNodeContextPath).get();
            if (!self.some(node => node?.contextPath === documentNodeContextPath) || isOutdated()) {
                return;
            }
            const directChildNodes: TreeNode[] = await q(documentNodeContextPath).children(filter).get();
            const descendantNodes: TreeNode[] = directChildNodes.length > 0 && !isOutdated()
                ? await q(directChildNodes.map(node => node.contextPath)).find(filter).get()
                : [];
            if (isOutdated()) {
                return;
            }
            const byContextPath = this.store.getState()?.cr?.nodes?.byContextPath || {};
            const nodeMap = [...self, ...directChildNodes, ...descendantNodes].reduce((map: Record<string, TreeNode>, node) => {
                map[node.contextPath] = {...byContextPath[node.contextPath], ...node};
                return map;
            }, {});
            this.store.dispatch(actions.CR.Nodes.add(nodeMap));

            const removedNodes = previousContentNodes.filter(contextPath => !nodeMap[contextPath]);
            const focusedNodes: string[] = this.store.getState()?.cr?.nodes?.focused?.contextPaths || [];
            if (focusedNodes.some(contextPath => removedNodes.includes(contextPath))) {
                this.store.dispatch(actions.CR.Nodes.unFocus());
            }
            removedNodes.forEach(contextPath => this.store.dispatch(actions.CR.Nodes.remove(contextPath)));
        } catch (error) {
            console.error('Could not refresh the content of the open Neos document after NEOSidekick content update.', error);
        }
    }

    /**
     * The content collections and content nodes below the document, as the store lists them.
     * The server lists every child that is not a document with the role "content"; only nodes
     * whose type has the role content or contentCollection are collected, the ones the content
     * query returns. Without the node types registry nothing is collected, so nothing is removed.
     */
    private collectContentNodeContextPaths(documentNodeContextPath: string, nodeTypesRegistry: any): string[] {
        if (typeof nodeTypesRegistry?.hasRole !== 'function') {
            return [];
        }
        const isContent = (nodeType: unknown): boolean => typeof nodeType === 'string' &&
            (nodeTypesRegistry.hasRole(nodeType, 'content') || nodeTypesRegistry.hasRole(nodeType, 'contentCollection'));
        const byContextPath = this.store.getState()?.cr?.nodes?.byContextPath || {};
        const collected: string[] = [];
        const visit = (contextPath: string) => {
            (byContextPath[contextPath]?.children || []).forEach((child: {contextPath?: string, nodeType?: string}) => {
                if (typeof child?.contextPath !== 'string' || !isContent(child.nodeType) || collected.includes(child.contextPath)) {
                    return;
                }
                collected.push(child.contextPath);
                visit(child.contextPath);
            });
        };
        visit(documentNodeContextPath);
        return collected;
    }

    private getNodeTypesRegistry(): any {
        try {
            return this.globalRegistry.get('@neos-project/neos-ui-contentrepository');
        } catch {
            return undefined;
        }
    }

    /** The FlowQuery filter of the Neos UI content tree: content collections and content. */
    private contentNodeTypeFilter(nodeTypesRegistry: any): string {
        const role = (name: string, fallback: string): string =>
            (typeof nodeTypesRegistry?.getRole === 'function' && nodeTypesRegistry.getRole(name)) || fallback;
        return `[instanceof ${role('contentCollection', 'Neos.Neos:ContentCollection')}],[instanceof ${role('content', 'Neos.Neos:Content')}]`;
    }

    private reloadContentCanvas(): void {
        const state = this.store.getState();
        const uri = state?.ui?.contentCanvas?.previewUrl || state?.ui?.contentCanvas?.src;
        if (!uri) {
            return;
        }

        this.store.dispatch({
            type: actionTypes.UI.ContentCanvas.RELOAD,
            payload: {
                uri,
            }
        });
    }

    private async navigateToDocumentNodePath(rawDocumentNodePath?: string): Promise<void> {
        const rawTarget = rawDocumentNodePath?.trim().replace(/^show-document-node:\/\//, '');
        const documentNodePath = this.normalizeNodePath(rawTarget, DOCUMENT_NODE_PATH_PROTOCOL);
        if (!documentNodePath) {
            return;
        }

        // `<uuid>?language=en` opens the same page in other content dimensions; dimensions the
        // link does not name keep their active value.
        const requestedDimensions = this.parseRequestedDimensions(rawTarget);
        if (requestedDimensions.length > 0 && UUID_REGEX.test(documentNodePath)) {
            const targetDimensions = this.resolveTargetDimensions(requestedDimensions);
            if (!targetDimensions) {
                this.addFlashMessage('neosidekick-dimension-link', 'The link points to a language or dimension that is not configured.', 'error');
                return;
            }
            // SELECT_PRESET changes `active` before Neos finishes loading the new document.
            // An explicit dimension must never be resolved through that old document's context.
            await this.navigateToDocumentInDimensions(documentNodePath, targetDimensions, requestedDimensions);
            return;
        }

        const navigationRequest = ++this.documentNavigationRequest;
        const state = this.store.getState();
        const currentDocumentNodePath = state?.cr?.nodes?.documentNode;
        const currentContext = this.getNodeAddressContext(currentDocumentNodePath);
        const allNodes = Object.values(state?.cr?.nodes?.byContextPath || {});
        const normalizedIdentifier = documentNodePath.replace(/^\/+/, '');
        const normalizedContextPath = documentNodePath.startsWith('/') ? documentNodePath : '/' + documentNodePath;
        const isInCurrentContext = (node: any): boolean => typeof node?.contextPath === 'string' &&
            (!currentContext || this.getNodeAddressContext(node.contextPath) === currentContext);
        const matchesTarget = (node: any): boolean => isInCurrentContext(node) && node?.identifier === normalizedIdentifier;
        let targetNode = allNodes.find(matchesTarget) as any;
        let loadedFromBackend = false;

        // The UI store only contains pages loaded so far. Resolve missing/incomplete
        // entries in the active document's workspace and content dimensions.
        if ((!targetNode?.contextPath || !targetNode?.uri) && currentDocumentNodePath) {
            try {
                const {q} = backend.get();
                const isIdentifier = UUID_REGEX.test(normalizedIdentifier);
                const selector = isIdentifier
                    ? '#' + normalizedIdentifier
                    : normalizedContextPath.replace(/^\/sites(\/|$)/, '/<Neos.Neos:Sites>$1');
                const nodes = await q(currentDocumentNodePath).find(selector).get();
                targetNode = nodes.find(isIdentifier ? matchesTarget : isInCurrentContext);
                loadedFromBackend = true;
            } catch {
                targetNode = undefined;
            }
        }

        // A later click or manual page/dimension change supersedes this lookup.
        if (navigationRequest !== this.documentNavigationRequest ||
            this.store.getState()?.cr?.nodes?.documentNode !== currentDocumentNodePath) {
            return;
        }

        if (!targetNode?.contextPath || !targetNode?.uri) {
            const errorMessage = 'Could not resolve document node path: ' + documentNodePath;
            this.addFlashMessage('1688158257150', 'An error occurred while asking NEOSidekick: ' + errorMessage, 'error', errorMessage);
            return;
        }

        if (loadedFromBackend) {
            this.store.dispatch(actions.CR.Nodes.merge({[targetNode.contextPath]: targetNode}));
        }
        this.store.dispatch(actions.UI.ContentCanvas.setSrc(targetNode.uri));
        this.store.dispatch(actions.CR.Nodes.setDocumentNode(targetNode.contextPath));
    }

    /**
     * Resolves the page like the Neos dimension switcher does. Loading its URI into the canvas
     * makes the guest frame switch the active dimensions, which reloads the document tree.
     */
    private async navigateToDocumentInDimensions(identifier: string, targetDimensions: Record<string, string[]>, requestedDimensions: Array<[string, string]>): Promise<void> {
        const navigationRequest = ++this.documentNavigationRequest;
        const state = this.store.getState();
        const currentDocumentNodePath = state?.cr?.nodes?.documentNode;
        let result: {nodeFound?: boolean; nodeFrontendUri?: string; nodeContextPath?: string} | undefined;
        try {
            result = await backend.get().endpoints.getSingleNode(identifier, {
                dimensions: targetDimensions,
                workspaceName: state?.cr?.workspaces?.personalWorkspace?.name
            });
        } catch {
            this.addFlashMessage('neosidekick-dimension-link', 'Could not open the page in the requested language or dimension. Please try the link again.', 'error');
            return;
        }

        // A later click or manual page/dimension change supersedes this lookup.
        if (navigationRequest !== this.documentNavigationRequest ||
            this.store.getState()?.cr?.nodes?.documentNode !== currentDocumentNodePath) {
            this.addFlashMessage('neosidekick-dimension-link', 'Navigation was cancelled because another page or language was selected. Please click the link again.', 'info');
            return;
        }

        if (!result?.nodeFound || !result.nodeFrontendUri) {
            const labels = requestedDimensions.map(([dimensionName, value]) => this.presetLabel(dimensionName, value)).join(', ');
            this.addFlashMessage('neosidekick-dimension-link', `This page does not exist in ${labels} yet.`, 'info');
            return;
        }

        const currentState = this.store.getState();
        const needsContextRefresh = !this.equalsActiveDimensions(targetDimensions) ||
            (result.nodeContextPath && result.nodeContextPath !== currentState?.cr?.nodes?.documentNode);
        if (result.nodeFrontendUri === currentState?.ui?.contentCanvas?.src && needsContextRefresh) {
            // Neos' Frame skips unchanged URLs. Reload so guest-frame initialization restores
            // the document and active dimensions together, even after an interrupted preset switch.
            this.store.dispatch(actions.UI.ContentCanvas.reload(result.nodeFrontendUri));
        } else {
            this.store.dispatch(actions.UI.ContentCanvas.setSrc(result.nodeFrontendUri));
        }
        if (result.nodeContextPath) {
            this.store.dispatch(actions.UI.PageTree.focus(result.nodeContextPath));
        }
    }

    private parseRequestedDimensions(rawTarget?: string): Array<[string, string]> {
        const queryStart = rawTarget?.indexOf('?') ?? -1;
        if (!rawTarget || queryStart === -1) {
            return [];
        }
        const query = rawTarget.slice(queryStart + 1).split('#')[0];
        return [...new URLSearchParams(query).entries()].filter(([name, value]) => name !== '' && value !== '');
    }

    /**
     * Each named dimension takes the values of the preset of that name, as the Neos dimension
     * switcher does. Null when a name or value is not configured.
     */
    private resolveTargetDimensions(requestedDimensions: Array<[string, string]>): Record<string, string[]> | null {
        const contentDimensions = this.store.getState()?.cr?.contentDimensions;
        const targetDimensions: Record<string, string[]> = {...(contentDimensions?.active || {})};
        for (const [dimensionName, value] of requestedDimensions) {
            const values = this.findPreset(dimensionName, value)?.values;
            if (!Array.isArray(values) || values.length === 0) {
                return null;
            }
            targetDimensions[dimensionName] = values;
        }
        return targetDimensions;
    }

    private findPreset(dimensionName: string, value: string): {label?: string; values?: string[]} | undefined {
        return this.store.getState()?.cr?.contentDimensions?.byName?.[dimensionName]?.presets?.[value];
    }

    private presetLabel(dimensionName: string, value: string): string {
        const label = this.findPreset(dimensionName, value)?.label;
        return label ? this.globalRegistry.get('i18n').translate(label) : value;
    }

    private equalsActiveDimensions(targetDimensions: Record<string, string[]>): boolean {
        const activeDimensions = this.store.getState()?.cr?.contentDimensions?.active || {};
        return Object.keys(targetDimensions).every(dimensionName =>
            JSON.stringify(targetDimensions[dimensionName]) === JSON.stringify(activeDimensions[dimensionName]));
    }

    private async openDocumentReview(documentNodeId?: string, documents?: string[], reviewSessionId?: string): Promise<void> {
        const nodesState = this.store.getState()?.cr?.nodes;
        const currentDocumentNodePath = nodesState?.documentNode;
        const currentAddress = this.parseNodeAddress(currentDocumentNodePath);
        if (!currentAddress || currentAddress.workspaceName === 'live' ||
            (documents === undefined && (typeof documentNodeId !== 'string' || !UUID_REGEX.test(documentNodeId)))) {
            this.addFlashMessage('neosidekick-review', 'Open a page in an editing workspace to review its changes.', 'error');
            return;
        }

        // A node address pins the dimension space point at link creation time.
        // A node aggregate id or a plain node path deliberately selects every variant of that page.
        let reviewDocuments: Array<string | ReviewDocumentPath> = [];
        if (documents !== undefined) {
            if (!Array.isArray(documents) || documents.length === 0) {
                this.addFlashMessage('neosidekick-review', 'The review link must contain at least one page.', 'error');
                return;
            }
            for (const document of documents) {
                const normalized = this.normalizeReviewDocument(document, currentAddress);
                if (!normalized) {
                    this.addFlashMessage('neosidekick-review', 'The review link contains an invalid page or dimension selection.', 'error');
                    return;
                }
                reviewDocuments.push(normalized);
            }
        }

        // Never omit the filter or drop invalid entries: Workspace Review skips
        // a value it cannot read and would show more than was asked for.
        const buildReviewUrl = (filters: string[]): string => {
            const reviewUrl = new URL('management/workspace-review', window.location.href);
            reviewUrl.searchParams.set('moduleArguments[@action]', 'show');
            reviewUrl.searchParams.set('moduleArguments[workspace]', currentAddress.workspaceName);
            // Without the backend chrome, closing itself when done and reporting what was
            // published or discarded to this window.
            reviewUrl.searchParams.set('moduleArguments[presentation]', 'popup');
            for (const filter of new Set(filters)) {
                reviewUrl.searchParams.append('moduleArguments[documents][]', filter);
            }
            return reviewUrl.toString();
        };
        // Selections of ids and node addresses open their final URL immediately. Legacy
        // id links and node paths need a placeholder before the asynchronous lookup.
        const needsLookup = documents === undefined || reviewDocuments.some(document => typeof document !== 'string');
        const reviewWindow = window.open(needsLookup ? 'about:blank' : buildReviewUrl(reviewDocuments as string[]), '_blank', 'popup,width=1200,height=900');
        if (!reviewWindow) {
            this.addFlashMessage('neosidekick-review', 'Allow pop-up windows for this site to open the page review.', 'error');
            return;
        }
        // The opener is kept: the popup is a page of this Neos instance and reports its
        // results to this window through it (see handleReviewPopupMessage).
        this.registerReviewWindow(reviewWindow, reviewSessionId);

        try {
            if (needsLookup) {
                const nodeTypesRegistry = this.globalRegistry.get('@neos-project/neos-ui-contentrepository');
                const documentRole = nodeTypesRegistry.getRole('document');
                if (!documentRole) {
                    throw new Error('Document node types are not loaded.');
                }
                const documentTypes = new Set([documentRole, ...nodeTypesRegistry.getSubTypesOf(documentRole)]);
                const filters: string[] = [];
                if (documents === undefined) {
                    const currentContext = this.getNodeAddressContext(currentDocumentNodePath);
                    const matchesDocument = (node: any): boolean =>
                        node?.identifier === documentNodeId &&
                        typeof node?.contextPath === 'string' &&
                        this.getNodeAddressContext(node.contextPath) === currentContext &&
                        documentTypes.has(node.nodeType);

                    let documentNode = Object.values(nodesState?.byContextPath || {}).find(matchesDocument) as any;
                    if (!documentNode) {
                        const nodes = await backend.get().q(currentDocumentNodePath).find('#' + documentNodeId).get();
                        documentNode = nodes.find(matchesDocument);
                    }
                    if (!documentNode) {
                        throw new Error('The page could not be found in the active workspace and language.');
                    }
                    if (this.store.getState()?.cr?.nodes?.documentNode !== currentDocumentNodePath) {
                        reviewWindow.close();
                        return;
                    }
                    filters.push(documentNode.contextPath);
                } else {
                    const siteAddress = this.parseNodeAddress(nodesState?.siteNode);
                    for (const document of reviewDocuments) {
                        if (typeof document === 'string') {
                            filters.push(document);
                            continue;
                        }
                        if (!siteAddress) {
                            throw new Error('The Neos site is not loaded.');
                        }
                        // The UI store holds no node paths. The site node is the starting
                        // point most likely to exist in the requested dimension space point.
                        const address = {
                            ...currentAddress,
                            dimensionSpacePoint: document.dimensionSpacePoint || currentAddress.dimensionSpacePoint,
                            aggregateId: siteAddress.aggregateId
                        };
                        const nodes = await backend.get().q(JSON.stringify(address)).find(document.path).get();
                        const documentNode = nodes.find((node: any) =>
                            documentTypes.has(node?.nodeType) && AGGREGATE_ID_REGEX.test(node?.identifier));
                        if (!documentNode) {
                            throw new Error('The page ' + document.path + ' could not be found in the active workspace.');
                        }
                        filters.push(document.dimensionSpacePoint
                            ? JSON.stringify({...address, aggregateId: documentNode.identifier})
                            : documentNode.identifier);
                    }
                }
                if (reviewWindow.closed) {
                    return;
                }
                reviewWindow.location.replace(buildReviewUrl(filters));
            }
            window.addEventListener('focus', () => this.reloadAfterContentChange(), {once: true});
        } catch (error) {
            reviewWindow.close();
            this.addFlashMessage('neosidekick-review', 'Could not open the page review. Please reload Neos and try again.', 'error', String(error));
        }
    }

    private normalizeReviewDocument(document: unknown, currentAddress: NodeAddress): string | ReviewDocumentPath | null {
        if (typeof document !== 'string') {
            return null;
        }
        if (AGGREGATE_ID_REGEX.test(document)) {
            return document;
        }
        if (document.startsWith('{')) {
            const address = this.parseNodeAddress(document);
            return address && address.contentRepositoryId === currentAddress.contentRepositoryId
                ? JSON.stringify({...address, workspaceName: currentAddress.workspaceName})
                : null;
        }
        // The agent may still write a Neos 8 context path around the node path the backend gave it.
        const match = /^\/(?:sites|<Neos\.Neos:Sites>)((?:\/[a-z0-9-]+)+)(@[a-z0-9-]+(?:;(.+))?)?$/.exec(document);
        if (!match) {
            return null;
        }
        const path = '/<Neos.Neos:Sites>' + match[1];
        if (match[2] === undefined) {
            return {path, dimensionSpacePoint: null};
        }
        if (match[3] === undefined) {
            // Neos 8 ends the context path after the workspace on a site without dimensions. Elsewhere
            // it names no variant, and Workspace Review would show all of them.
            return Object.keys(currentAddress.dimensionSpacePoint).length === 0 ? {path, dimensionSpacePoint: {}} : null;
        }
        const dimensionSpacePoint: Record<string, string> = {};
        for (const dimension of match[3].split('&')) {
            // Neos 8 lists the fallback chain; its first value is the dimension space point.
            const pair = /^([a-zA-Z_]+)=([^=&;@?#\s,]+)(?:,[^=&;@?#\s,]+)*$/.exec(dimension);
            if (!pair || Object.prototype.hasOwnProperty.call(dimensionSpacePoint, pair[1])) {
                return null;
            }
            dimensionSpacePoint[pair[1]] = pair[2];
        }
        return {path, dimensionSpacePoint};
    }

    private parseNodeAddress(serializedNodeAddress: unknown): NodeAddress | null {
        try {
            const {contentRepositoryId, workspaceName, dimensionSpacePoint, aggregateId} = JSON.parse(serializedNodeAddress as string);
            // PHP serializes the dimension space point of a website without dimensions as [].
            const coordinates = Array.isArray(dimensionSpacePoint) && dimensionSpacePoint.length === 0 ? {} : dimensionSpacePoint;
            const isValid = typeof contentRepositoryId === 'string' && /^[a-z][a-z0-9_]*[a-z]$/.test(contentRepositoryId) &&
                typeof workspaceName === 'string' && /^[a-z0-9][a-z0-9-]*$/.test(workspaceName) &&
                typeof aggregateId === 'string' && AGGREGATE_ID_REGEX.test(aggregateId) &&
                typeof coordinates === 'object' && coordinates !== null && !Array.isArray(coordinates) &&
                Object.values(coordinates).every(value => typeof value === 'string' && value !== '');
            return isValid ? {contentRepositoryId, workspaceName, dimensionSpacePoint: coordinates, aggregateId} : null;
        } catch {
            return null;
        }
    }

    private focusContentNodePath(rawContentNodePath?: string): void {
        const contentNodePath = this.normalizeNodePath(rawContentNodePath, CONTENT_NODE_PATH_PROTOCOL);
        if (!contentNodePath) {
            return;
        }

        const state = this.store.getState();
        const currentDocumentNodePath = state?.cr?.nodes?.documentNode;
        if (!currentDocumentNodePath) {
            return;
        }

        const nodesByContextPath = state?.cr?.nodes?.byContextPath || {};
        const normalizedIdentifier = contentNodePath.replace(/^\/+/, '');
        const isWithinCurrentDocument = (node: any): boolean => {
            for (let parent = nodesByContextPath[node?.parent]; parent; parent = nodesByContextPath[parent.parent]) {
                if (parent.contextPath === currentDocumentNodePath) {
                    return true;
                }
            }
            return false;
        };
        // After a dimension switch the store still holds the previous variants; focusing one
        // of them would make the inspector edit another language than the canvas shows. Their
        // parent chain leads to the previous document, so it never reaches the open one.
        const targetNode = Object.values(nodesByContextPath).find((node: any) =>
            node?.identifier === normalizedIdentifier &&
            isWithinCurrentDocument(node)) as any;

        if (!targetNode?.contextPath) {
            const infoMessage = 'The requested content element cannot be found on the current page. You may have changed the page.';
            this.addFlashMessage('1688158257151', infoMessage, 'info', contentNodePath);
            return;
        }

        this.store.dispatch(actions.CR.Nodes.focus(targetNode.contextPath));
        this.store.dispatch(actions.UI.ContentCanvas.requestScrollIntoView(true));
    }

    private getNodeAddressContext(nodeAddress?: string): string | undefined {
        try {
            const {aggregateId, ...context} = JSON.parse(nodeAddress || '');
            return JSON.stringify(context);
        } catch {
            return undefined;
        }
    }

    private normalizeNodePath(rawNodePath: string | undefined, protocol: string): string | null {
        if (!rawNodePath) {
            return null;
        }

        const trimmed = rawNodePath.trim();
        if (!trimmed) {
            return null;
        }

        const pathWithoutProtocol = trimmed.startsWith(protocol)
            ? trimmed.substring(protocol.length)
            : trimmed;
        let pathWithoutQuery = pathWithoutProtocol.split('?')[0].split('#')[0];
        if (!pathWithoutQuery) {
            return null;
        }
        try {
            pathWithoutQuery = decodeURIComponent(pathWithoutQuery);
        } catch {
            // Keep a path that is not valid percent-encoding as it is.
        }

        if (UUID_REGEX.test(pathWithoutQuery)) {
            return pathWithoutQuery;
        }

        return pathWithoutQuery.startsWith('/') ? pathWithoutQuery : '/' + pathWithoutQuery;
    }

    private resetTypingCaret() {
        const guestFrame = document.getElementsByName('neos-content-main')[0] as HTMLIFrameElement;
        const guestFrameDocument = guestFrame?.contentDocument;
        const inlineFieldWithTypingCaret = guestFrameDocument?.querySelector(`.typing-caret`);
        if (inlineFieldWithTypingCaret) {
            inlineFieldWithTypingCaret.classList.remove('typing-caret')
        }
    }

    private getPropertyInlineField = (nodePath: string, propertyName: string) => {
        // editors are not globally registered, so we need a hacky dom query
        const guestFrame = document.getElementsByName('neos-content-main')[0] as HTMLIFrameElement;
        const guestFrameDocument = guestFrame?.contentDocument;
        return guestFrameDocument?.querySelector(`[data-__neos-editable-node-contextpath="${CSS.escape(nodePath)}"][data-__neos-property="${CSS.escape(propertyName)}"]`) || undefined;
    }

    private setPropertyValue = (nodePath: string, propertyName: string, propertyValue: string, isFinished: boolean): void => {
        const inlineField = this.getPropertyInlineField(nodePath, propertyName);
        if (!inlineField && isFinished) { // can initially be undefined, on a new page with onCreate generation
            const errorMessage = 'Could not find inline field for nodePath: ' + nodePath + ' and propertyName: ' + propertyName;
            this.addFlashMessage('1688158257149', 'An error occurred while asking NEOSidekick: ' + errorMessage, 'error', errorMessage);
            this.unsetCurrentlyHandledNodePath();
            return;
        }
        if (!inlineField) {
            return;
        }

        // Check if node is still present
        const state = this.store.getState();
        if (!state?.cr?.nodes?.byContextPath.hasOwnProperty(nodePath)) {
            this.handleStreamingFinished();
            return;
        }
        // @ts-ignore
        inlineField.ckeditorInstance?.setData(propertyValue);
        inlineField.classList.add('typing-caret');
    }

    private addFlashMessage(code: string, message: string, severity: "success" |"info" | "error" = 'error', externalMessage?: string): void {
        const i18nRegistry = this.globalRegistry.get('i18n');
        this.store.dispatch(actions.UI.FlashMessages.add(code, i18nRegistry.translate('NEOSidekick.AiAssistant:Error:' + code, message, {0: externalMessage}), severity));
    }
}
