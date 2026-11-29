const root = document.documentElement;
const sidebarStorageKey = 'sidebar-collapsed';
const modalReturnFocus = new WeakMap();

window.toggleTheme = () => {
    const isDark = root.classList.toggle('dark');
    const theme = isDark ? 'dark' : 'light';
    localStorage.setItem('theme', theme);
    if (window.displayPrefs) {
        window.displayPrefs.theme = theme;
        root.setAttribute('data-theme', theme);
    }

    // Signed in: remember the choice on the account so every device follows it.
    if (window.displayThemeUrl) {
        fetch(window.displayThemeUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
            },
            body: JSON.stringify({ theme }),
        }).catch(() => {});
    }

    if (typeof window.showToast === 'function') {
        window.showToast(`Switched to ${isDark ? 'Dark' : 'Light'} Mode`, 'success');
    }
};

const sidebarToggle = document.querySelector('[data-sidebar-toggle]');
const setSidebarCollapsed = (collapsed) => {
    root.classList.toggle('sidebar-collapsed', collapsed);
    sidebarToggle?.setAttribute('aria-expanded', String(!collapsed));
    sidebarToggle?.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
    localStorage.setItem(sidebarStorageKey, String(collapsed));
};

setSidebarCollapsed(localStorage.getItem(sidebarStorageKey) === 'true');
sidebarToggle?.addEventListener('click', () => {
    setSidebarCollapsed(!root.classList.contains('sidebar-collapsed'));
});

const drawer = document.getElementById('mobile-nav-drawer');
const drawerPanel = drawer?.querySelector('[data-drawer-panel]');
const setDrawerOpen = (open) => {
    if (!drawer || !drawerPanel) {
        return;
    }

    drawer.classList.toggle('hidden', !open);
    drawer.setAttribute('aria-hidden', String(!open));
    drawerPanel.classList.toggle('-translate-x-full', !open);
    document.body.classList.toggle('overflow-hidden', open);
    document.querySelectorAll('[data-drawer-open]').forEach((button) => {
        button.setAttribute('aria-expanded', String(open));
    });

    if (open) {
        drawerPanel.querySelector('[data-drawer-close]')?.focus();
    }
};

document.querySelectorAll('[data-drawer-open]').forEach((button) => {
    button.addEventListener('click', () => setDrawerOpen(true));
});

document.querySelectorAll('[data-drawer-close]').forEach((button) => {
    button.addEventListener('click', () => setDrawerOpen(false));
});

drawerPanel?.querySelectorAll('a').forEach((link) => {
    link.addEventListener('click', () => setDrawerOpen(false));
});

const closeModal = (modal) => {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
    modal.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('overflow-hidden');
    const returnFocus = modalReturnFocus.get(modal);
    returnFocus?.setAttribute('aria-expanded', 'false');
    returnFocus?.focus();
    modalReturnFocus.delete(modal);
};

const openModal = (modal, trigger) => {
    modalReturnFocus.set(modal, trigger);
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    modal.setAttribute('aria-hidden', 'false');
    trigger.setAttribute('aria-expanded', 'true');
    document.body.classList.add('overflow-hidden');
    const searchInput = modal.querySelector('[data-global-search-input]');
    if (searchInput) {
        searchInput.focus();
    } else {
        modal.querySelector('button:not([disabled]), [href], input:not([disabled]), [tabindex]:not([tabindex="-1"])')?.focus();
    }
};

// Pages can open any x-ui.modal from their own scripts: window.openUiModal('modal-id', triggerElement).
window.openUiModal = (id, trigger) => {
    const modal = document.getElementById(id);
    if (modal && trigger) {
        openModal(modal, trigger);
    }
};

document.querySelectorAll('[data-modal-open]').forEach((button) => {
    button.addEventListener('click', () => {
        const modal = document.getElementById(button.dataset.modalOpen);
        if (modal) {
            openModal(modal, button);
        }
    });
});

document.querySelectorAll('[data-ui-modal]').forEach((modal) => {
    modal.querySelectorAll('[data-modal-close]').forEach((button) => {
        button.addEventListener('click', () => closeModal(modal));
    });
});

const globalSearchModal = document.getElementById('global-search-dialog');
const globalSearchForm = globalSearchModal?.querySelector('[data-global-search-form]');
const globalSearchInput = globalSearchModal?.querySelector('[data-global-search-input]');
const globalSearchResults = globalSearchModal?.querySelector('[data-global-search-results]');
const globalSearchStatus = globalSearchModal?.querySelector('[data-global-search-status]');
let globalSearchDebounceTimer;
let globalSearchController;
let activeGlobalSearchIndex = -1;

