/**
 * Layout of the assistant sidebar: open, collapsed to its strip, or fullscreen, and the width
 * the editor chose by dragging its left edge.
 *
 * All widths are widths of the sidebar column, so they include its 2 px left border: a
 * 302 px column holds a 300 px assistant frame.
 */

/** The chosen width: a column width in px, or half of the window. */
export type SidebarWidth = number | 'half';

export interface SidebarLayout {
    open: boolean;
    fullscreen: boolean;
    /** null: no width chosen yet, the stylesheet's defaults for the window size apply. */
    width: SidebarWidth | null;
}

export const DEFAULT_SIDEBAR_LAYOUT: SidebarLayout = {open: true, fullscreen: false, width: null};

/** The narrowest open sidebar: a 300 px frame. */
export const MIN_SIDEBAR_WIDTH = 302;
/** The frame widths the assistant is laid out for (300, 400 and 480 px), plus half the window. */
export const SNAP_SIDEBAR_WIDTHS = [302, 402, 482];
/** A drag that ends this close to a snap width lands on it. */
export const SNAP_DISTANCE = 12;
/** Dragged narrower than this, the sidebar collapses to its strip. */
export const COLLAPSE_BELOW_WIDTH = 200;
/** Dragged wider than this share of the window, the sidebar goes fullscreen. */
export const FULLSCREEN_ABOVE_SHARE = 0.75;
/** One arrow key press moves the edge this far. */
export const KEYBOARD_STEP = 16;
/**
 * Between the widest width and fullscreen, and between the narrowest width and collapsing,
 * the edge follows the pointer at this share of its speed: it gives, so the editor sees that
 * dragging on does something, but a release there keeps the widest or narrowest width.
 */
export const STRETCH_FACTOR = 0.3;

const STORAGE_KEY = 'NEOSidekick';

/**
 * The layout a drag shows when the edge is at `proposedWidth` from the right of the window.
 * Collapsing and fullscreen keep the width chosen before, so the buttons bring it back.
 */
export function resolveDraggedLayout(proposedWidth: number, windowWidth: number, previousWidth: SidebarWidth | null): SidebarLayout {
    if (proposedWidth < COLLAPSE_BELOW_WIDTH) {
        return {open: false, fullscreen: false, width: previousWidth};
    }

    if (proposedWidth > windowWidth * FULLSCREEN_ABOVE_SHARE) {
        return {open: true, fullscreen: true, width: previousWidth};
    }

    return {open: true, fullscreen: false, width: snapSidebarWidth(proposedWidth, windowWidth)};
}

/** What the label at the pointer says while the edge is dragged past the open range. */
export type DragHint = 'keepDraggingForFullscreen' | 'releaseForFullscreen' | 'keepDraggingToCollapse' | 'releaseToCollapse';

export interface DragPreview {
    /** The layout a release now commits. */
    layout: SidebarLayout;
    /** The column width shown while the edge is stretched past the open range; null: the layout's own width. */
    stretchedWidth: number | null;
    hint: DragHint | null;
    /** How far the stretch has come towards fullscreen or collapsing, from 0 to 1. */
    progress: number | null;
    /** The edge position, as a sidebar width, at which the hinted switch happens. */
    thresholdWidth: number | null;
}

/**
 * What a drag shows when the edge is at `proposedWidth`: the layout, plus the stretch and the
 * hint that tell the editor that dragging on leads to fullscreen or collapses the sidebar.
 * A drag that started fullscreen or collapsed gets no hint towards the state it came from.
 */
export function resolveDragPreview(proposedWidth: number, windowWidth: number, startLayout: SidebarLayout): DragPreview {
    const layout = resolveDraggedLayout(proposedWidth, windowWidth, startLayout.width);
    const halfWidth = windowWidth / 2;
    const fullscreenWidth = windowWidth * FULLSCREEN_ABOVE_SHARE;
    const fullscreenHints = !(startLayout.open && startLayout.fullscreen);
    const collapseHints = startLayout.open;
    const preview = (stretchedWidth: number | null, hint: DragHint | null, progress: number | null, thresholdWidth: number): DragPreview =>
        hint === null
            ? {layout, stretchedWidth, hint: null, progress: null, thresholdWidth: null}
            : {layout, stretchedWidth, hint, progress, thresholdWidth};

    if (!layout.open) {
        return preview(null, collapseHints ? 'releaseToCollapse' : null, null, COLLAPSE_BELOW_WIDTH);
    }

    if (layout.fullscreen) {
        return preview(null, fullscreenHints ? 'releaseForFullscreen' : null, null, fullscreenWidth);
    }

    if (proposedWidth > halfWidth) {
        const stretch = proposedWidth - halfWidth;
        return preview(
            Math.round(halfWidth + stretch * STRETCH_FACTOR),
            fullscreenHints ? 'keepDraggingForFullscreen' : null,
            stretch / (fullscreenWidth - halfWidth),
            fullscreenWidth,
        );
    }

    if (proposedWidth < MIN_SIDEBAR_WIDTH) {
        const stretch = MIN_SIDEBAR_WIDTH - proposedWidth;
        return preview(
            Math.round(MIN_SIDEBAR_WIDTH - stretch * STRETCH_FACTOR),
            collapseHints ? 'keepDraggingToCollapse' : null,
            stretch / (MIN_SIDEBAR_WIDTH - COLLAPSE_BELOW_WIDTH),
            COLLAPSE_BELOW_WIDTH,
        );
    }

    return {layout, stretchedWidth: null, hint: null, progress: null, thresholdWidth: null};
}

