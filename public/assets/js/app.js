// assets/js/app.js
document.addEventListener('DOMContentLoaded', event => {
    // Sidebar Navigation: Desktop icon-only collapse + Mobile off-canvas drawer
    const desktopToggleBtns = document.querySelectorAll('.sidebar-toggle-btn');
    const mobileToggleBtn = document.getElementById('sidebarToggle');
    const mobileCloseBtn = document.getElementById('sidebarMobileClose');
    const sidebarBackdrop = document.getElementById('sidebarBackdrop');
    const sidebarNavLinks = document.querySelectorAll('#sidebar-wrapper .vms-sidebar-link');
    const DESKTOP_BP = 768;

    const isDesktop = () => window.innerWidth >= DESKTOP_BP;

    // Restore desktop collapsed preference
    let desktopCollapsed = false;
    try {
        desktopCollapsed = localStorage.getItem('vms_sidebar_collapsed') === 'true';
    } catch (e) {}

    if (desktopCollapsed && isDesktop()) {
        document.body.classList.add('sb-sidenav-toggled');
    }

    // Initialize tooltips safely for desktop collapsed icon-only rail
    let tooltipList = [];
    try {
        const tooltipTriggerList = [].slice.call(document.querySelectorAll('#sidebar-wrapper [data-bs-toggle="tooltip"]'));
        tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl, {
                trigger: 'hover',
                placement: 'right'
            });
        });
    } catch (err) {
        console.error("Tooltip init error: ", err);
    }

    const closeMobileDrawer = () => {
        document.body.classList.remove('sb-mobile-open');
        if (mobileToggleBtn) {
            mobileToggleBtn.setAttribute('aria-expanded', 'false');
        }
    };

    const updateUIState = () => {
        const desktop = isDesktop();
        const collapsed = desktop && document.body.classList.contains('sb-sidenav-toggled');

        if (desktop) {
            closeMobileDrawer();
            document.body.classList.toggle('sb-sidenav-toggled', desktopCollapsed);
        } else {
            // Never apply desktop collapsed width on mobile drawer
            document.body.classList.remove('sb-sidenav-toggled');
        }

        const effectiveCollapsed = desktop && document.body.classList.contains('sb-sidenav-toggled');

        desktopToggleBtns.forEach(btn => {
            btn.setAttribute('aria-expanded', effectiveCollapsed ? 'false' : 'true');
            const label = effectiveCollapsed ? 'Expand Sidebar (Ctrl+B)' : 'Collapse Sidebar (Ctrl+B)';
            btn.setAttribute('title', label);
            btn.setAttribute('aria-label', label);
            const icon = btn.querySelector('.toggle-icon');
            if (icon) {
                icon.classList.toggle('bi-chevron-right', effectiveCollapsed);
                icon.classList.toggle('bi-chevron-left', !effectiveCollapsed);
            }
        });

        if (mobileToggleBtn) {
            const mobileOpen = !desktop && document.body.classList.contains('sb-mobile-open');
            mobileToggleBtn.setAttribute('aria-expanded', mobileOpen ? 'true' : 'false');
        }

        // Enable tooltips only when desktop sidebar is collapsed into icon-only mode
        if (effectiveCollapsed) {
            tooltipList.forEach(t => t.enable());
        } else {
            tooltipList.forEach(t => {
                t.hide();
                t.disable();
            });
        }
    };

    const toggleDesktopSidebar = () => {
        desktopCollapsed = !desktopCollapsed;
        document.body.classList.toggle('sb-sidenav-toggled', desktopCollapsed);
        try {
            localStorage.setItem('vms_sidebar_collapsed', desktopCollapsed ? 'true' : 'false');
        } catch (e) {}
        updateUIState();
    };

    updateUIState();

    desktopToggleBtns.forEach(btn => {
        btn.addEventListener('click', ev => {
            ev.preventDefault();
            if (isDesktop()) {
                toggleDesktopSidebar();
            } else {
                closeMobileDrawer();
            }
        });
    });

    if (mobileToggleBtn) {
        mobileToggleBtn.addEventListener('click', ev => {
            ev.preventDefault();
            if (isDesktop()) {
                toggleDesktopSidebar();
            } else {
                document.body.classList.toggle('sb-mobile-open');
                updateUIState();
            }
        });
    }

    if (mobileCloseBtn) {
        mobileCloseBtn.addEventListener('click', ev => {
            ev.preventDefault();
            closeMobileDrawer();
        });
    }

    if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener('click', closeMobileDrawer);
    }

    // Close mobile drawer when a link is tapped
    sidebarNavLinks.forEach(link => {
        link.addEventListener('click', () => {
            if (!isDesktop()) {
                closeMobileDrawer();
            }
        });
    });

    // Escape closes mobile drawer; Ctrl+B / Cmd+B toggles desktop sidebar
    document.addEventListener('keydown', ev => {
        if (ev.key === 'Escape' && document.body.classList.contains('sb-mobile-open')) {
            closeMobileDrawer();
            if (mobileToggleBtn) mobileToggleBtn.focus();
            return;
        }
        if ((ev.ctrlKey || ev.metaKey) && ev.key.toLowerCase() === 'b') {
            const tag = (document.activeElement && document.activeElement.tagName) || '';
            if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (document.activeElement && document.activeElement.isContentEditable)) {
                return;
            }
            ev.preventDefault();
            if (isDesktop()) {
                toggleDesktopSidebar();
            } else {
                document.body.classList.toggle('sb-mobile-open');
                updateUIState();
            }
        }
    });

    window.addEventListener('resize', updateUIState);

    // Light / Dark Mode Toggle (2-state system-aware override via <meta name="color-scheme">)
    const themeToggleBtn = document.getElementById('themeToggleBtn');
    const colorSchemeMeta = document.querySelector('meta[name="color-scheme"]');
    const systemDarkMedia = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;
    let inMemoryScheme = null;

    const readStoredScheme = () => {
        try {
            const val = localStorage.getItem('color-scheme');
            return (val === 'light' || val === 'dark') ? val : null;
        } catch (e) {
            return inMemoryScheme;
        }
    };

    const getSystemScheme = () => (systemDarkMedia && systemDarkMedia.matches) ? 'dark' : 'light';

    const updateChartsForTheme = (resolved) => {
        if (typeof window.Chart === 'undefined') {
            return;
        }
        const textColor = resolved === 'dark' ? '#cbd5e1' : '#334155';
        const gridColor = resolved === 'dark' ? 'rgba(148, 163, 184, 0.18)' : 'rgba(15, 23, 42, 0.08)';
        window.Chart.defaults.color = textColor;
        window.Chart.defaults.borderColor = gridColor;

        if (window.Chart.instances) {
            Object.values(window.Chart.instances).forEach((chart) => {
                if (chart && chart.options && chart.options.scales) {
                    Object.values(chart.options.scales).forEach((scale) => {
                        if (scale.ticks) scale.ticks.color = textColor;
                        if (scale.grid) scale.grid.color = gridColor;
                    });
                }
                if (chart && typeof chart.update === 'function') {
                    chart.update('none');
                }
            });
        }
    };

    const applyColorScheme = (storedScheme) => {
        const metaValue = storedScheme ?? 'light dark';
        if (colorSchemeMeta) {
            colorSchemeMeta.content = metaValue;
        }
        const resolved = storedScheme ?? getSystemScheme();
        document.documentElement.setAttribute('data-bs-theme', resolved);

        if (themeToggleBtn) {
            const label = resolved === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
            themeToggleBtn.setAttribute('title', label);
            themeToggleBtn.setAttribute('aria-pressed', resolved === 'dark' ? 'true' : 'false');
        }

        updateChartsForTheme(resolved);
        window.dispatchEvent(new CustomEvent('vms:themechange', {
            detail: { theme: resolved, stored: storedScheme }
        }));
    };

    applyColorScheme(readStoredScheme());

    if (themeToggleBtn) {
        themeToggleBtn.addEventListener('click', () => {
            const systemScheme = getSystemScheme();
            const currentRendered = readStoredScheme() ?? systemScheme;
            const targetScheme = currentRendered === 'dark' ? 'light' : 'dark';

            if (targetScheme !== systemScheme) {
                inMemoryScheme = targetScheme;
                try { localStorage.setItem('color-scheme', targetScheme); } catch (e) {}
                applyColorScheme(targetScheme);
            } else {
                // Returning to system preference: remove stored override rather than pinning
                inMemoryScheme = null;
                try { localStorage.removeItem('color-scheme'); } catch (e) {}
                applyColorScheme(null);
            }
        });
    }

    // Keep in sync across browser tabs
    window.addEventListener('storage', (e) => {
        if (e.key === 'color-scheme') {
            const val = (e.newValue === 'light' || e.newValue === 'dark') ? e.newValue : null;
            inMemoryScheme = val;
            applyColorScheme(val);
        }
    });

    // React to OS theme changes without clearing an explicit stored override
    if (systemDarkMedia) {
        const onSystemChange = () => {
            const stored = readStoredScheme();
            if (!stored) {
                applyColorScheme(null);
            }
        };
        if (typeof systemDarkMedia.addEventListener === 'function') {
            systemDarkMedia.addEventListener('change', onSystemChange);
        }
    }

    // Auto-dismiss alerts after 5 seconds
    const alerts = document.querySelectorAll('.alert:not(.alert-permanent)');
    alerts.forEach(alert => {
        setTimeout(() => {
            const bsAlert = new bootstrap.Alert(alert);
            bsAlert.close();
        }, 5000);
    });
});
