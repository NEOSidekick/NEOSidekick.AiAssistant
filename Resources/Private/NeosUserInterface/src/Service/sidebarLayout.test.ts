import {describe, expect, it} from 'vitest';

import {
    DEFAULT_SIDEBAR_LAYOUT,
    loadSidebarLayout,
    resolveDraggedLayout,
    resolveDragPreview,
    resolveKeyboardLayout,
    saveSidebarLayout,
    SidebarLayout,
    sidebarWidthCss,
    snapSidebarWidth,
    toggleSidebarOpen,
} from './sidebarLayout';

const WINDOW = 1920;
const open = (width: SidebarLayout['width']): SidebarLayout => ({open: true, fullscreen: false, width});

function memoryStorage(initial: string | null = null) {
    let value = initial;
    return {
        getItem: () => value,
        setItem: (_key: string, next: string) => {
            value = next;
        },
        read: () => value,
    };
}

describe('snapSidebarWidth', () => {
    it('keeps a free width between the snap widths', () => {
        expect(snapSidebarWidth(440, WINDOW)).toBe(440);
    });

    it.each([
        [292, 302],
        [314, 302],
        [395, 402],
        [413, 402],
        [470, 482],
        [494, 482],
    ])('pulls %i onto the snap width %i', (width, snapped) => {
        expect(snapSidebarWidth(width, WINDOW)).toBe(snapped);
    });

    it('never goes below the 300 px frame', () => {
        expect(snapSidebarWidth(250, WINDOW)).toBe(302);
    });

    it('snaps to half of the window near it and stays there beyond it', () => {
        expect(snapSidebarWidth(WINDOW / 2 - 13, WINDOW)).toBe(WINDOW / 2 - 13);
        expect(snapSidebarWidth(WINDOW / 2 - 12, WINDOW)).toBe('half');
        expect(snapSidebarWidth(WINDOW / 2 + 200, WINDOW)).toBe('half');
    });

    it('rounds a free width to whole pixels', () => {
        expect(snapSidebarWidth(600.6, WINDOW)).toBe(601);
    });
});

describe('resolveDraggedLayout', () => {
    it('collapses below 200 px and keeps the width chosen before', () => {
        expect(resolveDraggedLayout(199, WINDOW, 482)).toEqual({open: false, fullscreen: false, width: 482});
        expect(resolveDraggedLayout(200, WINDOW, 482)).toEqual(open(302));
    });

    it('stays at half of the window up to three quarters of it', () => {
        expect(resolveDraggedLayout(WINDOW * 0.75, WINDOW, null)).toEqual(open('half'));
    });

    it('goes fullscreen beyond three quarters of the window and keeps the width chosen before', () => {
        expect(resolveDraggedLayout(WINDOW * 0.75 + 1, WINDOW, 402)).toEqual({open: true, fullscreen: true, width: 402});
    });

    it('opens a collapsed sidebar at the narrowest width once dragged past the collapse zone', () => {
        expect(resolveDraggedLayout(210, WINDOW, null)).toEqual(open(302));
    });

    it('leaves fullscreen at half of the window when dragged back', () => {
        expect(resolveDraggedLayout(WINDOW * 0.7, WINDOW, 402)).toEqual(open('half'));
    });
});

describe('toggleSidebarOpen', () => {
    it('collapses an open sidebar and opens it again at the width chosen before', () => {
        expect(toggleSidebarOpen(open(700))).toEqual({open: false, fullscreen: false, width: 700});
        expect(toggleSidebarOpen({open: false, fullscreen: false, width: 700})).toEqual(open(700));
    });

    it('collapses from fullscreen to the strip, and opens the strip at the width chosen before', () => {
        const collapsed = toggleSidebarOpen({open: true, fullscreen: true, width: 482});
        expect(collapsed).toEqual({open: false, fullscreen: false, width: 482});
        expect(toggleSidebarOpen(collapsed)).toEqual(open(482));
    });
});

describe('resolveKeyboardLayout', () => {
    it('widens with ArrowLeft and narrows with ArrowRight in 16 px steps', () => {
        expect(resolveKeyboardLayout('ArrowLeft', open(402), 402, WINDOW)).toEqual(open(418));
        expect(resolveKeyboardLayout('ArrowRight', open(402), 402, WINDOW)).toEqual(open(386));
    });

    it('stops at the narrowest width and at half of the window', () => {
        expect(resolveKeyboardLayout('ArrowRight', open(302), 302, WINDOW)).toEqual(open(302));
        expect(resolveKeyboardLayout('ArrowLeft', open(950), 950, WINDOW)).toEqual(open('half'));
    });

    it('jumps to the narrowest width with Home and to half of the window with End', () => {
        expect(resolveKeyboardLayout('Home', open('half'), 960, WINDOW)).toEqual(open(302));
        expect(resolveKeyboardLayout('End', open(302), 302, WINDOW)).toEqual(open('half'));
    });

    it('collapses with Enter and restores the width with the next Enter', () => {
        const collapsed = resolveKeyboardLayout('Enter', open(482), 482, WINDOW);
        expect(collapsed).toEqual({open: false, fullscreen: false, width: 482});
        expect(resolveKeyboardLayout('Enter', collapsed!, 40, WINDOW)).toEqual(open(482));
    });

    it('opens a collapsed sidebar with ArrowLeft and ignores ArrowRight', () => {
        const collapsed = {open: false, fullscreen: false, width: 402};
        expect(resolveKeyboardLayout('ArrowLeft', collapsed, 40, WINDOW)).toEqual(open(402));
        expect(resolveKeyboardLayout('ArrowRight', collapsed, 40, WINDOW)).toBeNull();
    });

    it('leaves fullscreen with ArrowRight or Enter and ignores ArrowLeft', () => {
        const fullscreen = {open: true, fullscreen: true, width: 402};
        expect(resolveKeyboardLayout('ArrowRight', fullscreen, WINDOW, WINDOW)).toEqual(open(402));
        expect(resolveKeyboardLayout('Enter', fullscreen, WINDOW, WINDOW)).toEqual(open(402));
        expect(resolveKeyboardLayout('ArrowLeft', fullscreen, WINDOW, WINDOW)).toBeNull();
    });
});

