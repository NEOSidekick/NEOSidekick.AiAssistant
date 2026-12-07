import React from "react";
import {Icon} from "@neos-project/react-ui-components";
import {
    DEFAULT_SIDEBAR_LAYOUT,
    DragHint,
    DragPreview,
    MIN_SIDEBAR_WIDTH,
    isSidebarKey,
    resolveDragPreview,
    resolveKeyboardLayout,
    SidebarLayout,
} from "../../Service/sidebarLayout";

export interface SidebarResizeHandleLabels {
    handle: string;
    handleHint: string;
    hints: Record<DragHint, string>;
    fullscreenTarget: string;
    collapseTarget: string;
}

interface SidebarResizeHandleProps {
    layout: SidebarLayout;
    /**
     * Shows a layout. `persist` is false while a drag is under way. `stretchedWidth` is the
     * column width to show instead of the layout's own one while the edge is stretched.
     */
    onLayoutChange: (layout: SidebarLayout, persist: boolean, stretchedWidth?: number | null) => void;
    labels: SidebarResizeHandleLabels;
}

interface Drag {
    pointerId: number;
    /** Distance between the pointer and the sidebar's edge when the drag started. */
    grabOffset: number;
    startLayout: SidebarLayout;
    lastPreview: DragPreview | null;
}

interface PointerHint {
    preview: DragPreview;
    x: number;
    y: number;
}

/** Set on the document while the edge is dragged: the iframes would swallow the pointer. */
const RESIZING_CLASS_NAME = 'neosidekick--resizing';
/** Set for a moment after a release from a stretch, so the edge glides back instead of jumping. */
const SETTLING_CLASS_NAME = 'neosidekick--settling';
const SETTLING_DURATION = 200;
/** Closer than this to the window's left border, the label goes right of the pointer. */
const HINT_FLIP_DISTANCE = 320;

/**
 * The left edge of the assistant sidebar: drag it to choose the width, double-click it to go
 * back to the default width, or focus it and use the arrow keys, Home, End and Enter.
 *
 * Past the open range the edge stretches, a dashed line marks where the sidebar goes
 * fullscreen or collapses, and a label at the pointer says what a release does.
 */
