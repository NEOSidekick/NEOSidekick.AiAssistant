import AiAssistantError from "../AiAssistantError";
import {SidekickFrontendConfiguration} from "../interfaces";

export interface WebsiteOfModuleCall {
    domain: string;
    kid?: string;
    site?: string;
}

/**
 * The `website` a module call names, so NEOSidekick reads the settings of the same website as
 * the assistant: always the `domain` the assistant frame gets, and the installation's key id
 * with the edited site once the plugin knows which site owns the served address. Without that,
 * a key or an edited site, NEOSidekick finds the website by `domain` alone, as before.
 *
 * @param siteNodeName Node name of the site the editor currently works on, empty when unknown.
 */
export const websiteOfModuleCall = (
    configuration: Pick<SidekickFrontendConfiguration, 'domain' | 'addressSite' | 'installKeyId'>,
    siteNodeName: string
): WebsiteOfModuleCall => {
    const website: WebsiteOfModuleCall = {domain: configuration.domain};
    if (configuration.addressSite && configuration.installKeyId && siteNodeName) {
        website.kid = configuration.installKeyId;
        website.site = siteNodeName;
    }

    return website;
};

/**
 * @param getSiteNodeName Node name of the site the editor currently works on, empty when unknown.
 */
export const createApiService = (configuration: SidekickFrontendConfiguration, getSiteNodeName: () => string): ApiService => {
    return new ApiService(configuration.apiDomain, configuration.apiKey, () => websiteOfModuleCall(configuration, getSiteNodeName()));
}

export class ApiService {
    private readonly apiDomain: string = ''
    private readonly apiKey: string = ''
    private readonly getWebsite: () => WebsiteOfModuleCall

    constructor(apiDomain: string, apiKey: string, getWebsite: () => WebsiteOfModuleCall) {
        this.apiDomain = apiDomain
        this.apiKey = apiKey
        this.getWebsite = getWebsite
    }

    hasApiKey = () => {
        return this.apiKey !== null && this.apiKey !== ''
    }

    generate = async (module: string, language: string, user_input: object = {}) => {
        const jsonData = await this.fetch(`/api/v1/chat?language=${language}`, {
            method: 'POST', // or 'PUT'
            body: JSON.stringify({
                module,
                platform: 'neos',
                user_input,
                website: this.getWebsite(),
            })
        })

        let message = jsonData?.data?.message?.message;
        // Truncate obsolete quotation marks, if is string
        if(typeof message === 'string' && message.startsWith('"') && message.endsWith('"')) {
            message = message.substring(1, message.length-1);
        }
        return message;
    }

    fetch = async (path: string, options: object = {}) => {
        if (!this.apiKey) {
            throw new AiAssistantError('This feature needs a valid license key. Try NEOSidekick free for 14 days: https://neosidekick.com/en/pricing', '1688157373215')
        }

        let response;
        try {
            response = await fetch(this.apiDomain + path, Object.assign({}, options, {
                // a stalled connection (e.g. through a tunnel) used to leave generate buttons
                // in an endless loading state — fail visibly instead
                signal: AbortSignal.timeout(120000),
                headers: {
                    "Content-Type": "application/json",
                    "Authorization": `Bearer ${this.apiKey}`,
                    "Accept": "application/json",
                },
            }));
        } catch (e) {
            if (e instanceof DOMException && (e.name === 'TimeoutError' || e.name === 'AbortError')) {
                throw new AiAssistantError('The NEOSidekick API did not respond in time.', '1752040000003');
            }
            throw e;
        }

        const jsonData = await response.json();

        if (response.status === 401) {
            throw new AiAssistantError('The NEOSidekick api key provided is not valid.', '1688158193038');
        } else if (response.status < 200 || response.status >= 400) {
            let message = jsonData?.message;
            if (jsonData?.errors) {
                message += '<br>' + Object.values(jsonData.errors).join('<br>');
            }
            throw new AiAssistantError('An error occurred while asking NEOSidekick.', '1688158257149', message);
        }

        return jsonData;
    }
}
