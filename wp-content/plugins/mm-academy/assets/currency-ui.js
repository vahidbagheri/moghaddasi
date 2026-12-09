
(function () {
    "use strict";

    const trigger = document.querySelector("[data-mm-currency-open]");
    const panel = document.getElementById("mm-currency-panel");

    if (!trigger || !panel) return;

    const closeButton = panel.querySelector("[data-mm-currency-close]");
    let previousFocus = null;

    function togglePanel(open) {
        if (open) {
            previousFocus = document.activeElement;
            panel.hidden = false;
            panel.setAttribute("aria-hidden", "false");
            trigger.setAttribute("aria-expanded", "true");
            closeButton?.focus();
        } else {
            panel.hidden = true;
            panel.setAttribute("aria-hidden", "true");
            trigger.setAttribute("aria-expanded", "false");
            previousFocus?.focus?.();
            previousFocus = null;
        }
    }

    trigger.addEventListener("click", function () {
        togglePanel(panel.hidden);
    });

    closeButton?.addEventListener("click", function () {
        togglePanel(false);
    });

    document.addEventListener("keydown", function (event) {
        if (event.key === "Escape" && !panel.hidden) {
            togglePanel(false);
        }
    });

    document.addEventListener("pointerdown", function (event) {
        if (
            !panel.hidden &&
            !panel.contains(event.target) &&
            !trigger.contains(event.target)
        ) {
            togglePanel(false);
        }
    });

    window.addEventListener("resize", function () {
        if (
            !panel.hidden &&
            window.matchMedia("(min-width: 1200px)").matches
        ) {
            togglePanel(false);
        }
    });
})();
