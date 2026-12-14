// Boční panel s detailem parcely.

import { colorOf } from './palette.js';
import { escapeHtml as h, formatArea, formatDate, formatNumber } from './format.js';

const ICONS = {
    plus: '<svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>',
    check: '<svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
    link: '<svg viewBox="0 0 24 24"><path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1"/></svg>',
    target: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="7"/><path d="M12 2v4M12 18v4M2 12h4M18 12h4"/></svg>',
    doc: '<svg viewBox="0 0 24 24"><path d="M7 3h7l5 5v13H7z"/><path d="M14 3v5h5M10 13h6M10 17h6"/></svg>',
    pin: '<svg viewBox="0 0 24 24"><path d="M12 21s-7-6.5-7-12a7 7 0 0 1 14 0c0 5.5-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/></svg>',
    globe: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18"/></svg>',
};

export class DetailPanel extends EventTarget {
    constructor(root) {
        super();
        this.root = root;
        this.body = root.querySelector('#detail-body');
        this.current = null;
        root.querySelector('#detail-close').addEventListener('click', () => this.dispatchEvent(new Event('close')));
        this.body.addEventListener('click', (e) => this.onClick(e));
    }

    get isOpen() {
        return !this.root.hidden;
    }

    loading() {
        this.root.hidden = false;
        if (!this.current) {
            this.body.innerHTML = '<div class="skeleton"><i></i><i></i><i style="width:70%"></i><i></i><i style="width:40%"></i></div>';
        }
        this.body.classList.add('loading');
    }

    close() {
        this.root.hidden = true;
        this.current = null;
    }

    error(message) {
        this.body.classList.remove('loading');
        this.body.innerHTML = `<p class="muted-note">Detail se nepodařilo načíst: ${h(message)}</p>`;
    }

