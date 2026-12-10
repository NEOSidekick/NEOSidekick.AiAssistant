export interface SidekickFrontendConfiguration {
    enabled: boolean;
    apiDomain: string;
    apiKey: string;
    userId: string;
    sessionsIsSameSite: boolean;
    /**
     * Installed version of this package. Optional: dev checkouts cannot resolve a version and the
     * Eel helper returns an empty string there, so the iframe parameter is omitted.
     */
    pluginVersion?: string;
    siteName: string;
    domain: string;
    /**
     * Node name of the site that owns the address the Neos backend is served on. Empty when the
     * plugin cannot tell; NEOSidekick then finds the website settings by `domain` alone.
     */
    addressSite?: string;
    /**
     * Key id of this installation's signing key, which NEOSidekick maps to the installation.
     * Empty without a usable keypair.
     */
    installKeyId?: string;
    referrer: string;
    defaultLanguage: string;
    /**
     * Name of the content dimension that holds the language. Optional: readers fall back to
     * `language` when it is missing.
     */
    languageDimensionName?: string;
    chatSidebarEnabled: boolean;
    userInterfaceLanguage: string;
    /** The content dimensions in the shape of document-nodes' `contentDimensions`; an empty array without dimensions. */
    assistantContentDimensions: unknown;
}

export interface ServerStreamMessage {
    data: {
        eventName:
            | "write-content"
            | "stopped-generation"
            | "error"
            | "reload-content"
            | "show-document-node"
            | "show-content-node"
            | "review-document-node"
            | "get-content-tree"
            | "neosidekick-silent-authorize";
        data: {
            nodePath?: string;
            propertyName?: string;
            value?: string;
            isFinished?: boolean;
            message?: string; // error case
            sourceTool?: string;
            toolCallId?: string;
            documentNodeId?: string;
            /** reload-content: the documents a write changed; checked at runtime. */
            documentNodeIds?: unknown;
            documents?: string[];
            reviewSessionId?: string;
            contentNodeId?: string;
            href?: string;
        };
    };
}
