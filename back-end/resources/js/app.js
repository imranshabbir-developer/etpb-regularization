import './charts.js';
import { t } from './i18n.js';

/**
 * Styled file dropzones — show the chosen filename so the control reads as
 * "upload something" rather than a bare browser file input.
 */
function bindFileDrops(root = document) {
    root.querySelectorAll('[data-file-drop]').forEach((wrap) => {
        if (wrap.dataset.bound === '1') return;
        wrap.dataset.bound = '1';

        const input = wrap.querySelector('[data-file-drop-input]');
        const nameEl = wrap.querySelector('[data-file-drop-name]');
        const titleEl = wrap.querySelector('[data-file-drop-title]');
        const subEl = wrap.querySelector('[data-file-drop-sub]');
        if (!input) return;

        const defaultTitle = titleEl?.textContent || '';
        const defaultSub = subEl?.textContent || '';

        const sync = () => {
            const file = input.files && input.files[0];
            wrap.classList.toggle('has-file', !!file);
            wrap.classList.toggle('is-drag', false);
            if (file && nameEl) {
                nameEl.hidden = false;
                nameEl.textContent = file.name;
                if (titleEl) titleEl.textContent = t('File ready to upload');
                if (subEl) {
                    const kb = Math.max(1, Math.round(file.size / 1024));
                    subEl.textContent = kb >= 1024
                        ? (kb / 1024).toFixed(1) + ' MB'
                        : kb + ' KB';
                }
            } else if (nameEl) {
                nameEl.hidden = true;
                nameEl.textContent = '';
                if (titleEl) titleEl.textContent = defaultTitle;
                if (subEl) subEl.textContent = defaultSub;
            }
        };

        input.addEventListener('change', sync);

        ['dragenter', 'dragover'].forEach((evt) => {
            wrap.addEventListener(evt, (e) => {
                e.preventDefault();
                wrap.classList.add('is-drag');
            });
        });
        ['dragleave', 'drop'].forEach((evt) => {
            wrap.addEventListener(evt, (e) => {
                e.preventDefault();
                wrap.classList.remove('is-drag');
            });
        });
        wrap.addEventListener('drop', (e) => {
            const files = e.dataTransfer?.files;
            if (!files || !files.length) return;
            try {
                const dt = new DataTransfer();
                dt.items.add(files[0]);
                input.files = dt.files;
            } catch (_) {
                /* fall back: user can still click Choose file */
            }
            sync();
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        sync();
    });
}

/**
 * Tabs — `[data-tabs="key"]` holding a `.tab-list` of `[role="tab"]` buttons,
 * each pointing at its panel through aria-controls. The open tab is kept per
 * key for the browser session; a #hash or a tab marked data-force wins.
 */
function bindTabs(root = document) {
    root.querySelectorAll('[data-tabs]').forEach((wrap) => {
        if (wrap.dataset.bound === '1') return;
        wrap.dataset.bound = '1';

        const tabs = Array.from(wrap.querySelectorAll(':scope > .tab-list [role="tab"]'));
        if (!tabs.length) return;
        const storeKey = 'etpb-tab:' + wrap.dataset.tabs;

        const select = (tab, focus = false, remember = true) => {
            tabs.forEach((t) => {
                const on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                const panel = document.getElementById(t.getAttribute('aria-controls'));
                if (panel) panel.hidden = !on;
            });
            if (focus) tab.focus();
            if (remember) {
                try { sessionStorage.setItem(storeKey, tab.id); } catch (_) { /* private mode */ }
            }
            window.dispatchEvent(new Event('resize'));
        };

        tabs.forEach((tab, i) => {
            tab.addEventListener('click', () => select(tab));
            tab.addEventListener('keydown', (e) => {
                const rtl = document.documentElement.getAttribute('dir') === 'rtl';
                const fwd = rtl ? 'ArrowLeft' : 'ArrowRight';
                const back = rtl ? 'ArrowRight' : 'ArrowLeft';
                let next = null;
                if (e.key === fwd) next = tabs[(i + 1) % tabs.length];
                if (e.key === back) next = tabs[(i - 1 + tabs.length) % tabs.length];
                if (e.key === 'Home') next = tabs[0];
                if (e.key === 'End') next = tabs[tabs.length - 1];
                if (next) {
                    e.preventDefault();
                    select(next, true);
                }
            });
        });

        let saved = null;
        try { saved = sessionStorage.getItem(storeKey); } catch (_) { /* private mode */ }
        const hash = window.location.hash.slice(1);
        const initial = tabs.find((t) => t.dataset.force === '1')
            || (hash && tabs.find((t) => t.id === hash || t.getAttribute('aria-controls') === hash))
            || tabs.find((t) => t.id === saved)
            || tabs[0];
        select(initial, false, false);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    bindFileDrops();
    bindTabs();
});
window.etpbBindFileDrops = bindFileDrops;
window.etpbBindTabs = bindTabs;