    render(p, inShortlist) {
        this.current = p;
        this.root.hidden = false;
        this.body.classList.remove('loading');
        const druh = p.druh_pozemku?.nazev ?? 'neuvedeno';
        const vyuziti = p.zpusob_vyuziti?.nazev;
        const bpejTotal = p.bpej.reduce((sum, b) => sum + b.vymera, 0);
        const zastavena = p.budovy.reduce((sum, b) => sum + (b.zastavena_plocha ?? 0), 0);

        this.body.innerHTML = `
            <div class="d-head">
                <div class="eyebrow">${p.stavebni ? 'Stavební parcela' : 'Pozemková parcela'}</div>
                <h2 class="d-title">${h(p.oznaceni)}</h2>
                <div class="d-sub">k. ú. ${h(p.ku.nazev)} (${p.ku.kod}) · obec ${h(p.obec)}</div>
                <div class="d-chips">
                    <span class="chip"><i style="background:${colorOf(p.druh_pozemku?.kod)}"></i>${h(druh)}</span>
                    ${p.zemedelska_puda ? '<span class="chip green">zemědělská půda</span>' : ''}
                    ${p.ochrana.length ? `<span class="chip warn">${p.ochrana.length} ${p.ochrana.length === 1 ? 'způsob ochrany' : 'způsoby ochrany'}</span>` : ''}
                </div>
            </div>

            <div class="d-hero">
                <div class="d-stat wide"><b>${formatArea(p.vymera)}</b><span>výměra dle katastru${p.vymera >= 10000 ? ` · ${formatNumber(p.vymera)} m²` : ''}</span></div>
                <div class="d-stat"><b>${h(vyuziti ?? '—')}</b><span>způsob využití</span></div>
                <div class="d-stat"><b>${p.budovy.length || '—'}</b><span>${p.budovy.length ? `${p.budovy.length === 1 ? 'budova' : 'budovy'}${zastavena ? ` · ${formatArea(zastavena)} zastavěno` : ''}` : 'bez budovy'}</span></div>
            </div>

            <div class="d-actions">
                <button class="btn ${inShortlist ? 'added' : 'primary'}" data-action="shortlist">
                    ${inShortlist ? ICONS.check + 'Ve výkupním seznamu' : ICONS.plus + 'Přidat do výkupu'}
                </button>
                <button class="btn ghost" data-action="focus" title="Přiblížit na parcelu">${ICONS.target}</button>
                <button class="btn ghost" data-action="copy" title="Kopírovat odkaz">${ICONS.link}</button>
            </div>

            ${p.bpej.length ? `
            <section class="d-section">
                <h4>Bonita půdy (BPEJ)</h4>
                <div class="bpej">
                    ${p.bpej.map((b) => `
                        <div class="bpej-row" title="Klimatický region ${b.klimaticky_region}, hlavní půdní jednotka ${b.hlavni_pudni_jednotka}">
                            <code>${h(b.kod)}</code>
                            <div class="bar"><i style="width:${Math.max(4, (b.vymera / bpejTotal) * 100).toFixed(1)}%"></i></div>
                            <span>${formatArea(b.vymera)}</span>
                        </div>`).join('')}
                </div>
                <p class="muted-note">BPEJ určuje kvalitu zemědělské půdy a podle ní i úřední cenu pozemku. První číslice = klimatický region, další dvě = hlavní půdní jednotka.</p>
            </section>` : ''}

            <section class="d-section">
                <h4>Údaje z katastru</h4>
                <dl class="d-rows">
                    <div><dt>Parcelní číslo</dt><dd>${h(p.oznaceni)}</dd></div>
                    <div><dt>Druh pozemku</dt><dd>${h(druh)}</dd></div>
                    ${vyuziti ? `<div><dt>Způsob využití</dt><dd>${h(vyuziti)}</dd></div>` : ''}
                    <div><dt>Výměra</dt><dd>${formatNumber(p.vymera)} m²</dd></div>
                    <div><dt>Katastrální území</dt><dd>${h(p.ku.nazev)} [${p.ku.kod}]</dd></div>
                    <div><dt>Platnost údajů od</dt><dd>${formatDate(p.plati_od)}</dd></div>
                    <div><dt>ID parcely (ISKN)</dt><dd>${p.id}</dd></div>
                    ${p.ochrana.map((o) => `<div><dt>Ochrana</dt><dd>${h(o.nazev)}</dd></div>`).join('')}
                </dl>
            </section>

            ${p.budovy.length ? `
            <section class="d-section">
                <h4>Budovy na parcele</h4>
                ${p.budovy.map((b) => `
                    <div class="building">
                        <b>${h(b.vyuziti ?? b.typ ?? 'Stavba')}</b>${b.cisla_domovni ? ` · č. ${h(b.cisla_domovni)}` : ''}
                        ${b.adresy.map((a) => `<div class="addr">${h(a)}</div>`).join('')}
                        <div class="meta">
                            ${b.typ ? `<span>${h(b.typ)}</span>` : ''}
                            ${b.zastavena_plocha ? `<span>${formatNumber(b.zastavena_plocha)} m² zastavěno</span>` : ''}
                            ${b.pocet_podlazi ? `<span>${b.pocet_podlazi} podl.</span>` : ''}
                            ${b.pocet_bytu ? `<span>${b.pocet_bytu} ${b.pocet_bytu === 1 ? 'byt' : 'bytů'}</span>` : ''}
                        </div>
                    </div>`).join('')}
            </section>` : ''}

            ${p.sousede.length ? this.renderNeighboursSection(p) : ''}

            <section class="d-section">
                <h4>Odkazy</h4>
                <div class="links">
                    <a href="${h(p.odkazy.nahlizeni)}" target="_blank" rel="noopener">${ICONS.doc}Nahlížení do KN<br><small>vlastník, LV</small></a>
                    <a href="${h(p.odkazy.mapy_cz)}" target="_blank" rel="noopener">${ICONS.pin}Mapy.com<br><small>letecky</small></a>
                    <a href="${h(p.odkazy.google)}" target="_blank" rel="noopener">${ICONS.globe}Google<br><small>Street View</small></a>
                </div>
                <p class="muted-note">Vlastníky a listy vlastnictví ČÚZK jako otevřená data neposkytuje – odkaz vede přímo na parcelu v Nahlížení do katastru.</p>
            </section>
        `;
    }

