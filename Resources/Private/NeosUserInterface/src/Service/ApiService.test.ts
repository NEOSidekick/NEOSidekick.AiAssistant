import {afterEach, describe, expect, it, vi} from 'vitest';

import {createApiService, websiteOfModuleCall} from './ApiService';
import {SidekickFrontendConfiguration} from '../interfaces';

const configuration = {
    apiDomain: 'https://app.example.test',
    apiKey: 'test-api-key',
    domain: 'https://www.example.com',
    addressSite: 'example',
    installKeyId: 'kid-1',
} as SidekickFrontendConfiguration;

describe('websiteOfModuleCall', () => {
    it('names the installation and the edited site once the plugin knows the site of the address', () => {
        expect(websiteOfModuleCall(configuration, 'second-site')).toEqual({
            domain: 'https://www.example.com',
            kid: 'kid-1',
            site: 'second-site',
        });
    });

    it.each([
        ['the plugin cannot tell the site of the address', {...configuration, addressSite: ''}, 'second-site'],
        ['the installation has no key', {...configuration, installKeyId: ''}, 'second-site'],
        ['the edited site is unknown', configuration, ''],
        ['the configuration predates both values', {domain: configuration.domain}, 'second-site'],
    ])('names only the address when %s', (_case, givenConfiguration, siteNodeName) => {
        expect(websiteOfModuleCall(givenConfiguration, siteNodeName)).toEqual({domain: 'https://www.example.com'});
    });
});

describe('ApiService.generate', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('sends the website with the site edited at the time of the call', async () => {
        const fetchMock = vi.fn().mockResolvedValue({
            status: 200,
            json: () => Promise.resolve({data: {message: {message: 'A title'}}}),
        });
        vi.stubGlobal('fetch', fetchMock);
        let editedSite = 'example';
        const apiService = createApiService(configuration, () => editedSite);

        await apiService.generate('seo_title', 'en', {title: 'Home'});
        editedSite = 'second-site';
        await apiService.generate('seo_title', 'en', {title: 'Home'});

        expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({
            module: 'seo_title',
            platform: 'neos',
            user_input: {title: 'Home'},
            website: {domain: 'https://www.example.com', kid: 'kid-1', site: 'example'},
        });
        expect(JSON.parse(fetchMock.mock.calls[1][1].body).website.site).toBe('second-site');
    });
});