const setActiveGlobalSearchOption = (index) => {
    const options = Array.from(globalSearchResults?.querySelectorAll('[data-global-search-option]') ?? []);
    if (options.length === 0) {
        activeGlobalSearchIndex = -1;
        globalSearchInput?.removeAttribute('aria-activedescendant');
        return;
    }

    activeGlobalSearchIndex = (index + options.length) % options.length;
    options.forEach((option, optionIndex) => {
        const isActive = optionIndex === activeGlobalSearchIndex;
        option.setAttribute('aria-selected', String(isActive));
        option.classList.toggle('bg-indigo-50', isActive);
        option.classList.toggle('dark:bg-indigo-500/10', isActive);
    });

    const activeOption = options[activeGlobalSearchIndex];
    globalSearchInput?.setAttribute('aria-activedescendant', activeOption.id);
    activeOption.scrollIntoView({ block: 'nearest' });
};

const createGlobalSearchOption = (suggestion, index) => {
    if (typeof suggestion.url !== 'string') {
        throw new Error('Search result is missing its destination URL.');
    }

    const option = document.createElement('a');
    option.id = `global-search-option-${index}`;
    option.href = suggestion.url;
    option.dataset.globalSearchOption = '';
    option.setAttribute('role', 'option');
    option.setAttribute('aria-selected', 'false');
    option.setAttribute('tabindex', '-1');
    option.className = 'flex items-center justify-between gap-3 rounded-xl px-3 py-3 text-left transition hover:bg-slate-100 dark:hover:bg-slate-800';

    const content = document.createElement('span');
    content.className = 'min-w-0';

    const title = document.createElement('span');
    title.className = 'block truncate text-sm font-semibold text-slate-900 dark:text-white';
    title.textContent = suggestion.label || suggestion.value;
    content.appendChild(title);

    if (suggestion.detail) {
        const detail = document.createElement('span');
        detail.className = 'mt-0.5 block truncate text-xs text-slate-500 dark:text-slate-400';
        detail.textContent = suggestion.detail;
        content.appendChild(detail);
    }

    const metadata = document.createElement('span');
    metadata.className = 'flex shrink-0 items-center gap-2';

    const typeLabel = document.createElement('span');
    typeLabel.className = 'rounded-full bg-slate-100 px-2 py-1 text-[10px] font-semibold text-slate-600 dark:bg-slate-800 dark:text-slate-300';
    typeLabel.textContent = {
        stock: 'Stock',
        fund: 'Mutual fund',
        sector: 'Sector',
    }[suggestion.type] || 'Result';
    metadata.appendChild(typeLabel);

    if (suggestion.value && suggestion.value !== suggestion.label) {
        const value = document.createElement('span');
        value.className = 'max-w-28 truncate font-mono text-xs font-semibold text-slate-500 dark:text-slate-400';
        value.textContent = suggestion.value;
        metadata.appendChild(value);
    }

    option.append(content, metadata);
    option.addEventListener('mouseenter', () => setActiveGlobalSearchOption(index));

    return option;
};

globalSearchInput?.addEventListener('input', () => {
    window.clearTimeout(globalSearchDebounceTimer);
    globalSearchController?.abort();
    globalSearchResults?.replaceChildren();
    globalSearchResults?.setAttribute('aria-busy', 'false');
    globalSearchInput.setAttribute('aria-expanded', 'false');
    setActiveGlobalSearchOption(-1);

    const term = globalSearchInput.value.trim();
    if (term.length < 2) {
        if (globalSearchStatus) {
            globalSearchStatus.textContent = 'Type at least two characters to search.';
        }
        return;
    }

    if (globalSearchStatus) {
        globalSearchStatus.textContent = 'Searching stocks, sectors, and mutual-fund schemes...';
    }
    globalSearchResults?.setAttribute('aria-busy', 'true');

    globalSearchDebounceTimer = window.setTimeout(async () => {
        globalSearchController = new AbortController();
        const requestController = globalSearchController;
        const endpoint = new URL(globalSearchInput.dataset.searchEndpoint, window.location.origin);
        endpoint.searchParams.set('term', term);
        endpoint.searchParams.set('type', 'all');

        try {
            const response = await fetch(endpoint, {
                headers: { Accept: 'application/json' },
                signal: requestController.signal,
            });
            if (!response.ok) {
                throw new Error(`Search request failed with status ${response.status}.`);
            }

            const payload = await response.json();
            if (!Array.isArray(payload.suggestions)) {
                throw new Error('Search response did not contain a suggestions list.');
            }
            if (term !== globalSearchInput.value.trim()) {
                return;
            }

            const suggestions = payload.suggestions;
            globalSearchResults.replaceChildren(
                ...suggestions.map((suggestion, index) => createGlobalSearchOption(suggestion, index))
            );
            globalSearchInput.setAttribute('aria-expanded', String(suggestions.length > 0));
            globalSearchStatus.textContent = suggestions.length > 0
                ? `${suggestions.length} result${suggestions.length === 1 ? '' : 's'} found. Use the arrow keys to navigate.`
                : 'No matches found. Press Enter to search 52-week high data.';
            setActiveGlobalSearchOption(suggestions.length > 0 ? 0 : -1);
        } catch (error) {
            if (error.name !== 'AbortError') {
                globalSearchStatus.textContent = 'Search could not be completed. Please try again.';
                console.error('Unable to complete global search:', error);
            }
        } finally {
            if (globalSearchController === requestController) {
                globalSearchResults?.setAttribute('aria-busy', 'false');
            }
        }
    }, 200);
});