    /** Blok pro scelování: aktuální parcela + sousední zemědělské (nebo všichni sousedé u nezemědělské). */
    consolidationBlock(p) {
        const agriNeighbours = p.sousede.filter((s) => s.zemedelska_puda);
        const useAgri = p.zemedelska_puda && agriNeighbours.length > 0;
        const members = useAgri ? [p, ...agriNeighbours] : [p, ...p.sousede];
        return {
            ids: members.map((m) => m.id),
            totalArea: members.reduce((sum, m) => sum + m.vymera, 0),
            label: useAgri ? 'Scelit zemědělský blok' : 'Scelit blok',
        };
    }

    renderNeighboursSection(p) {
        const block = this.consolidationBlock(p);
        return `
            <section class="d-section">
                <div class="d-section-head">
                    <h4>Sousední parcely (${p.sousede.length})</h4>
                    <button class="link-btn" data-action="consolidate" title="Přidat parcelu i sousedy do výkupního seznamu">
                        + ${block.label} (${formatArea(block.totalArea)})
                    </button>
                </div>
                <div class="neighbours">
                    ${p.sousede.map((s) => `
                        <div class="neighbour" data-id="${s.id}" data-lon="${s.bod.lon}" data-lat="${s.bod.lat}">
                            <i style="background:${colorOf(s.druh_pozemku?.kod)}"></i>
                            <b>${h(s.oznaceni)}<span> · ${h(s.druh_pozemku?.nazev ?? '')}</span></b>
                            <span>${formatArea(s.vymera)}</span>
                            <button class="add" data-action="neighbour-shortlist" data-id="${s.id}" title="Přidat do výkupního seznamu">+</button>
                        </div>`).join('')}
                </div>
                <p class="muted-note">Pro scelování pozemků: přidej jednotlivé sousedy tlačítkem + nebo celý blok jedním klikem.</p>
            </section>`;
    }

    /** Označí sousedy, kteří už jsou ve výkupním seznamu. */
    updateNeighbourButtons(shortlist) {
        for (const button of this.body.querySelectorAll('[data-action="neighbour-shortlist"]')) {
            const inList = shortlist.has(Number(button.dataset.id));
            button.classList.toggle('in', inList);
            button.textContent = inList ? '✓' : '+';
        }
        const main = this.body.querySelector('[data-action="shortlist"]');
        if (main && this.current) {
            const inList = shortlist.has(this.current.id);
            main.classList.toggle('added', inList);
            main.classList.toggle('primary', !inList);
            main.innerHTML = inList ? ICONS.check + 'Ve výkupním seznamu' : ICONS.plus + 'Přidat do výkupu';
        }
        const consolidate = this.body.querySelector('[data-action="consolidate"]');
        if (consolidate && this.current) {
            const block = this.consolidationBlock(this.current);
            const allIn = block.ids.every((id) => shortlist.has(id));
            consolidate.textContent = allIn
                ? `✓ Blok v seznamu (${formatArea(block.totalArea)})`
                : `+ ${block.label} (${formatArea(block.totalArea)})`;
            consolidate.disabled = allIn;
        }
    }

    onClick(e) {
        const action = e.target.closest('[data-action]');
        if (action) {
            e.stopPropagation();
            if (action.dataset.action === 'consolidate' && this.current) {
                this.dispatchEvent(new CustomEvent('consolidate', { detail: this.consolidationBlock(this.current) }));
                return;
            }
            const detail = { id: Number(action.dataset.id ?? this.current?.id) };
            this.dispatchEvent(new CustomEvent(action.dataset.action, { detail }));
            return;
        }
        const neighbour = e.target.closest('.neighbour');
        if (neighbour) {
            this.dispatchEvent(new CustomEvent('open', { detail: { id: Number(neighbour.dataset.id) } }));
        }
    }
}
