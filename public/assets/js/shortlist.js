// Výkupní seznam: parcely vybrané k oslovení vlastníků. Uložený v localStorage, export CSV/GeoJSON přes PHP.

import { api } from './api.js';
import { confirmDialog } from './dialog.js';
import { colorOf } from './palette.js';
import { escapeHtml as h, formatArea, plural } from './format.js';

const STORAGE_KEY = 'parcely-jicinsko:vykup:v1';

export class Shortlist extends EventTarget {
    constructor() {
        super();
        this.items = new Map(); // id → souhrn parcely
        this.$ = (sel) => document.querySelector(sel);
        this.load();

        this.$('#tray-open').addEventListener('click', () => this.toggleTray());
        this.$('#tray-close').addEventListener('click', () => this.toggleTray(false));
        this.$('#tray-clear').addEventListener('click', async () => {
            if (!this.items.size) return;
            const ok = await confirmDialog({
                tone: 'danger',
                title: 'Vyprázdnit výkupní seznam?',
                message: `Odebere se ${this.summary()}. Tuto akci nelze vrátit.`,
                confirmLabel: 'Vyprázdnit',
            });
            if (ok) {
                this.items.clear();
                this.changed();
            }
        });
        for (const [selector, format, name] of [['#tray-csv', 'csv', 'tabulka pro Excel (CSV)'], ['#tray-geojson', 'geojson', 'GeoJSON pro GIS (QGIS, ArcGIS)']]) {
            this.$(selector).addEventListener('click', (e) => {
                e.preventDefault();
                if (this.items.size) this.confirmExport(format, name);
            });
        }
        this.$('#tray-fit').addEventListener('click', () => this.dispatchEvent(new CustomEvent('fit', { detail: [...this.items.values()] })));
        this.$('#tray-share').addEventListener('click', () => {
            if (this.items.size) this.dispatchEvent(new CustomEvent('share', { detail: [...this.items.keys()] }));
        });
        this.$('#tray-list').addEventListener('click', (e) => {
            const li = e.target.closest('li[data-id]');
            if (!li) return;
            const id = Number(li.dataset.id);
            if (e.target.closest('button')) this.remove(id);
            else this.dispatchEvent(new CustomEvent('open', { detail: { id } }));
        });
    }

    get ids() {
        return new Set(this.items.keys());
    }

    has(id) {
        return this.items.has(id);
    }

    async toggle(id) {
        if (this.items.has(id)) {
            this.remove(id);
            return false;
        }
        await this.add([id]);
        return true;
    }

    async add(ids) {
        const missing = ids.filter((id) => !this.items.has(id));
        if (!missing.length) return 0;
        const summaries = await api.parcels(missing);
        for (const s of summaries) this.items.set(s.id, s);
        if (summaries.length) this.changed(true);
        return summaries.length;
    }

    remove(id) {
        this.items.delete(id);
        this.changed();
    }

    summary() {
        const items = [...this.items.values()];
        const count = items.length;
        const total = items.reduce((sum, s) => sum + s.vymera, 0);
        return `<b>${count} ${plural(count, ['parcela', 'parcely', 'parcel'])}</b> · <b>${formatArea(total)}</b>`;
    }

    async confirmExport(format, name) {
        const date = new Date().toISOString().slice(0, 10);
        const ok = await confirmDialog({
            title: 'Stáhnout výkupní seznam?',
            message: `Stáhne se ${this.summary()} jako ${h(name)}.`,
            detail: `<code>vykupni-seznam-${date}.${format}</code>`,
            confirmLabel: 'Stáhnout',
        });
        if (!ok) return;
        const link = document.createElement('a');
        link.href = api.exportUrl([...this.items.keys()], format);
        link.download = `vykupni-seznam-${date}.${format}`;
        link.style.display = 'none';
        // Firefox vyžaduje, aby byl odkaz před kliknutím připojený v DOM
        document.body.append(link);
        link.click();
        link.remove();
    }

    toggleTray(force) {
        const tray = this.$('#tray');
        tray.hidden = force === undefined ? !tray.hidden : !force;
    }

    changed(bump = false) {
        localStorage.setItem(STORAGE_KEY, JSON.stringify([...this.items.values()]));
        this.render();
        if (bump) {
            const button = this.$('#tray-open');
            button.classList.remove('bump');
            void button.offsetWidth; // restart animace
            button.classList.add('bump');
        }
        this.dispatchEvent(new CustomEvent('change', { detail: this.ids }));
    }

    load() {
        try {
            const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');
            for (const s of stored) this.items.set(s.id, s);
        } catch {
            localStorage.removeItem(STORAGE_KEY);
        }
        this.render();
    }

    render() {
        const items = [...this.items.values()];
        const count = items.length;
        const total = items.reduce((sum, s) => sum + s.vymera, 0);
        this.$('#tray-count').textContent = String(count);
        this.$('#tray-open').classList.toggle('has', count > 0);
        this.$('#tray-summary').textContent = count
            ? `${count} ${plural(count, ['parcela', 'parcely', 'parcel'])} · ${formatArea(total)}`
            : 'Zatím prázdný';

        const breakdownEl = this.$('#tray-breakdown');
        if (count) {
            const byType = new Map();
            let protectedCount = 0;
            for (const s of items) {
                const kod = s.druh_pozemku?.kod ?? 14;
                const nazev = s.druh_pozemku?.nazev ?? 'ostatní';
                const prev = byType.get(kod) ?? { kod, nazev, vymera: 0 };
                prev.vymera += s.vymera;
                byType.set(kod, prev);
                if (s.ochrana?.length) protectedCount++;
            }
            const chips = [...byType.values()]
                .sort((a, b) => b.vymera - a.vymera)
                .slice(0, 4)
                .map((g) => `<span class="chip"><i style="background:${colorOf(g.kod)}"></i>${h(g.nazev)} · ${formatArea(g.vymera)}</span>`);
            if (protectedCount) {
                chips.push(`<span class="chip warn">${protectedCount}× s ochranou</span>`);
            }
            breakdownEl.innerHTML = chips.join('');
            breakdownEl.hidden = false;
        } else {
            breakdownEl.innerHTML = '';
            breakdownEl.hidden = true;
        }

        this.$('#tray-list').innerHTML = count
            ? items.map((s) => `
                <li data-id="${s.id}">
                    <i style="background:${colorOf(s.druh_pozemku?.kod)}"></i>
                    <span><span class="n">${h(s.oznaceni)}</span><span class="s">k. ú. ${h(s.ku.nazev)} · ${h(s.druh_pozemku?.nazev ?? '')}</span></span>
                    <span class="v">${formatArea(s.vymera)}</span>
                    <button title="Odebrat">×</button>
                </li>`).join('')
            : '<li class="tray-empty">Přidej parcely tlačítkem <b>Přidat do výkupu</b> v detailu, klávesou <kbd>S</kbd> nebo <kbd>Shift</kbd>+klikem do mapy. Seznam pak vyexportuješ do Excelu.</li>';

        const ids = items.map((s) => s.id);
        for (const [selector, format] of [['#tray-csv', 'csv'], ['#tray-geojson', 'geojson']]) {
            const link = this.$(selector);
            link.href = count ? api.exportUrl(ids, format) : '#';
            link.setAttribute('aria-disabled', String(!count));
        }
        this.$('#tray-fit').disabled = !count;
        this.$('#tray-share').disabled = !count;
        this.$('#tray-clear').disabled = !count;
    }
}
