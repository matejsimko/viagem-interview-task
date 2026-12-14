// Vstupní bod: propojí mapu, panely, vyhledávání a výkupní seznam.

import { api } from './api.js';
import { ParcelMap } from './map.js';
import { DetailPanel } from './detail.js';
import { Search } from './search.js';
import { Sidebar } from './sidebar.js';
import { Shortlist } from './shortlist.js';
import { escapeHtml as h, formatArea, formatDate, formatNumber } from './format.js';
import { LAND_TYPES } from './palette.js';

const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
const $ = (sel) => document.querySelector(sel);

async function start() {
    const meta = await api.meta();
    const parcelMap = await new ParcelMap('map', meta).init();
    const map = parcelMap.map;
    window.parcelMap = parcelMap; // pro ladění z konzole prohlížeče
    const detail = new DetailPanel($('#detail'));
    const sidebar = new Sidebar($('#sidebar'));
    const shortlist = new Shortlist();
    const search = new Search($('#search'), $('#search-results'));
    if (window.innerWidth <= 480) $('#search').placeholder = 'Parcela, adresa nebo obec…';

    // ---------- Úvod ----------
    $('#data-date').textContent = `Data ČÚZK k ${formatDate(meta.datum_dat)}`;
    $('#splash-note').textContent = `${formatNumber(meta.pocty.Parcela)} parcel · ${meta.pocty.KatastralniUzemi} katastrálních území`;
    renderAbout(meta);
    map.once('idle', () => {
        $('#splash').classList.add('done');
        parcelMap.intro(reducedMotion);
    });
    setTimeout(() => $('#splash').classList.add('done'), 6000);

    // ---------- Výběr parcely ----------
    let requestId = 0;
    async function openParcel(id, { fly = false } = {}) {
        if (!id) return;
        const current = ++requestId;
        detail.loading();
        try {
            const data = await api.parcel(id);
            if (current !== requestId) return; // mezitím uživatel klikl jinam
            detail.render(data, shortlist.has(data.id));
            detail.updateNeighbourButtons(shortlist.ids);
            parcelMap.select(data);
            if (fly) parcelMap.focus(data.bbox);
            setUrlParcel(data.id);
            document.title = `${data.oznaceni} · k. ú. ${data.ku.nazev} · Parcely Jičínsko`;
        } catch (error) {
            detail.error(error.message);
        }
    }

    function closeParcel() {
        requestId++;
        detail.close();
        parcelMap.select(null);
        setUrlParcel(null);
        document.title = 'Parcely Jičínsko · katastrální mapa pro výkup pozemků';
    }

    parcelMap.addEventListener('select', (e) => {
        openParcel(e.detail.id);
        // na mobilu detail vyjede zespodu a zakryl by parcelu – posunout ji do volného pruhu nad ním
        if (window.innerWidth <= 860) {
            const visibleTop = 120, visibleBottom = window.innerHeight * 0.38;
            map.easeTo({
                center: e.detail.lngLat,
                offset: [0, (visibleTop + visibleBottom) / 2 - window.innerHeight / 2],
                duration: reducedMotion ? 0 : 450,
            });
        }
    });
    parcelMap.addEventListener('toggle-shortlist', (e) => toggleShortlist(e.detail.id));
    detail.addEventListener('close', closeParcel);
    detail.addEventListener('open', (e) => openParcel(e.detail.id, { fly: true }));
    detail.addEventListener('shortlist', (e) => toggleShortlist(e.detail.id));
    detail.addEventListener('neighbour-shortlist', (e) => toggleShortlist(e.detail.id));
    detail.addEventListener('consolidate', async (e) => {
        try {
            const added = await shortlist.add(e.detail.ids);
            toast(added
                ? `Sceleno do výkupu: +${added} (celý blok ${formatArea(e.detail.totalArea)})`
                : 'Celý blok už je ve výkupním seznamu');
        } catch (error) {
            console.error(error);
            toast('Blok se nepodařilo přidat – zkus to znovu');
        }
    });
    detail.addEventListener('focus', () => detail.current && parcelMap.focus(detail.current.bbox));
    detail.addEventListener('copy', async () => {
        try {
            await navigator.clipboard.writeText(location.href);
            toast('Odkaz na parcelu zkopírován');
        } catch {
            toast('Odkaz se nepodařilo zkopírovat – zkopíruj ho z adresního řádku');
        }
    });

    // ---------- Výkupní seznam ----------
    async function toggleShortlist(id) {
        try {
            const added = await shortlist.toggle(id);
            toast(added ? 'Přidáno do výkupního seznamu' : 'Odebráno z výkupního seznamu');
        } catch (error) {
            console.error(error);
            toast('Parcelu se nepodařilo přidat – zkus to znovu');
        }
    }

    // Výpadek externího podkladu (OpenFreeMap, ČÚZK) nesmí projít potichu, ale ani zahltit hláškami.
    let lastMapError = 0;
    map.on('error', (e) => {
        console.warn(e.error);
        if (Date.now() - lastMapError < 15000) return;
        lastMapError = Date.now();
        toast('Část mapových podkladů se nepodařilo načíst – zkontroluj připojení');
    });
    shortlist.addEventListener('change', (e) => {
        parcelMap.setShortlist(e.detail);
        detail.updateNeighbourButtons(e.detail);
    });
    shortlist.addEventListener('open', (e) => openParcel(e.detail.id, { fly: true }));
    shortlist.addEventListener('fit', (e) => fitShortlist(e.detail));
    shortlist.addEventListener('share', async (e) => {
        const url = new URL(location.href);
        url.searchParams.delete('parcela');
        url.searchParams.set('vykup', e.detail.join(','));
        try {
            await navigator.clipboard.writeText(url.toString());
            toast('Odkaz na výkupní seznam zkopírován');
        } catch {
            history.replaceState(null, '', url);
            toast('Odkaz je v adresním řádku – zkopíruj ho odtud');
        }
    });
    function fitShortlist(items) {
        const points = items.map((s) => [s.bod.lon, s.bod.lat]);
        if (!points.length) return;
        const lons = points.map((p) => p[0]);
        const lats = points.map((p) => p[1]);
        parcelMap.focus([Math.min(...lons) - 0.002, Math.min(...lats) - 0.001, Math.max(...lons) + 0.002, Math.max(...lats) + 0.001]);
    }
    parcelMap.setShortlist(shortlist.ids);

    // ---------- Vyhledávání ----------
    search.addEventListener('choose', (e) => {
        const r = e.detail;
        if (r.typ === 'parcela' || (r.typ === 'adresa' && r.id)) {
            openParcel(r.id, { fly: true });
        } else if (r.bbox) {
            closeParcel();
            parcelMap.focus(r.bbox);
        } else if (r.bod) {
            parcelMap.flyTo(r.bod.lon, r.bod.lat);
        }
    });

    // ---------- Panel: filtry, radar, přehled ----------
    sidebar.addEventListener('filter', (e) => parcelMap.setActiveTypes(e.detail));
    sidebar.addEventListener('radar', (e) => {
        parcelMap.setRadar(e.detail.on, e.detail.minArea);
        if (e.detail.on && map.getZoom() < 11) toast('Radar: zelené jsou zemědělské pozemky – čím tmavší, tím větší');
    });
    sidebar.addEventListener('open', (e) => openParcel(e.detail.id, { fly: true }));

    let overviewKey = null;
    async function updateOverview(afterIdle = false) {
        const zoomedIn = map.getZoom() >= 11.5;
        const area = zoomedIn ? parcelMap.areaAtCenter() : null;
        if (zoomedIn && !area && !afterIdle) {
            // hranice území v novém výřezu ještě nemusí být vykreslené – rozhodnout až po načtení dlaždic
            map.once('idle', () => updateOverview(true));
            return;
        }
        const key = area ? `ku:${area.kod}` : 'okres';
        if (key === overviewKey) return;
        overviewKey = key;
        try {
            if (area) {
                const stats = await api.area(area.kod);
                if (overviewKey !== key) return;
                sidebar.renderOverview(stats, { eyebrow: 'Katastrální území', title: stats.nazev, subtitle: `obec ${stats.obec}` });
            } else {
                const stats = await api.district();
                if (overviewKey !== key) return;
                sidebar.renderOverview(stats, { eyebrow: 'Okres', title: 'Jičín', subtitle: `${meta.pocty.Obec} obcí · ${meta.pocty.KatastralniUzemi} katastrálních území` });
            }
        } catch (error) {
            console.error(error);
            overviewKey = null;
        }
    }
    parcelMap.addEventListener('moveend', () => updateOverview());
    map.once('idle', () => updateOverview(true));

    // ---------- Podklad ----------
    for (const button of document.querySelectorAll('[data-basemap]')) {
        button.addEventListener('click', () => {
            for (const b of document.querySelectorAll('[data-basemap]')) {
                b.classList.toggle('active', b === button);
                b.setAttribute('aria-checked', String(b === button));
            }
            parcelMap.setBasemap(button.dataset.basemap);
            document.body.classList.toggle('theme-tma', button.dataset.basemap === 'tma');
        });
    }
    $('#kn-overlay').addEventListener('change', (e) => {
        parcelMap.setKnOverlay(e.target.checked);
        if (e.target.checked && map.getZoom() < 13) toast('Katastrální mapu ČÚZK uvidíš po přiblížení (zoom 13+)');
    });

    // ---------- Tooltip ----------
    const tooltip = $('#tooltip');
    const typeName = (kod) => LAND_TYPES.find((t) => t.kod === kod || t.alias?.includes(kod))?.nazev ?? '';
    parcelMap.addEventListener('hover', (e) => {
        if (!e.detail || matchMedia('(pointer: coarse)').matches) {
            tooltip.hidden = true;
            return;
        }
        const p = e.detail.feature.properties;
        const label = p.c ? (p.s ? h(p.c) : `parc. č. ${h(p.c)}`) : 'Parcela';
        tooltip.innerHTML = `<b>${label}</b><br>${h(typeName(p.d))} · ${formatArea(p.v)}<br><small>klik = detail · shift+klik = do výkupu</small>`;
        tooltip.hidden = false;
        const { clientX, clientY } = e.detail.original;
        // u pravého/dolního okraje tooltip přehodit na druhou stranu kurzoru
        const flipX = clientX + 16 + tooltip.offsetWidth > window.innerWidth - (detail.isOpen ? 430 : 10);
        const flipY = clientY + 16 + tooltip.offsetHeight > window.innerHeight - 10;
        const x = flipX ? clientX - 16 - tooltip.offsetWidth : clientX + 16;
        const y = flipY ? clientY - 16 - tooltip.offsetHeight : clientY + 16;
        tooltip.style.transform = `translate(${x}px, ${y}px)`;
    });
    map.on('click', () => { tooltip.hidden = true; });
    map.on('movestart', () => { tooltip.hidden = true; });

    // ---------- Klávesnice ----------
    document.addEventListener('keydown', (e) => {
        if (document.querySelector('dialog[open]')) return; // otevřený dialog si klávesy obslouží sám
        const typing = e.target.matches('input, textarea');
        if (e.key === '/' && !typing) {
            e.preventDefault();
            search.focus();
        } else if (e.key === 'Escape' && !typing) {
            if (!$('#tray').hidden) shortlist.toggleTray(false);
            else if (detail.isOpen) closeParcel();
        } else if ((e.key === 's' || e.key === 'S') && !typing && detail.current && !e.metaKey && !e.ctrlKey) {
            toggleShortlist(detail.current.id);
        }
    });

    // ---------- Stav: fps, zoom, načítání ----------
    monitor(map);

    // ---------- Odkaz na parcelu nebo výkupní seznam v URL ----------
    const params = new URLSearchParams(location.search);
    const initial = params.get('parcela');
    const sharedList = params.get('vykup');
    if (sharedList) {
        const ids = sharedList.split(',').map(Number).filter((n) => Number.isInteger(n) && n > 0);
        if (ids.length) {
            map.once('idle', async () => {
                try {
                    await shortlist.add(ids);
                    if (!initial) shortlist.toggleTray(true);
                    if (!parcelMap.hadInitialPosition) fitShortlist([...shortlist.items.values()]);
                    toast(`Načten sdílený výkupní seznam (${shortlist.items.size})`);
                } catch (error) {
                    console.error(error);
                    toast('Sdílený seznam se nepodařilo načíst');
                }
            });
        }
    }
    if (initial) map.once('idle', () => openParcel(Number(initial), { fly: !parcelMap.hadInitialPosition }));
}

