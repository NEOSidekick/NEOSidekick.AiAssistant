import React from "react";
import {Headline, IconButton} from "@neos-project/react-ui-components";
import {GlobalRegistry, I18nRegistry} from "@neos-project/neos-ts-interfaces";
import SidekickIFrame from "./Components/SidekickIFrame/SidekickIFrame";
import SidebarResizeHandle from "./Components/SidebarResizeHandle/SidebarResizeHandle";
import {SidekickFrontendConfiguration} from "./interfaces";
import {loadSidebarLayout, saveSidebarLayout, SidebarLayout, sidebarWidthCss} from "./Service/sidebarLayout";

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

    const WrappedApp = (props: Record<string, unknown>) => {
        // Translated on render: the translations are not loaded yet when the manifest runs.
        const resizeLabel = i18nRegistry.translate('NEOSidekick.AiAssistant:Main:chatSidebar.resizeHandle', 'Resize the assistant panel');
        const resizeHint = i18nRegistry.translate('NEOSidekick.AiAssistant:Main:chatSidebar.resizeHandleHint', 'Drag to resize, double-click to reset');
        const [layout, setLayout] = React.useState<SidebarLayout>(() => loadSidebarLayout(localStorage));
        const {open: isOpen, fullscreen: isFullscreen} = layout;

        const changeLayout = (nextLayout: SidebarLayout, persist = true) => {
            setLayout(nextLayout);
            if (persist) {
                saveSidebarLayout(localStorage, nextLayout);
            }
        };

        React.useLayoutEffect(() => {
            const width = sidebarWidthCss(layout.width);
            if (width === null) {
                document.body.style.removeProperty(CHOSEN_WIDTH_PROPERTY);
            } else {
                document.body.style.setProperty(CHOSEN_WIDTH_PROPERTY, width);
            }
        }, [layout.width]);

        // A drag changes the layout on every pointer move: the Neos UI must not render again each time.
        const app = React.useMemo(() => <App {...props} />, [props]);

        const fullscreenButton = () => {
            if (isOpen) {
                return <IconButton icon={isFullscreen ? "compress" : "expand"} onClick={() => changeLayout({...layout, fullscreen: !isFullscreen})} />
            }
            return '';
        }
        const toggleButton = () => {
            if (!isFullscreen) {
                return <IconButton icon={isOpen ? "chevron-circle-right" : "chevron-circle-left"} onClick={() => changeLayout({...layout, open: !isOpen})} />
            }
            return '';
        }

        return <div className={`neosidekick_appWrapper ${isOpen ? "neosidekick_appWrapper--sidebar-open" : ""}  ${isFullscreen ? "neosidekick_appWrapper--sidebar-fullscreen" : ""}`}>
            {app}
            <div className="neosidekick_sideBar">
                <SidebarResizeHandle layout={layout} onLayoutChange={changeLayout} label={resizeLabel} hint={resizeHint}/>
                <div className="neosidekick_sideBar__title">
                    <Headline className={`neosidekick_sideBar__title-headline ${isOpen ? "neosidekick_sideBar__title-headline--open" : ""}`}>NEOSidekick</Headline>
                    <div>
                        {fullscreenButton()}
                        {toggleButton()}
                    </div>
                </div>
                <SidekickIFrame className={`neosidekick_sideBar__frame ${isOpen ? "neosidekick_sideBar__frame--open" : ""}`}/>
            </div>
        </div>
    }
    containerRegistry.set('App', WrappedApp);
}
