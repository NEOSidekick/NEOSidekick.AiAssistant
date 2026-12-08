import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

import {createFrameLoadWatch, FRAME_LOAD_FAILURE_TIMEOUT_MS, FrameLoadPhase} from './frameLoadWatch';

describe('createFrameLoadWatch', () => {
    let phases: FrameLoadPhase[];
    const onPhaseChange = (phase: FrameLoadPhase) => phases.push(phase);

    beforeEach(() => {
        phases = [];
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('reports loaded when the frame loads in time and never fails afterwards', () => {
        const watch = createFrameLoadWatch({onPhaseChange});

        watch.start();
        vi.advanceTimersByTime(2500);
        watch.markLoaded();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS);

        expect(phases).toEqual(['loaded']);
        expect(watch.getPhase()).toBe('loaded');
    });

    it('reports failed when the frame has not loaded within the timeout', () => {
        const watch = createFrameLoadWatch({onPhaseChange});

        watch.start();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS - 1);
        expect(phases).toEqual([]);

        vi.advanceTimersByTime(1);
        expect(phases).toEqual(['failed']);
    });

    it('still shows a frame that loads after the timeout', () => {
        const watch = createFrameLoadWatch({onPhaseChange});

        watch.start();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS);
        watch.markLoaded();

        expect(phases).toEqual(['failed', 'loaded']);
    });

    it('waits the full timeout again after a retry', () => {
        const watch = createFrameLoadWatch({onPhaseChange});

        watch.start();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS);
        watch.start();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS - 1);

        expect(phases).toEqual(['failed', 'loading']);

        vi.advanceTimersByTime(1);
        expect(phases).toEqual(['failed', 'loading', 'failed']);
    });

    it('reports nothing once it was stopped', () => {
        const watch = createFrameLoadWatch({onPhaseChange});

        watch.start();
        watch.stop();
        vi.advanceTimersByTime(FRAME_LOAD_FAILURE_TIMEOUT_MS);

        expect(phases).toEqual([]);
    });
});