globalSearchInput?.addEventListener('keydown', (event) => {
    const optionCount = globalSearchResults?.querySelectorAll('[data-global-search-option]').length ?? 0;
    if (event.key === 'ArrowDown' && optionCount > 0) {
        event.preventDefault();
        setActiveGlobalSearchOption(activeGlobalSearchIndex + 1);
    } else if (event.key === 'ArrowUp' && optionCount > 0) {
        event.preventDefault();
        setActiveGlobalSearchOption(activeGlobalSearchIndex - 1);
    } else if (event.key === 'Enter' && activeGlobalSearchIndex >= 0) {
        const activeOption = globalSearchResults?.querySelectorAll('[data-global-search-option]')[activeGlobalSearchIndex];
        if (activeOption) {
            event.preventDefault();
            window.location.assign(activeOption.href);
        }
    }
});

document.querySelectorAll('[data-filter-drawer]').forEach((filterDrawer) => {
    const toggle = filterDrawer.querySelector('[data-filter-toggle]');
    const panel = filterDrawer.querySelector('[data-filter-panel]');
    const backdrop = filterDrawer.querySelector('[data-filter-backdrop]');
    const closeButton = filterDrawer.querySelector('[data-filter-close]');

    const setOpen = (open) => {
        if (window.matchMedia('(min-width: 768px)').matches) {
            return;
        }

        panel?.classList.toggle('hidden', !open);
        backdrop?.classList.toggle('hidden', !open);
        toggle?.setAttribute('aria-expanded', String(open));
        document.body.classList.toggle('overflow-hidden', open);
    };

    toggle?.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
    closeButton?.addEventListener('click', () => setOpen(false));
    backdrop?.addEventListener('click', () => setOpen(false));
});

const exportCellText = (cell) => {
    const clone = cell.cloneNode(true);
    clone.querySelectorAll('[data-sort-indicator]').forEach((indicator) => indicator.remove());

    return clone.innerText.trim().replace(/\s+/g, ' ');
};

const csvEscape = (value) => {
    const safeValue = /^[\s]*[=+\-@]/.test(value) ? `'${value}` : value;

    return `"${safeValue.replace(/"/g, '""')}"`;
};

const xmlEscape = (value) => value
    .replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');

