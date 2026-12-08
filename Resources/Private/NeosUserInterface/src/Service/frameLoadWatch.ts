/**
 * Watches one load of the assistant frame for the placeholder the plugin paints over it.
 *
 * The frame is cross-origin, so its `load` event is all the plugin can observe:
 *  - `loading`: no `load` yet. The placeholder covers the frame.
 *  - `loaded`:  `load` fired - document, bundle and stylesheet are in. The placeholder
 *               fades out and the frame shows through.
 *  - `failed`:  no `load` within the timeout (a hanging backend or connection). The
 *               placeholder turns into an error with a retry.
 *
 * `load` also fires for a document the browser refused or that answered with an error
 * page, so `loaded` means "the frame has something to show", not "the assistant works";
 * the assistant reports its own errors inside the frame.
 */

export type FrameLoadPhase = 'loading' | 'loaded' | 'failed';

/**
 * Counted from the moment the placeholder appears, so it includes the embed-token fetch
 * (bounded at 6 s, EMBED_TOKEN_FETCH_TIMEOUT_MS) that precedes the frame's request.
 */
export const FRAME_LOAD_FAILURE_TIMEOUT_MS = 20000;

export interface FrameLoadWatchOptions {
    onPhaseChange: (phase: FrameLoadPhase) => void;
    timeoutMs?: number;
    setTimer?: (callback: () => void, delayMs: number) => unknown;
    clearTimer?: (handle: unknown) => void;
}

export interface FrameLoadWatch {
    /** Begins (or, after a retry, begins again) waiting for the frame. */
    start: () => void;
    /** The frame's `load` event. Wins over an earlier `failed`: a late frame is still shown. */
    markLoaded: () => void;
    /** Drops the pending timeout, e.g. when the component unmounts. */
    stop: () => void;
    getPhase: () => FrameLoadPhase;
}

export const createFrameLoadWatch = ({
    onPhaseChange,
    timeoutMs = FRAME_LOAD_FAILURE_TIMEOUT_MS,
    setTimer = (callback, delayMs) => setTimeout(callback, delayMs),
    clearTimer = (handle) => clearTimeout(handle as ReturnType<typeof setTimeout>),
}: FrameLoadWatchOptions): FrameLoadWatch => {
    let phase: FrameLoadPhase = 'loading';
    let timeoutHandle: unknown = null;

    const clearPendingTimeout = (): void => {
        if (timeoutHandle !== null) {
            clearTimer(timeoutHandle);
            timeoutHandle = null;
        }
    };

    const changePhase = (nextPhase: FrameLoadPhase): void => {
        if (phase === nextPhase) {
            return;
        }

        phase = nextPhase;
        onPhaseChange(nextPhase);
    };

    return {
        start: () => {
            clearPendingTimeout();
            changePhase('loading');
            timeoutHandle = setTimer(() => {
                timeoutHandle = null;
                changePhase('failed');
            }, timeoutMs);
        },
        markLoaded: () => {
            clearPendingTimeout();
            changePhase('loaded');
        },
        stop: clearPendingTimeout,
        getPhase: () => phase,
    };
};
