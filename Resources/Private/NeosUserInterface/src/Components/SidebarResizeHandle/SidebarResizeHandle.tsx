import React from "react";
import {
    DEFAULT_SIDEBAR_LAYOUT,
    MIN_SIDEBAR_WIDTH,
    isSidebarKey,
    resolveDraggedLayout,
    resolveKeyboardLayout,
    SidebarLayout,
} from "../../Service/sidebarLayout";

interface SidebarResizeHandleProps {
    layout: SidebarLayout;
    /** Shows a layout. `persist` is false while a drag is under way. */
    onLayoutChange: (layout: SidebarLayout, persist: boolean) => void;
    label: string;
    hint: string;
}

interface Drag {
    pointerId: number;
    /** Distance between the pointer and the sidebar's edge when the drag started. */
    grabOffset: number;
    startLayout: SidebarLayout;
    lastLayout: SidebarLayout | null;
}

/** Set on the document while the edge is dragged: the iframes would swallow the pointer. */
const RESIZING_CLASS_NAME = 'neosidekick--resizing';

/**
 * The left edge of the assistant sidebar: drag it to choose the width, double-click it to go
 * back to the default width, or focus it and use the arrow keys, Home, End and Enter.
 */
export default function SidebarResizeHandle({layout, onLayoutChange, label, hint}: SidebarResizeHandleProps) {
    const dragReference = React.useRef<Drag | null>(null);
    const [currentWidth, setCurrentWidth] = React.useState<number | null>(null);
    const handleReference = React.useRef<HTMLDivElement>(null);

    const measureSidebarWidth = (): number =>
        handleReference.current?.parentElement?.getBoundingClientRect().width ?? MIN_SIDEBAR_WIDTH;
    const windowWidth = (): number => document.documentElement.clientWidth;

    // aria-valuenow must follow the width however it changed (drag, buttons, window size).
    React.useLayoutEffect(() => {
        setCurrentWidth(Math.round(measureSidebarWidth()));
    });

    React.useEffect(() => () => document.documentElement.classList.remove(RESIZING_CLASS_NAME), []);

    const onPointerDown = (event: React.PointerEvent<HTMLDivElement>) => {
        if (event.button !== 0) {
            return;
        }

        event.preventDefault();
        event.currentTarget.setPointerCapture(event.pointerId);
        dragReference.current = {
            pointerId: event.pointerId,
            grabOffset: windowWidth() - event.clientX - measureSidebarWidth(),
            startLayout: layout,
            lastLayout: null,
        };
        document.documentElement.classList.add(RESIZING_CLASS_NAME);
    };

    const onPointerMove = (event: React.PointerEvent<HTMLDivElement>) => {
        const drag = dragReference.current;
        if (drag === null || drag.pointerId !== event.pointerId) {
            return;
        }

        const proposedWidth = windowWidth() - event.clientX - drag.grabOffset;
        drag.lastLayout = resolveDraggedLayout(proposedWidth, windowWidth(), drag.startLayout.width);
        onLayoutChange(drag.lastLayout, false);
    };

    const endDrag = (event: React.PointerEvent<HTMLDivElement>) => {
        const drag = dragReference.current;
        if (drag === null || drag.pointerId !== event.pointerId) {
            return;
        }

        dragReference.current = null;
        document.documentElement.classList.remove(RESIZING_CLASS_NAME);
        // A click without a move changes nothing.
        if (drag.lastLayout !== null) {
            onLayoutChange(drag.lastLayout, true);
        }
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

    return <div
        ref={handleReference}
        className="neosidekick_sideBar__resizeHandle"
        role="separator"
        aria-orientation="vertical"
        aria-label={label}
        aria-valuemin={MIN_SIDEBAR_WIDTH}
        aria-valuemax={Math.round(windowWidth() / 2)}
        aria-valuenow={currentWidth ?? undefined}
        title={hint}
        tabIndex={0}
        onPointerDown={onPointerDown}
        onPointerMove={onPointerMove}
        onPointerUp={endDrag}
        onPointerCancel={endDrag}
        onLostPointerCapture={endDrag}
        onDoubleClick={() => onLayoutChange(DEFAULT_SIDEBAR_LAYOUT, true)}
        onKeyDown={onKeyDown}
    />;
}
