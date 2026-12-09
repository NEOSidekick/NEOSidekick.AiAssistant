import { expect, test } from '@playwright/test';

test.use({ storageState: 'tests/.auth/admin.json' });

test('Title Override sends each document’s public URL, including homepages without a slug', async ({ page }) => {
    const schemaResponse = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/schema/node-type'));
    await page.route('**/api/v1/backend-notification?**', route => route.fulfill({ json: { message: null } }));
    await page.goto('/neos/ai-assistant/seo-title-and-meta-description-generator');
    const { nodeTypes } = await (await schemaResponse).json();
    const nodeTypeName = Object.keys(nodeTypes).find(name =>
        nodeTypes[name].properties?.titleOverride?.ui?.inspector?.editorOptions?.module === 'seo_title'
    );
    expect(nodeTypeName).toBeDefined();

    const pages = [
        { publicUri: 'https://example.test/', properties: { title: 'Home' } },
        { publicUri: 'https://example.test/en/', properties: { title: 'English home' } },
        { publicUri: 'https://example.test/en/company/team', properties: { title: 'Team', uriPathSegment: 'team' } },
    ];
    await page.route(/\/finddocumentnodes\?/i, route => route.fulfill({
        json: pages.map(document => ({
            ...document, type: 'DocumentNode', nodeTypeName, identifier: document.publicUri,
            nodeContextPath: document.publicUri, previewUri: '/test-page-preview', language: 'en',
        })),
    }));
    await page.route('**/test-page-preview', route => route.fulfill({
        contentType: 'text/html', body: '<html><head><title>Preview</title></head><body>Page content</body></html>',
    }));
    const sentUrls: string[] = [];
    await page.route('**/api/v1/chat?**', route => {
        const { module, user_input } = route.request().postDataJSON();
        if (module === 'seo_title') {
            sentUrls.push(user_input.find((input: { identifier: string }) => input.identifier === 'url')?.value);
        }
        return route.fulfill({ json: { data: { message: { message: 'Generated title' } } } });
    });

    await page.getByText(/individual filters|individuelle Filter/i).click();
    await page.getByRole('button', { name: /Start generation|Generierung/i }).click();
    await expect.poll(() => [...sentUrls].sort()).toEqual(pages.map(document => document.publicUri).sort());
});