describe('sidebarWidthCss', () => {
    it('leaves the default widths to the stylesheet until a width is chosen', () => {
        expect(sidebarWidthCss(null)).toBeNull();
    });

    it('lets the browser clamp a px width, so a smaller window narrows it without losing it', () => {
        expect(sidebarWidthCss(482)).toBe('clamp(302px, 482px, 50vw)');
    });

    it('keeps half of the window on any window size', () => {
        expect(sidebarWidthCss('half')).toBe('50vw');
    });
});

describe('loadSidebarLayout and saveSidebarLayout', () => {
    it('opens the sidebar with the default width when nothing is stored', () => {
        expect(loadSidebarLayout(memoryStorage())).toEqual(DEFAULT_SIDEBAR_LAYOUT);
    });

    it('reads the layout stored before widths existed', () => {
        expect(loadSidebarLayout(memoryStorage('{"open":false,"fullscreen":true}'))).toEqual({open: false, fullscreen: true, width: null});
    });

    it('round-trips a px width and half of the window', () => {
        for (const width of [482, 'half'] as const) {
            const storage = memoryStorage();
            saveSidebarLayout(storage, open(width));
            expect(loadSidebarLayout(storage)).toEqual(open(width));
        }
    });

    it('stores no width while none is chosen', () => {
        const storage = memoryStorage();
        saveSidebarLayout(storage, DEFAULT_SIDEBAR_LAYOUT);
        expect(storage.read()).toBe('{"open":true,"fullscreen":false}');
    });

    it.each(['not json', '"a string"', '{"width":"wide"}', '{"width":-5}', '{"open":"yes"}'])(
        'falls back to the defaults for broken values: %s',
        (stored) => {
            const layout = loadSidebarLayout(memoryStorage(stored));
            expect(layout.width).toBeNull();
            expect(layout.open).toBe(true);
        },
    );

    it('keeps working when the storage refuses to write', () => {
        const storage = {setItem: () => {
            throw new Error('QuotaExceededError');
        }};
        expect(() => saveSidebarLayout(storage, open(402))).not.toThrow();
    });
});

describe('resolveDragPreview', () => {
    const collapsed: SidebarLayout = {open: false, fullscreen: false, width: 600};
    const fullscreen: SidebarLayout = {open: true, fullscreen: true, width: 600};

    it('shows no stretch and no hint inside the open range', () => {
        expect(resolveDragPreview(700, WINDOW, open(402))).toEqual({
            layout: open(700),
            stretchedWidth: null,
            hint: null,
            progress: null,
            thresholdWidth: null,
        });
    });

    it('stretches past half of the window and points to fullscreen', () => {
        // 1200 is 240 px past half (960); the edge shows 30 % of that.
        expect(resolveDragPreview(1200, WINDOW, open(402))).toEqual({
            layout: open('half'),
            stretchedWidth: 1032,
            hint: 'keepDraggingForFullscreen',
            progress: 0.5,
            thresholdWidth: 1440,
        });
    });

    it('says to release once the drag has reached fullscreen', () => {
        expect(resolveDragPreview(1500, WINDOW, open(402))).toMatchObject({
            layout: {open: true, fullscreen: true, width: 402},
            stretchedWidth: null,
            hint: 'releaseForFullscreen',
            progress: null,
            thresholdWidth: 1440,
        });
    });

    it('stretches below the narrowest width and points to collapsing', () => {
        // 251 is 51 px below 302; the edge shows 30 % of that.
        expect(resolveDragPreview(251, WINDOW, open(402))).toEqual({
            layout: open(302),
            stretchedWidth: 287,
            hint: 'keepDraggingToCollapse',
            progress: 0.5,
            thresholdWidth: 200,
        });
    });

    it('says to release once the drag has reached collapsing', () => {
        expect(resolveDragPreview(150, WINDOW, open(402))).toMatchObject({
            layout: {open: false, fullscreen: false, width: 402},
            stretchedWidth: null,
            hint: 'releaseToCollapse',
            thresholdWidth: 200,
        });
    });

    it('gives no collapse hint to a drag out of the strip, but still stretches', () => {
        expect(resolveDragPreview(150, WINDOW, collapsed)).toMatchObject({hint: null, thresholdWidth: null});
        expect(resolveDragPreview(251, WINDOW, collapsed)).toMatchObject({stretchedWidth: 287, hint: null, progress: null});
    });

    it('gives no fullscreen hint to a drag out of fullscreen, but still stretches', () => {
        expect(resolveDragPreview(1500, WINDOW, fullscreen)).toMatchObject({hint: null, thresholdWidth: null});
        expect(resolveDragPreview(1200, WINDOW, fullscreen)).toMatchObject({stretchedWidth: 1032, hint: null, progress: null});
    });

    it('gives a collapse hint to a drag out of fullscreen', () => {
        expect(resolveDragPreview(150, WINDOW, fullscreen)).toMatchObject({hint: 'releaseToCollapse'});
    });
});
