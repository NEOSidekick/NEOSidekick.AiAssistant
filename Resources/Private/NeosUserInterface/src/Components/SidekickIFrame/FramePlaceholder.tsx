import React from 'react';

import './FramePlaceholder.css';

export interface FramePlaceholderLabels {
    loading: string;
    slow: string;
    failed: string;
    retry: string;
}

interface FramePlaceholderProps {
    /** `leaving` is the fade-out after the frame has loaded. */
    state: 'loading' | 'leaving' | 'failed';
    labels: FramePlaceholderLabels;
    onRetry: () => void;
}

const bone = (modifier: string, index: number) => (
    <span className={`nsk-boot__bone nsk-boot__bone--${modifier}`} style={{'--i': index} as React.CSSProperties}/>
);

/**
 * What the plugin paints over the assistant frame while the frame has nothing to show:
 * the embed-token fetch, the wait for the frame's document and the load of its bundle.
 * Markup and CSS mirror the assistant's own boot screen (see FramePlaceholder.css): the header
 * row with the real product name at the top, a skeleton of the start view below.
 */
export default function FramePlaceholder({state, labels, onRetry}: FramePlaceholderProps) {
    const failed = state === 'failed';
    const classNames = ['nsk-boot'];
    if (state === 'leaving') {
        classNames.push('nsk-boot--done');
    }
    if (failed) {
        classNames.push('nsk-boot--failed');
    }

    return (
        <div className={classNames.join(' ')} role="status" aria-busy={state === 'loading'}>
            <div className="nsk-boot__header" aria-hidden="true">
                {bone('icon', 0)}
                <span className="nsk-boot__brand">NEOSidekick</span>
                {bone('action', 1)}
            </div>
            <div className="nsk-boot__panes">
                <div className="nsk-boot__aside" aria-hidden="true"/>
                <div className="nsk-boot__main">
                    <div className="nsk-boot__body">
                        <div className="nsk-boot__welcome">
                            <div className="nsk-boot__avatar" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
                                    <path d="M12 8V4H8"/>
                                    <rect width="16" height="12" x="4" y="8" rx="2"/>
                                    <path d="M2 14h2"/>
                                    <path d="M20 14h2"/>
                                    <path d="M15 13v2"/>
                                    <path d="M9 13v2"/>
                                </svg>
                            </div>
                            {failed ? (
                                <React.Fragment>
                                    <p className="nsk-boot__error">{labels.failed}</p>
                                    <button type="button" className="nsk-boot__retry" onClick={onRetry}>{labels.retry}</button>
                                </React.Fragment>
                            ) : (
                                <React.Fragment>
                                    <p className="nsk-boot__status">{labels.loading}</p>
                                    <div className="nsk-boot__lines" aria-hidden="true">
                                        {bone('line', 2)}
                                        {bone('line', 3)}
                                        <span className="nsk-boot__bone nsk-boot__bone--line nsk-boot__bone--line-short" style={{'--i': 4} as React.CSSProperties}/>
                                    </div>
                                    <div className="nsk-boot__pills" aria-hidden="true">
                                        {bone('pill', 5)}
                                        <span className="nsk-boot__bone nsk-boot__bone--pill nsk-boot__bone--pill-tall" style={{'--i': 6} as React.CSSProperties}/>
                                    </div>
                                    <p className="nsk-boot__hint">{labels.slow}</p>
                                </React.Fragment>
                            )}
                        </div>
                    </div>
                    <div className="nsk-boot__composer-area" aria-hidden="true">
                        <div className="nsk-boot__composer">
                            {bone('placeholder', 7)}
                            <div className="nsk-boot__toolbar">
                                {bone('round', 8)}
                                {bone('model', 9)}
                                {bone('round', 10)}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