const downloadTableFile = (table, format) => {
    if (!table.tHead?.rows[0]) {
        throw new Error('Cannot export a data table without a header row.');
    }

    const headers = Array.from(table.tHead.rows[0].cells)
        .map((cell, index) => ({ index, cell, label: exportCellText(cell) }))
        .filter(({ cell, label }) => !cell.hasAttribute('data-export-ignore') && !/^(actions?|operation)$/i.test(label));
    const rows = [
        headers.map(({ label }) => label),
        ...Array.from(table.tBodies).flatMap((body) => Array.from(body.rows)
            .filter((row) => !row.hasAttribute('data-empty-state'))
            .map((row) => headers.map(({ index }) => exportCellText(row.cells[index] ?? document.createElement('td'))))),
    ];
    const excelRows = rows.map((row) => {
        const cells = row.map((value) => `<Cell><Data ss:Type="String">${xmlEscape(value)}</Data></Cell>`).join('');

        return `<Row>${cells}</Row>`;
    }).join('');
    const contents = format === 'csv'
        ? `\uFEFF${rows.map((row) => row.map(csvEscape).join(',')).join('\r\n')}`
        : [
            '\uFEFF<?xml version="1.0" encoding="UTF-8"?><?mso-application progid="Excel.Sheet"?>',
            '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">',
            '<Worksheet ss:Name="InvestingIQ"><Table>',
            excelRows,
            '</Table></Worksheet></Workbook>',
        ].join('');
    const fileExtension = format === 'csv' ? 'csv' : 'xls';
    const mimeType = format === 'csv'
        ? 'text/csv;charset=utf-8'
        : 'application/vnd.ms-excel;charset=utf-8';
    const blob = new Blob([contents], { type: mimeType });
    const downloadUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    const baseFilename = table.closest('[data-data-table]')?.dataset.exportFilename || 'investingiq-data';
    const safeFilename = baseFilename.replace(/[\\/:*?"<>|]+/g, '-').replace(/^\.+|\.+$/g, '') || 'investingiq-data';

    link.href = downloadUrl;
    link.download = `${safeFilename}.${fileExtension}`;
    link.hidden = true;
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000);
};

document.addEventListener('click', (event) => {
    const button = event.target instanceof Element
        ? event.target.closest('[data-table-export]')
        : null;
    if (!button) {
        return;
    }

    const table = button.closest('[data-data-table]')?.querySelector('table');
    if (!table) {
        throw new Error('Cannot export because the data table was not found.');
    }

    downloadTableFile(table, button.dataset.tableExport);
});

document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        if (globalSearchModal?.classList.contains('hidden')) {
            Array.from(document.querySelectorAll('[data-global-search-open]'))
                .find((button) => button.getClientRects().length > 0)
                ?.click();
        } else {
            globalSearchInput?.focus();
            globalSearchInput?.select();
        }

        return;
    }

    if (event.key === 'Escape') {
        setDrawerOpen(false);
        document.querySelectorAll('[data-ui-modal]:not(.hidden)').forEach((modal) => {
            closeModal(modal);
        });
        document.querySelectorAll('[data-filter-drawer]').forEach((filterDrawer) => {
            filterDrawer.querySelector('[data-filter-close]')?.click();
        });
    }
});

/**
 * Loading feedback: shimmer the data regions on GET filter submits and
 * pagination/sort links, and lock submit buttons on POST forms so a slow
 * response never looks like a dead page.
 */
const setRegionsLoading = (loading) => {
    document.querySelectorAll('[data-skeleton-region]').forEach((region) => {
        region.classList.toggle('is-loading', loading);
        region.setAttribute('aria-busy', loading ? 'true' : 'false');
    });
};

window.addEventListener('pageshow', () => {
    setRegionsLoading(false);
    document.querySelectorAll('button[data-loading]').forEach((button) => {
        button.disabled = false;
        button.textContent = button.dataset.originalLabel ?? button.textContent;
        delete button.dataset.loading;
    });
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || event.defaultPrevented) {
        return;
    }

    if (form.method.toLowerCase() === 'get') {
        setRegionsLoading(true);

        return;
    }

    const button = form.querySelector('button[type="submit"][data-loading-label]');
    if (button) {
        window.setTimeout(() => {
            button.dataset.originalLabel = button.textContent;
            button.dataset.loading = 'true';
            button.textContent = button.dataset.loadingLabel;
            button.disabled = true;
        }, 0);
    }
});

document.addEventListener('click', (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!link || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || link.target === '_blank') {
        return;
    }

    if (link.closest('[data-skeleton-region], nav[aria-label*="Pagination"]') && !link.hasAttribute('download')) {
        const url = new URL(link.href, window.location.href);
        if (url.origin === window.location.origin && url.pathname === window.location.pathname && url.hash === '') {
            setRegionsLoading(true);
        }
    }
});

// Chart.js is only downloaded on pages that actually contain a chart canvas.
if (document.querySelector('canvas[data-chart]')) {
    import('./charts.js').then(({ initCharts }) => initCharts());
}

/**
 * Fill missing data-label attributes from the header row so every data-table
 * converts cleanly into stacked cards on mobile without hand-labelled cells.
 */
document.querySelectorAll('[data-data-table] table').forEach((table) => {
    const headers = Array.from(table.tHead?.rows[0]?.cells ?? [])
        .map((cell) => cell.textContent.replace(/[↕↑↓]/g, '').trim().replace(/\s+/g, ' '));

    table.tBodies[0] && Array.from(table.tBodies).forEach((body) => {
        Array.from(body.rows).forEach((row) => {
            if (row.hasAttribute('data-empty-state') || row.cells.length !== headers.length) {
                return;
            }
            Array.from(row.cells).forEach((cell, index) => {
                if (!cell.hasAttribute('data-label') && headers[index]) {
                    cell.setAttribute('data-label', headers[index]);
                }
            });
        });
    });
});
