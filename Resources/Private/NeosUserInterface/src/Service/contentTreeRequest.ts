import {IFrameApiService} from './IFrameApiService';
import {translateContentDimensionLabels} from './contentDimensions';

interface ContentTreeRequestMessage {
    data?: {
        version?: unknown;
        eventName?: unknown;
        data?: {
            requestId?: unknown;
        };
    };
}

interface Dependencies {
    contentTreeService: {
        getDocumentContentTree: () => unknown;
        getSiteNodeName: () => string;
    };
    store: {getState: () => any};
    /** The content dimensions as the plugin describes them for the assistant (frontend configuration `assistantContentDimensions`). */
    contentDimensions: unknown;
    translate: (label: string) => string;
    iFrameApiService: Pick<IFrameApiService, 'respondWithContentTree'>;
}

/**
 * Answers `get-content-tree` with the content tree of the open page. Returns whether the
 * message was such a request. Several chats may ask at the same time, so a non-empty string
 * `data.requestId` of the request is echoed verbatim as `data.requestId` of the response.
 */
export const createContentTreeRequestHandler = ({contentTreeService, store, contentDimensions, translate, iFrameApiService}: Dependencies) =>
    (message: ContentTreeRequestMessage): boolean => {
        if (message.data?.eventName !== 'get-content-tree') {
            return false;
        }
        const contentTree = contentTreeService.getDocumentContentTree();
        // The active dimensions are only the assistant's fallback for when no tree could be
        // built: while Neos switches the language they already name the new one, so the
        // assistant prefers the dimensions of the tree's own documentContextPath.
        iFrameApiService.respondWithContentTree(
            contentTree,
            contentTreeService.getSiteNodeName(),
            translateContentDimensionLabels(contentDimensions, translate),
            store.getState()?.cr?.contentDimensions?.active ?? null,
            message.data?.data?.requestId
        );
        return true;
    };