/** Clamps a dragged width to the open range and pulls it onto a nearby snap width. */
export function snapSidebarWidth(width: number, windowWidth: number): SidebarWidth {
    if (width >= windowWidth / 2 - SNAP_DISTANCE) {
        return 'half';
    }

    const snapWidth = SNAP_SIDEBAR_WIDTHS.find((candidate) => Math.abs(width - candidate) <= SNAP_DISTANCE);
    if (snapWidth !== undefined) {
        return snapWidth;
    }

    return Math.round(Math.max(width, MIN_SIDEBAR_WIDTH));
}

export type SidebarKey = 'ArrowLeft' | 'ArrowRight' | 'Home' | 'End' | 'Enter';

export function isSidebarKey(key: string): key is SidebarKey {
    return key === 'ArrowLeft' || key === 'ArrowRight' || key === 'Home' || key === 'End' || key === 'Enter';
}

/**
 * The layout after the collapse button: an open sidebar collapses to its strip, also from
 * fullscreen, and the strip opens it again at the width chosen before. Collapsing leaves
 * fullscreen, as dragging the edge to the right does; a fullscreen strip would cover the window.
 */
export function toggleSidebarOpen(layout: SidebarLayout): SidebarLayout {
    return {...layout, open: !layout.open, fullscreen: false};
}

/**
 * The layout after a key press on the focused edge, following the window splitter pattern:
 * the arrows move the edge (left widens), Home and End jump to the narrowest and widest
 * width, Enter collapses an open sidebar and restores a collapsed one. null: nothing changes.
 */
export function resolveKeyboardLayout(key: SidebarKey, layout: SidebarLayout, currentWidth: number, windowWidth: number): SidebarLayout | null {
    const open = (width: SidebarWidth | null): SidebarLayout => ({open: true, fullscreen: false, width});

    switch (key) {
        case 'Enter':
            if (!layout.open) {
                return {...layout, open: true};
            }
            return layout.fullscreen ? {...layout, fullscreen: false} : {...layout, open: false};
        case 'Home':
            return open(MIN_SIDEBAR_WIDTH);
        case 'End':
            return open('half');
        case 'ArrowLeft':
            if (!layout.open) {
                return {...layout, open: true};
            }
            if (layout.fullscreen) {
                return null;
            }
            return open(stepSidebarWidth(currentWidth + KEYBOARD_STEP, windowWidth));
        case 'ArrowRight':
            if (!layout.open) {
                return null;
            }
            if (layout.fullscreen) {
                return {...layout, fullscreen: false};
            }
            return open(stepSidebarWidth(currentWidth - KEYBOARD_STEP, windowWidth));
    }
}

function stepSidebarWidth(width: number, windowWidth: number): SidebarWidth {
    if (width >= windowWidth / 2) {
        return 'half';
    }

    return Math.round(Math.max(width, MIN_SIDEBAR_WIDTH));
}

/**
 * The CSS width of the open sidebar for a chosen width. A px width is clamped by the browser,
 * so a smaller window narrows it without losing the choice. null: no width chosen.
 */
export function sidebarWidthCss(width: SidebarWidth | null): string | null {
    if (width === null) {
        return null;
    }

    return width === 'half' ? '50vw' : `clamp(${MIN_SIDEBAR_WIDTH}px, ${width}px, 50vw)`;
}

export function loadSidebarLayout(storage: Pick<Storage, 'getItem'>): SidebarLayout {
    let stored: unknown;
    try {
        stored = JSON.parse(storage.getItem(STORAGE_KEY) ?? 'null');
    } catch {
        return DEFAULT_SIDEBAR_LAYOUT;
    }

    if (typeof stored !== 'object' || stored === null) {
        return DEFAULT_SIDEBAR_LAYOUT;
    }

    const {open, fullscreen, width} = stored as Record<string, unknown>;

    return {
        open: typeof open === 'boolean' ? open : DEFAULT_SIDEBAR_LAYOUT.open,
        fullscreen: typeof fullscreen === 'boolean' ? fullscreen : DEFAULT_SIDEBAR_LAYOUT.fullscreen,
        width: width === 'half' || (typeof width === 'number' && Number.isFinite(width) && width > 0) ? width : null,
    };
}

export function saveSidebarLayout(storage: Pick<Storage, 'setItem'>, layout: SidebarLayout): void {
    const stored: Record<string, unknown> = {open: layout.open, fullscreen: layout.fullscreen};
    if (layout.width !== null) {
        stored.width = layout.width;
    }

    try {
        storage.setItem(STORAGE_KEY, JSON.stringify(stored));
    } catch {
        // Storage full or blocked: the layout still applies until the next reload.
    }
}
