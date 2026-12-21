import { test, expect, Page } from '@playwright/test';

// Leave room for the editor even while the assistant stretches past half the window.
const WINDOW_WIDTH = 2400;

test.use({ storageState: 'tests/.auth/admin.json', viewport: { width: WINDOW_WIDTH, height: 1080 } });

const sidebar = (page: Page) => page.locator('.neosidekick_sideBar');
const handle = (page: Page) => page.locator('.neosidekick_sideBar__resizeHandle');
const wrapper = (page: Page) => page.locator('.neosidekick_appWrapper');

async function sidebarWidth(page: Page): Promise<number> {
    return sidebar(page).evaluate((element) => Math.round(element.getBoundingClientRect().width));
}

async function storedLayout(page: Page): Promise<Record<string, unknown>> {
    return page.evaluate(() => JSON.parse(localStorage.getItem('NEOSidekick') ?? '{}'));
}

/**
 * Drags the sidebar's edge so the sidebar ends up `targetWidth` wide. The pointer crosses the
 * content canvas or the assistant frame on the way, which must not swallow the drag.
 */
async function dragEdgeTo(page: Page, targetWidth: number): Promise<void> {
    const moveTo = await grabEdge(page);
    await moveTo(targetWidth);
    await page.mouse.up();
}

/** Presses the pointer on the edge; the returned function moves the edge without releasing it. */
async function grabEdge(page: Page): Promise<(targetWidth: number) => Promise<void>> {
    const box = await handle(page).boundingBox();
    if (box === null) {
        throw new Error('The resize handle is not visible');
    }

    const startX = box.x + box.width / 2;
    const y = box.y + 400;
    const grabOffset = WINDOW_WIDTH - startX - (await sidebarWidth(page));

    await page.mouse.move(startX, y);
    await page.mouse.down();
    return (targetWidth) => page.mouse.move(WINDOW_WIDTH - targetWidth - grabOffset, y, { steps: 12 });
}

const dragLabel = (page: Page) => page.locator('.neosidekick_dragHint__label');
const dragTarget = (page: Page) => page.locator('.neosidekick_dragHint__target');