function setUrlParcel(id) {
    const url = new URL(location.href);
    if (id) url.searchParams.set('parcela', id);
    else url.searchParams.delete('parcela');
    history.replaceState(null, '', url);
}

/** Měří snímky za sekundu během pohybu mapy – důkaz plynulosti přímo v UI. */
function monitor(map) {
    const status = $('#status');
    const fpsEl = $('#status-fps');
    const zoomEl = $('#status-zoom');
    const textEl = $('#status-text');
    let frames = 0;
    let last = performance.now();
    let moving = false;

    map.on('movestart', () => { moving = true; frames = 0; last = performance.now(); });
    map.on('render', () => { if (moving) frames++; });
    map.on('moveend', () => { moving = false; });
    setInterval(() => {
        const now = performance.now();
        if (moving && now - last > 250) {
            const fps = Math.min(120, Math.round((frames * 1000) / (now - last)));
            fpsEl.textContent = `${fps} fps`;
            frames = 0;
            last = now;
        }
        zoomEl.textContent = `zoom ${map.getZoom().toFixed(1)}`;
        const loading = !map.areTilesLoaded();
        status.classList.toggle('busy', loading);
        textEl.textContent = loading ? 'Načítám dlaždice…' : (map.getZoom() < 8 ? 'Přibliž na okres Jičín' : 'Vše načteno');
    }, 250);
}

let toastTimer;
function toast(message) {
    const el = $('#toast');
    el.textContent = message;
    el.hidden = true;
    void el.offsetWidth;
    el.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.hidden = true; }, 2400);
}

function renderAbout(meta) {
    const c = meta.pocty;
    $('#about-stats').innerHTML = [
        [formatNumber(c.Parcela), 'parcel'],
        [formatNumber(c.StavebniObjekt), 'budov'],
        [formatNumber(c.AdresniMisto), 'adresních míst'],
        [`${c.Obec} / ${c.KatastralniUzemi}`, 'obcí / katastrálních území'],
    ].map(([v, l]) => `<li><b>${v}</b>${l}</li>`).join('');
    const about = $('#about');
    $('#about-open').addEventListener('click', () => about.showModal());
    about.addEventListener('click', (e) => { if (e.target === about) about.close(); });
}

start().catch((error) => {
    console.error(error);
    $('#splash-note').textContent = `Aplikaci se nepodařilo spustit: ${error.message}`;
});
