import React from "react";
import {Headline, IconButton} from "@neos-project/react-ui-components";
import {GlobalRegistry} from "@neos-project/neos-ts-interfaces";
import SidekickIFrame from "./Components/SidekickIFrame/SidekickIFrame";
import {SidekickFrontendConfiguration} from "./interfaces";

export default (globalRegistry: GlobalRegistry, configuration: SidekickFrontendConfiguration) => {
    const containerRegistry = globalRegistry.get('containers');
    const App = containerRegistry.get('App');

    if (!configuration.chatSidebarEnabled) {
        containerRegistry.set('Modals/SidekickIFrame', () => <SidekickIFrame className="neosidekick__frame--hidden"/>);
        return;
    }

    const WrappedApp = (props: Record<string, unknown>) => {
        // @ts-ignore
        const state = localStorage.getItem('NEOSidekick') ? JSON.parse(localStorage.getItem('NEOSidekick')) : { open: true, fullscreen: false };
        const [isOpen, setOpen] = React.useState(state?.open);
        const setOpenAndPersistState = (open: boolean) => {
            setOpen(open);
            state.open = open;
            localStorage.setItem('NEOSidekick', JSON.stringify(state));
        }

        const [isFullscreen, setFullscreen] = React.useState(state?.fullscreen);
        const setFullscreenAndPersistState = (fullscreen: boolean) => {
            setFullscreen(fullscreen);
            state.fullscreen = fullscreen;
            localStorage.setItem('NEOSidekick', JSON.stringify(state));
        }

        const fullscreenButton = (isOpen: boolean, isFullscreen: boolean, onClick: Function, className?: string) => {
            if (isOpen) {
                return <IconButton className={className} icon={isFullscreen ? "compress" : "expand"} onClick={onClick} />
            }
            return '';
        }
        // Shown in fullscreen too: collapsing from there goes straight to the strip.
        const toggleButton = (isOpen: boolean, onClick: Function, className?: string) =>
            <IconButton className={className} icon={isOpen ? "chevron-circle-right" : "chevron-circle-left"} onClick={onClick} />;
        // Collapsing leaves fullscreen: a fullscreen strip would cover the window.
        const toggleOpen = () => {
            if (isOpen && isFullscreen) {
                setFullscreenAndPersistState(false);
            }
            setOpenAndPersistState(!isOpen);
        };

        return <div className={`neosidekick_appWrapper ${isOpen ? "neosidekick_appWrapper--sidebar-open" : ""}  ${isFullscreen ? "neosidekick_appWrapper--sidebar-fullscreen" : ""}`}>
            <App {...props} />
            <div className="neosidekick_sideBar">
                {isOpen ? (
                    // The assistant draws the header row inside the frame; only what changes the frame is ours.
                    // It is laid over the row's right end, where the assistant keeps 64 px free for it.
                    <div className="neosidekick_sideBar__frameButtons">
                        {fullscreenButton(isOpen, isFullscreen, () => setFullscreenAndPersistState(!isFullscreen), 'neosidekick_sideBar__frameButton')}
                        {toggleButton(isOpen, toggleOpen, 'neosidekick_sideBar__frameButton')}
                    </div>
                ) : (
                    <div className="neosidekick_sideBar__title">
                        <Headline className="neosidekick_sideBar__title-headline">NEOSidekick</Headline>
                        <div>
                            {toggleButton(isOpen, toggleOpen)}
                        </div>
                    </div>
                )}
                <SidekickIFrame className={`neosidekick_sideBar__frame ${isOpen ? "neosidekick_sideBar__frame--open" : ""}`}/>
            </div>
        </div>
    }
    containerRegistry.set('App', WrappedApp);
}
