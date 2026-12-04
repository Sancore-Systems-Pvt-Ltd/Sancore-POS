type ThemePreference = 'light' | 'dark' | 'system';

const storageKey = 'sancore-theme';
const colorScheme = window.matchMedia('(prefers-color-scheme: dark)');

function storedTheme(): ThemePreference {
    let value: string | null = null;
    try {
        value = window.localStorage.getItem(storageKey);
    } catch {
        return 'system';
    }

    return value === 'light' || value === 'dark' ? value : 'system';
}

function applyTheme(theme: ThemePreference): void {
    const dark = theme === 'dark' || (theme === 'system' && colorScheme.matches);
    document.documentElement.classList.toggle('dark', dark);
    document.documentElement.dataset.theme = theme;
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';

    document.querySelectorAll<HTMLSelectElement>('[data-theme-select]').forEach((select) => {
        select.value = theme;
    });
}

function initializeThemeControls(): void {
    applyTheme(storedTheme());

    document.querySelectorAll<HTMLSelectElement>('[data-theme-select]').forEach((select) => {
        select.addEventListener('change', () => {
            const theme = select.value as ThemePreference;
            try {
                window.localStorage.setItem(storageKey, theme);
            } catch {
                // The active page can still use the selection when storage is unavailable.
            }
            applyTheme(theme);
        });
    });

    colorScheme.addEventListener('change', () => {
        if (storedTheme() === 'system') {
            applyTheme('system');
        }
    });
}

initializeThemeControls();
