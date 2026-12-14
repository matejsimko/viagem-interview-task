// Levý panel: přehled území (okres nebo k. ú. ve středu mapy), legenda/filtr, výkupní radar.

import { LAND_TYPES, colorOf } from './palette.js';
import { escapeHtml as h, formatArea, formatBigArea, formatNumber, formatPercent } from './format.js';

/** Kroky posuvníku minimální výměry (m²). */
export const AREA_STEPS = [0, 500, 1000, 2000, 3000, 5000, 7500, 10000, 20000, 30000, 50000, 75000, 100000];

export class Sidebar extends EventTarget {
    constructor(root) {
        super();
        this.root = root;
        this.$ = (sel) => root.querySelector(sel);
        this.active = new Set(LAND_TYPES.map((t) => t.kod));
        this.stats = null;

        this.$('#sidebar-toggle').addEventListener('click', () => this.toggle());
        this.$('#legend').addEventListener('click', (e) => {
            const li = e.target.closest('li[data-kod]');
            if (li) this.toggleType(Number(li.dataset.kod), e.altKey || e.metaKey);
        });
        this.$('#legend-all').addEventListener('click', () => {
            this.active = new Set(LAND_TYPES.map((t) => t.kod));
            this.emitFilter();
        });
        this.$('#radar').addEventListener('change', () => this.emitRadar());
        this.$('#min-area').addEventListener('input', () => this.emitRadar());
        this.$('#toplist').addEventListener('click', (e) => {
            const li = e.target.closest('li[data-id]');
            if (li) this.dispatchEvent(new CustomEvent('open', { detail: { id: Number(li.dataset.id) } }));
        });
        this.$('#donut').addEventListener('click', (e) => {
            const kod = e.target.dataset?.kod;
            if (kod) this.toggleType(Number(kod), true);
        });
        this.renderLegend();
        this.emitRadar(false);
    }

    toggle(force) {
        const collapsed = this.root.classList.toggle('collapsed', force);
        this.$('#sidebar-toggle').setAttribute('aria-expanded', String(!collapsed));
    }

    /** Klik = zapnout/vypnout druh; Alt/⌘+klik (nebo klik do grafu) = zobrazit jen tento druh. */
    toggleType(kod, solo) {
        if (solo) {
            const onlyThis = this.active.size === 1 && this.active.has(kod);
            this.active = onlyThis ? new Set(LAND_TYPES.map((t) => t.kod)) : new Set([kod]);
        } else if (this.active.has(kod)) {
            this.active.delete(kod);
        } else {
            this.active.add(kod);
        }
        this.emitFilter();
    }

    emitFilter() {
        this.renderLegend();
        const all = this.active.size === LAND_TYPES.length;
        const codes = all ? null : LAND_TYPES.filter((t) => this.active.has(t.kod)).flatMap((t) => [t.kod, ...(t.alias ?? [])]);
        this.dispatchEvent(new CustomEvent('filter', { detail: codes }));
    }

    emitRadar(dispatch = true) {
        const slider = this.$('#min-area');
        const minArea = AREA_STEPS[Number(slider.value)];
        slider.style.setProperty('--p', `${(Number(slider.value) / (AREA_STEPS.length - 1)) * 100}%`);
        this.$('#min-area-out').textContent = minArea === 0 ? 'bez omezení' : `od ${formatArea(minArea)}`;
        if (dispatch) {
            this.dispatchEvent(new CustomEvent('radar', { detail: { on: this.$('#radar').checked, minArea } }));
        }
    }

    setRadar(on) {
        this.$('#radar').checked = on;
        this.emitRadar();
    }

    renderLegend() {
        const byType = new Map((this.stats?.druhy ?? []).map((d) => [d.kod, d]));
        const total = this.stats?.vymera_celkem ?? 0;
        this.$('#legend').innerHTML = LAND_TYPES.map((t) => {
            const area = [t.kod, ...(t.alias ?? [])].reduce((sum, k) => sum + (byType.get(k)?.vymera ?? 0), 0);
            return `
                <li data-kod="${t.kod}" class="${this.active.has(t.kod) ? '' : 'off'}" title="Klik: zapnout/vypnout · Alt+klik: jen tento druh">
                    <span class="sw" style="background:${t.color}"></span>
                    <span class="name">${h(t.nazev)}</span>
                    <span class="val">${total ? formatPercent(area, total) : ''}</span>
                </li>`;
        }).join('');
    }

    /** Přehled území: KPI, prstencový graf a největší zemědělské parcely. */
    renderOverview(stats, { eyebrow, title, subtitle }) {
        this.stats = stats;
        this.$('#overview-eyebrow').textContent = eyebrow;
        this.$('#overview-title').innerHTML = `${h(title)}${subtitle ? `<small>${h(subtitle)}</small>` : ''}`;
        this.$('#kpi-count').textContent = formatNumber(stats.pocet_parcel);
        this.$('#kpi-area').textContent = formatBigArea(stats.vymera_celkem);
        this.$('#kpi-agri').textContent = formatPercent(stats.vymera_zemedelska, stats.vymera_celkem);
        this.renderDonut(stats);
        this.renderLegend();
        this.$('#toplist').innerHTML = stats.nejvetsi_zemedelske.map((p) => `
            <li data-id="${p.id}">
                <span><span class="t-name">${h(p.oznaceni)}</span><span class="t-sub">${h(p.ku)} · ${h(p.druh)}</span></span>
                <span class="t-val">${formatArea(p.vymera)}</span>
            </li>`).join('') || '<li class="t-sub">Žádné zemědělské pozemky.</li>';
    }

    renderDonut(stats) {
        const svg = this.$('#donut');
        const r = 50;
        const circumference = 2 * Math.PI * r;
        const total = stats.vymera_celkem || 1;
        let offset = 0;
        // sloučit staré kódy TTP (8) do 7, aby barvy odpovídaly legendě
        const merged = new Map();
        for (const d of stats.druhy) {
            const key = d.kod === 8 ? 7 : d.kod;
            merged.set(key, (merged.get(key) ?? 0) + d.vymera);
        }
        const parts = [...merged.entries()].sort((a, b) => b[1] - a[1]);
        svg.innerHTML = `<circle cx="60" cy="60" r="${r}" stroke="#eef0f6" style="pointer-events:none"></circle>` + parts.map(([kod, vymera]) => {
            const length = (vymera / total) * circumference;
            const gap = parts.length > 1 ? Math.min(1.5, length / 3) : 0;
            const circle = `<circle cx="60" cy="60" r="${r}" data-kod="${kod}" stroke="${colorOf(kod)}"
                stroke-dasharray="${Math.max(0, length - gap)} ${circumference}" stroke-dashoffset="${-offset}">
                <title>${h(LAND_TYPES.find((t) => t.kod === kod)?.nazev ?? '')}: ${formatPercent(vymera, total)}</title></circle>`;
            offset += length;
            return circle;
        }).join('');
        const [topKod, topArea] = parts[0] ?? [2, 0];
        this.$('#donut-value').textContent = formatPercent(topArea, total);
        this.$('#donut-label').textContent = LAND_TYPES.find((t) => t.kod === topKod)?.nazev ?? '';
    }
}
