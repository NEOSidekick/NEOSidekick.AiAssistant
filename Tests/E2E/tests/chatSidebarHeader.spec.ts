import { test, expect, Page } from '@playwright/test';

test.use({ storageState: 'tests/.auth/admin.json', viewport: { width: 1920, height: 1080 } });

// The assistant draws the sidebar's header row inside its frame and keeps the right 64 px of it
// free; the plugin lays only fullscreen and collapse over that corner.
const frame = (page: Page) => page.locator('.neosidekick_sideBar__frame');
const frameButtons = (page: Page) => page.locator('.neosidekick_sideBar__frameButtons');
const title = (page: Page) => page.locator('.neosidekick_sideBar__title');
const wrapper = (page: Page) => page.locator('.neosidekick_appWrapper');

async function box(page: Page, locator: ReturnType<Page['locator']>) {
    const rectangle = await locator.boundingBox();
    if (rectangle === null) {
        throw new Error('Not visible');
    }
    return rectangle;
}

test.describe('Chat sidebar header', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('/neos');
        await page.evaluate(() => localStorage.removeItem('NEOSidekick'));
        await page.reload();
        await expect(frameButtons(page)).toBeVisible({ timeout: 30_000 });
    });

    test('the open sidebar has no title row; fullscreen and collapse lie over the frame\'s top-right corner', async ({ page }) => {
        await expect(title(page)).toHaveCount(0);
        await expect(frameButtons(page).locator('button')).toHaveCount(2);

        const frameBox = await box(page, frame(page));
        const buttonsBox = await box(page, frameButtons(page));
        expect(buttonsBox.y).toBe(frameBox.y);
        expect(buttonsBox.x + buttonsBox.width).toBe(frameBox.x + frameBox.width);
        expect(buttonsBox.height).toBe(40);
        expect(buttonsBox.width).toBe(64);
    });

    test('fullscreen keeps both buttons, and collapsing from there goes straight to the vertical title strip', async ({ page }) => {
        await frameButtons(page).locator('button').first().click();
        await expect(wrapper(page)).toHaveClass(/sidebar-fullscreen/);
        await expect(frameButtons(page).locator('button')).toHaveCount(2);

        await frameButtons(page).locator('button').last().click();
        await expect(wrapper(page)).not.toHaveClass(/sidebar-open/);
        await expect(wrapper(page)).not.toHaveClass(/sidebar-fullscreen/);
        await expect(frameButtons(page)).toHaveCount(0);
        await expect(title(page)).toContainText('NEOSidekick');
        await expect(title(page).locator('button')).toHaveCount(1);
        expect(await page.locator('.neosidekick_sideBar').evaluate((element) => Math.round(element.getBoundingClientRect().width))).toBe(40);

        await title(page).locator('button').click();
        await expect(wrapper(page)).toHaveClass(/sidebar-open/);
        await expect(wrapper(page)).not.toHaveClass(/sidebar-fullscreen/);
    });
});
