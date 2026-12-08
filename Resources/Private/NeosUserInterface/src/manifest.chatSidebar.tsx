import React from "react";
import {Headline, IconButton} from "@neos-project/react-ui-components";
import {GlobalRegistry, I18nRegistry} from "@neos-project/neos-ts-interfaces";
import SidekickIFrame from "./Components/SidekickIFrame/SidekickIFrame";
import SidebarResizeHandle, {SidebarResizeHandleLabels} from "./Components/SidebarResizeHandle/SidebarResizeHandle";
import {SidekickFrontendConfiguration} from "./interfaces";
import {loadSidebarLayout, saveSidebarLayout, SidebarLayout, sidebarWidthCss, toggleSidebarOpen} from "./Service/sidebarLayout";

/**
 * Set on the body, so the dialogs Neos renders outside the app wrapper make room for the
 * sidebar too. The stylesheet falls back to its defaults while it is unset.
 */
const CHOSEN_WIDTH_PROPERTY = '--neosidekick-sidebar-chosen-width';

export default (globalRegistry: GlobalRegistry, configuration: SidekickFrontendConfiguration) => {
    const containerRegistry = globalRegistry.get('containers');
    const App = containerRegistry.get('App');

    if (!configuration.chatSidebarEnabled) {
        containerRegistry.set('Modals/SidekickIFrame', () => <SidekickIFrame className="neosidekick__frame--hidden"/>);
        return;
    }

    const i18nRegistry = globalRegistry.get('i18n') as I18nRegistry;

    const translate = (id: string, fallback: string): string => i18nRegistry.translate(`NEOSidekick.AiAssistant:Main:chatSidebar.${id}`, fallback);

    const WrappedApp = (props: Record<string, unknown>) => {
        // Translated on render: the translations are not loaded yet when the manifest runs.
        const resizeLabels: SidebarResizeHandleLabels = {
            handle: translate('resizeHandle', 'Resize the assistant panel'),
            handleHint: translate('resizeHandleHint', 'Drag to resize, double-click to reset'),
            hints: {
                keepDraggingForFullscreen: translate('dragHint.keepDraggingForFullscreen', 'Keep dragging for full screen'),
                releaseForFullscreen: translate('dragHint.releaseForFullscreen', 'Release for full screen'),
                keepDraggingToCollapse: translate('dragHint.keepDraggingToCollapse', 'Keep dragging to collapse'),
                releaseToCollapse: translate('dragHint.releaseToCollapse', 'Release to collapse'),
            },
            fullscreenTarget: translate('dragTarget.fullscreen', 'Full screen'),
            collapseTarget: translate('dragTarget.collapse', 'Collapse'),
        };
        const [layout, setLayout] = React.useState<SidebarLayout>(() => loadSidebarLayout(localStorage));
        const [stretchedWidth, setStretchedWidth] = React.useState<number | null>(null);
        const {open: isOpen, fullscreen: isFullscreen} = layout;

        const changeLayout = (nextLayout: SidebarLayout, persist = true, nextStretchedWidth: number | null = null) => {
            setLayout(nextLayout);
            setStretchedWidth(nextStretchedWidth);
            if (persist) {
                saveSidebarLayout(localStorage, nextLayout);
            }
        };

        React.useLayoutEffect(() => {
            // A stretched edge shows its own width, past the clamp of a chosen width.
            const width = stretchedWidth === null ? sidebarWidthCss(layout.width) : `${stretchedWidth}px`;
            if (width === null) {
                document.body.style.removeProperty(CHOSEN_WIDTH_PROPERTY);
            } else {
                document.body.style.setProperty(CHOSEN_WIDTH_PROPERTY, width);
            }
        }, [layout.width, stretchedWidth]);

        // A drag changes the layout on every pointer move: the Neos UI must not render again each time.
        const app = React.useMemo(() => <App {...props} />, [props]);

        const fullscreenButton = (className?: string) => {
            if (isOpen) {
                return <IconButton className={className} icon={isFullscreen ? "compress" : "expand"} onClick={() => changeLayout({...layout, fullscreen: !isFullscreen})} />
            }
            return '';
        }
        // Shown in fullscreen too: collapsing from there goes straight to the strip.
        const toggleButton = (className?: string) =>
            <IconButton className={className} icon={isOpen ? "chevron-circle-right" : "chevron-circle-left"} onClick={() => changeLayout(toggleSidebarOpen(layout))} />;

        return <div className={`neosidekick_appWrapper ${isOpen ? "neosidekick_appWrapper--sidebar-open" : ""}  ${isFullscreen ? "neosidekick_appWrapper--sidebar-fullscreen" : ""}`}>
            {app}
            <div className="neosidekick_sideBar">
                {isOpen ? (
                    // The assistant draws the header row inside the frame; only what changes the frame is ours.
                    // It is laid over the row's right end, where the assistant keeps 64 px free for it.
                    <div className="neosidekick_sideBar__frameButtons">
                        {fullscreenButton('neosidekick_sideBar__frameButton')}
                        {toggleButton('neosidekick_sideBar__frameButton')}
                    </div>
                ) : (
                    <div className="neosidekick_sideBar__title">
                        <Headline className="neosidekick_sideBar__title-headline">NEOSidekick</Headline>
                        <div>
                            {toggleButton()}
                        </div>
                    </div>
                )}
                <SidebarResizeHandle layout={layout} onLayoutChange={changeLayout} labels={resizeLabels}/>
                <SidekickIFrame className={`neosidekick_sideBar__frame ${isOpen ? "neosidekick_sideBar__frame--open" : ""}`}/>
            </div>
        </div>
    }
    containerRegistry.set('App', WrappedApp);
}