test.describe('Chat sidebar resizing', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('/neos');
        await page.evaluate(() => localStorage.removeItem('NEOSidekick'));
        await page.reload();
        await expect(handle(page)).toBeAttached({ timeout: 30_000 });
    });

    test('a dragged width survives a reload', async ({ page }) => {
        expect(await sidebarWidth(page)).toBe(402);

        await dragEdgeTo(page, 700);

        expect(await sidebarWidth(page)).toBe(700);
        expect(await storedLayout(page)).toMatchObject({ open: true, fullscreen: false, width: 700 });

        await page.reload();
        await expect(handle(page)).toBeAttached({ timeout: 30_000 });
        expect(await sidebarWidth(page)).toBe(700);
    });

    test('a wide Neos editor leaves the whole assistant panel inside the window', async ({ page }) => {
        await dragEdgeTo(page, 853);
        await page.addStyleTag({ content: '#neos-application { min-width: 1094px; }' });
        await page.setViewportSize({ width: 1783, height: 1080 });

        await expect.poll(() => sidebarWidth(page)).toBe(689);
        await expect(page.locator('.neosidekick_sideBar__frameButtons')).toBeInViewport({ ratio: 1 });
        await expect(page.locator('#neosidekickAssistant')).toBeInViewport({ ratio: 1 });

        await page.setViewportSize({ width: 2100, height: 1080 });
        await expect.poll(() => sidebarWidth(page)).toBe(853);
    });

    test('snaps to the optimised widths and to half of the window', async ({ page }) => {
        await dragEdgeTo(page, 490);
        expect(await sidebarWidth(page)).toBe(482);

        await dragEdgeTo(page, WINDOW_WIDTH / 2 + 140);
        await expect.poll(() => sidebarWidth(page)).toBe(WINDOW_WIDTH / 2);
        expect(await storedLayout(page)).toMatchObject({ width: 'half' });
    });

    test('collapses when dragged narrow and opens again when the strip is dragged', async ({ page }) => {
        await dragEdgeTo(page, 150);
        await expect(wrapper(page)).not.toHaveClass(/sidebar-open/);
        expect(await sidebarWidth(page)).toBe(40);

        await dragEdgeTo(page, 450);
        await expect(wrapper(page)).toHaveClass(/sidebar-open/);
        expect(await sidebarWidth(page)).toBe(450);
    });

    test('goes fullscreen when dragged far and comes back when dragged out again', async ({ page }) => {
        await dragEdgeTo(page, WINDOW_WIDTH * 0.8);
        await expect(wrapper(page)).toHaveClass(/sidebar-fullscreen/);

        await dragEdgeTo(page, 600);
        await expect(wrapper(page)).not.toHaveClass(/sidebar-fullscreen/);
        expect(await sidebarWidth(page)).toBe(600);
    });

    test('past half the edge stretches, points to fullscreen and settles back on half', async ({ page }) => {
        const moveTo = await grabEdge(page);

        await moveTo(WINDOW_WIDTH / 2 + 240);
        // 240 px past half, the edge follows at 30 %.
        expect(await sidebarWidth(page)).toBe(WINDOW_WIDTH / 2 + 72);
        await expect(dragLabel(page)).toHaveText(/full screen|Vollbild/);
        await expect(dragTarget(page)).toHaveCSS('left', `${WINDOW_WIDTH * 0.25}px`);

        await moveTo(WINDOW_WIDTH * 0.8);
        await expect(wrapper(page)).toHaveClass(/sidebar-fullscreen/);
        await expect(dragLabel(page)).toHaveText(/Release for full screen|Loslassen für Vollbild/);

        await moveTo(WINDOW_WIDTH / 2 + 240);
        await page.mouse.up();
        await expect(dragLabel(page)).toHaveCount(0);
        await expect(wrapper(page)).not.toHaveClass(/sidebar-fullscreen/);
        await expect.poll(() => sidebarWidth(page)).toBe(WINDOW_WIDTH / 2);
        expect(await storedLayout(page)).toMatchObject({ width: 'half' });
    });

    test('below 300 px the edge stretches, points to collapsing and settles back', async ({ page }) => {
        const moveTo = await grabEdge(page);

        await moveTo(251);
        expect(await sidebarWidth(page)).toBe(287);
        await expect(dragLabel(page)).toHaveText(/collapse|Einklappen/);
        await expect(dragTarget(page)).toHaveCSS('left', `${WINDOW_WIDTH - 200}px`);

        await page.mouse.up();
        await expect(dragLabel(page)).toHaveCount(0);
        await expect.poll(() => sidebarWidth(page)).toBe(302);
        await expect(wrapper(page)).toHaveClass(/sidebar-open/);
    });

    test('a double-click resets to the default width', async ({ page }) => {
        await dragEdgeTo(page, 700);
        await handle(page).dblclick();

        expect(await sidebarWidth(page)).toBe(402);
        expect(await storedLayout(page)).not.toHaveProperty('width');
    });

    test('the arrow keys move the focused edge', async ({ page }) => {
        // The assistant takes the focus once its frame has loaded.
        await expect(page.locator('.neosidekick_sideBar .nsk-boot:not(.nsk-boot--done)')).toHaveCount(0, { timeout: 30_000 });
        await page.waitForTimeout(1000);
        await handle(page).focus();
        await expect(handle(page)).toBeFocused();
        await page.keyboard.press('ArrowLeft');
        expect(await sidebarWidth(page)).toBe(418);

        await page.keyboard.press('Home');
        expect(await sidebarWidth(page)).toBe(302);
        await expect(handle(page)).toHaveAttribute('aria-valuenow', '302');
    });
});

test('the publish action cannot intercept inspector clicks below the toolbar', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/neos');
    await expect(wrapper(page)).toHaveClass(/sidebar-open/);
    const publish = page.locator('#neos-PublishDropDown-Publish');
    await expect(publish).toBeVisible();
    await page.evaluate(() => document.fonts.ready);

    // Reproduce the German label with a pending change, without saving or publishing content.
    const overlapsInspector = await publish.evaluate(button => {
        button.textContent = 'Nach Public live workspace veröffentlichen 1';
        button.style.maxWidth = '284px';
        const { left, width, bottom } = button.getBoundingClientRect();
        // Hit-test the row of inspector tabs. Never click an actual publish button.
        return button.contains(document.elementFromPoint(left + width / 2, bottom + 20));
    });
    expect(overlapsInspector).toBe(false);
});
