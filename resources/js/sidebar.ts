export {};

const storageKey = 'sancore-sidebar';
const root = document.documentElement;

function setCollapsed(collapsed: boolean, remember = true): void {
    if (collapsed) root.dataset.sidebar = 'collapsed';
    else delete root.dataset.sidebar;
    if (remember) {
        try { window.localStorage.setItem(storageKey, collapsed ? 'collapsed' : 'expanded'); } catch { /* storage unavailable */ }
    }
    document.querySelectorAll<HTMLButtonElement>('[data-sidebar-toggle]').forEach((button) => {
        button.setAttribute('aria-expanded', String(!collapsed));
        const label = collapsed ? 'Show sidebar' : 'Hide sidebar';
        button.setAttribute('aria-label', label);
        button.title = label;
    });
}

setCollapsed(root.dataset.sidebar === 'collapsed', false);

document.querySelectorAll<HTMLButtonElement>('[data-sidebar-toggle]').forEach((button) => {
    button.addEventListener('click', () => setCollapsed(root.dataset.sidebar !== 'collapsed'));
});

// Full view (used by the counter POS): hide the sidebar and fill the screen; leaving restores the sidebar choice.
let collapsedBeforeFullView: boolean | null = null;
document.querySelectorAll<HTMLButtonElement>('[data-full-view-toggle]').forEach((button) => {
    button.addEventListener('click', async () => {
        if (document.fullscreenElement) {
            await document.exitFullscreen().catch(() => undefined);
            return;
        }
        collapsedBeforeFullView = root.dataset.sidebar === 'collapsed';
        setCollapsed(true, false);
        await root.requestFullscreen?.().catch(() => undefined);
    });
});
document.addEventListener('fullscreenchange', () => {
    const active = Boolean(document.fullscreenElement);
    document.querySelectorAll<HTMLButtonElement>('[data-full-view-toggle]').forEach((button) => {
        button.setAttribute('aria-pressed', String(active));
        const text = button.querySelector('[data-full-view-label]');
        if (text) text.textContent = active ? 'Exit full view' : 'Full view';
    });
    if (!active && collapsedBeforeFullView !== null) {
        setCollapsed(collapsedBeforeFullView, false);
        collapsedBeforeFullView = null;
    }
});