export default function SidebarResizeHandle({layout, onLayoutChange, labels}: SidebarResizeHandleProps) {
    const dragReference = React.useRef<Drag | null>(null);
    const settlingTimeout = React.useRef<number | undefined>(undefined);
    const [currentWidth, setCurrentWidth] = React.useState<number | null>(null);
    const [pointerHint, setPointerHint] = React.useState<PointerHint | null>(null);
    const handleReference = React.useRef<HTMLDivElement>(null);

    const measureSidebarWidth = (): number =>
        handleReference.current?.parentElement?.getBoundingClientRect().width ?? MIN_SIDEBAR_WIDTH;
    const windowWidth = (): number => document.documentElement.clientWidth;

    // aria-valuenow must follow the width however it changed (drag, buttons, window size).
    React.useLayoutEffect(() => {
        setCurrentWidth(Math.round(measureSidebarWidth()));
    });

    React.useEffect(() => () => {
        document.documentElement.classList.remove(RESIZING_CLASS_NAME, SETTLING_CLASS_NAME);
        window.clearTimeout(settlingTimeout.current);
    }, []);

    const onPointerDown = (event: React.PointerEvent<HTMLDivElement>) => {
        if (event.button !== 0) {
            return;
        }

        event.preventDefault();
        event.currentTarget.setPointerCapture(event.pointerId);
        window.clearTimeout(settlingTimeout.current);
        document.documentElement.classList.remove(SETTLING_CLASS_NAME);
        dragReference.current = {
            pointerId: event.pointerId,
            grabOffset: windowWidth() - event.clientX - measureSidebarWidth(),
            startLayout: layout,
            lastPreview: null,
        };
        document.documentElement.classList.add(RESIZING_CLASS_NAME);
    };

    const onPointerMove = (event: React.PointerEvent<HTMLDivElement>) => {
        const drag = dragReference.current;
        if (drag === null || drag.pointerId !== event.pointerId) {
            return;
        }

        const proposedWidth = windowWidth() - event.clientX - drag.grabOffset;
        const preview = resolveDragPreview(proposedWidth, windowWidth(), drag.startLayout);
        drag.lastPreview = preview;
        setPointerHint(preview.hint === null ? null : {preview, x: event.clientX, y: event.clientY});
        onLayoutChange(preview.layout, false, preview.stretchedWidth);
    };

    const endDrag = (event: React.PointerEvent<HTMLDivElement>) => {
        const drag = dragReference.current;
        if (drag === null || drag.pointerId !== event.pointerId) {
            return;
        }

        dragReference.current = null;
        setPointerHint(null);
        document.documentElement.classList.remove(RESIZING_CLASS_NAME);
        // A click without a move changes nothing.
        if (drag.lastPreview === null) {
            return;
        }

        if (drag.lastPreview.stretchedWidth !== null) {
            document.documentElement.classList.add(SETTLING_CLASS_NAME);
            settlingTimeout.current = window.setTimeout(
                () => document.documentElement.classList.remove(SETTLING_CLASS_NAME),
                SETTLING_DURATION,
            );
        }
        onLayoutChange(drag.lastPreview.layout, true, null);
    };

    const onKeyDown = (event: React.KeyboardEvent<HTMLDivElement>) => {
        if (!isSidebarKey(event.key)) {
            return;
        }

        const nextLayout = resolveKeyboardLayout(event.key, layout, measureSidebarWidth(), windowWidth());
        event.preventDefault();
        if (nextLayout !== null) {
            onLayoutChange(nextLayout, true);
        }
    };

    return <>
        <div
            ref={handleReference}
            className="neosidekick_sideBar__resizeHandle"
            role="separator"
            aria-orientation="vertical"
            aria-label={labels.handle}
            aria-valuemin={MIN_SIDEBAR_WIDTH}
            aria-valuemax={Math.round(windowWidth() / 2)}
            aria-valuenow={currentWidth ?? undefined}
            title={labels.handleHint}
            tabIndex={0}
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={endDrag}
            onPointerCancel={endDrag}
            onLostPointerCapture={endDrag}
            onDoubleClick={() => onLayoutChange(DEFAULT_SIDEBAR_LAYOUT, true)}
            onKeyDown={onKeyDown}
        />
        {pointerHint && <DragHintOverlay hint={pointerHint} windowWidth={windowWidth()} labels={labels}/>}
    </>;
}

function DragHintOverlay({hint: {preview, x, y}, windowWidth, labels}: {hint: PointerHint, windowWidth: number, labels: SidebarResizeHandleLabels}) {
    const towardsFullscreen = preview.hint === 'keepDraggingForFullscreen' || preview.hint === 'releaseForFullscreen';
    const reached = preview.hint === 'releaseForFullscreen' || preview.hint === 'releaseToCollapse';
    const flipped = x < HINT_FLIP_DISTANCE;

    return <div className="neosidekick_dragHint" aria-hidden="true">
        {preview.thresholdWidth !== null && <div
            className={`neosidekick_dragHint__target ${reached ? 'neosidekick_dragHint__target--reached' : ''}`}
            style={{left: windowWidth - preview.thresholdWidth}}
        >
            <span className="neosidekick_dragHint__targetLabel">
                <Icon icon={towardsFullscreen ? 'expand' : 'chevron-circle-right'}/>
                {towardsFullscreen ? labels.fullscreenTarget : labels.collapseTarget}
            </span>
        </div>}
        <div
            className={`neosidekick_dragHint__label ${flipped ? 'neosidekick_dragHint__label--right' : ''}`}
            style={{left: x, top: y}}
        >
            {labels.hints[preview.hint as DragHint]}
            {preview.progress !== null && <span className="neosidekick_dragHint__progress">
                <span style={{width: `${Math.round(Math.min(preview.progress, 1) * 100)}%`}}/>
            </span>}
        </div>
    </div>;
}
