/* Prefer a 500 × 950 CSS-pixel consent viewport, bounded by the available screen. */
window.addEventListener('load', function () {
    if (!window.opener || !document.querySelector('.card-consent')) return;

    var chromeWidth = Math.max(0, window.outerWidth - window.innerWidth);
    var chromeHeight = Math.max(0, window.outerHeight - window.innerHeight);
    if (!window.screen.availWidth || !window.screen.availHeight) return;

    window.resizeTo(
        Math.min(500 + chromeWidth, window.screen.availWidth),
        Math.min(950 + chromeHeight, window.screen.availHeight)
    );
});
