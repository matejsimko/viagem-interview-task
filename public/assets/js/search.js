// Vyhledávací pole s našeptávačem (klávesnice: šipky, Enter, Esc).

import { api } from './api.js';
import { escapeHtml as h } from './format.js';

const ICON_TEXT = { parcela: 'PAR', adresa: 'ADR', ku: 'KÚ', obec: 'OBEC' };

export class Search extends EventTarget {
    constructor(input, list) {
        super();
        this.input = input;
        this.list = list;
        this.results = [];
        this.active = -1;
        this.controller = null;
        this.timer = null;

        input.addEventListener('input', () => this.schedule());
        input.addEventListener('keydown', (e) => this.onKey(e));
        input.addEventListener('focus', () => this.results.length && this.show());
        input.addEventListener('blur', () => setTimeout(() => this.hide(), 150));
        list.addEventListener('mousedown', (e) => {
            const item = e.target.closest('li[data-index]');
            if (item) {
                e.preventDefault();
                this.choose(Number(item.dataset.index));
            }
        });
    }

    focus() {
        this.input.focus();
        this.input.select();
    }

    schedule() {
        clearTimeout(this.timer);
        const q = this.input.value.trim();
        if (q.length < 1) {
            this.results = [];
            this.hide();
            return;
        }
        this.timer = setTimeout(() => this.run(q), 160);
    }

    async run(q) {
        this.controller?.abort();
        this.controller = new AbortController();
        try {
            this.results = await api.search(q, this.controller.signal);
            this.active = this.results.length ? 0 : -1;
            this.render(q);
        } catch (error) {
            if (error.name !== 'AbortError') console.error(error);
        }
    }

    render(q) {
        if (!this.results.length) {
            this.list.innerHTML = `<li class="r-empty">Nic nenalezeno pro „${h(q)}“. Zkus parcelní číslo s územím (např. <b>355 Jičín</b>), adresu nebo obec.</li>`;
        } else {
            this.list.innerHTML = this.results.map((r, i) => `
                <li role="option" data-index="${i}" aria-selected="${i === this.active}">
                    <span class="r-icon r-${r.typ}">${ICON_TEXT[r.typ] ?? ''}</span>
                    <span><span class="r-title">${h(r.nazev)}</span><br><span class="r-sub">${h(r.popis)}</span></span>
                </li>`).join('');
        }
        this.show();
    }

    onKey(e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (!this.results.length) return;
            const step = e.key === 'ArrowDown' ? 1 : -1;
            this.active = (this.active + step + this.results.length) % this.results.length;
            this.list.querySelectorAll('li[data-index]').forEach((li, i) => {
                li.setAttribute('aria-selected', String(i === this.active));
                if (i === this.active) li.scrollIntoView({ block: 'nearest' });
            });
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (this.active >= 0) this.choose(this.active);
        } else if (e.key === 'Escape') {
            this.hide();
            this.input.blur();
        }
    }

    choose(index) {
        const result = this.results[index];
        if (!result) return;
        this.hide();
        this.input.blur();
        this.dispatchEvent(new CustomEvent('choose', { detail: result }));
    }

    show() {
        this.list.hidden = false;
        this.input.setAttribute('aria-expanded', 'true');
    }

    hide() {
        this.list.hidden = true;
        this.input.setAttribute('aria-expanded', 'false');
    }
}
