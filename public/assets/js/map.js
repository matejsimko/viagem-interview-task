// Mapa: podklad, vrstvy parcel z PHP dlaždic, stavy (hover/výběr/seznam), podklady a filtry.

import { AGRI_CODES, colorExpression } from './palette.js';

const BASE_STYLE_URL = 'https://tiles.openfreemap.org/styles/positron';
const FALLBACK_GLYPHS = 'https://tiles.openfreemap.org/fonts/{fontstack}/{range}.pbf';
const ORTOFOTO = 'https://ags.cuzk.gov.cz/arcgis1/rest/services/ORTOFOTO_WM/MapServer/tile/{z}/{y}/{x}';
const KN_WMS = 'https://services.cuzk.gov.cz/wms/local-km-wms.asp?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap'
    + '&LAYERS=KN&STYLES=&CRS=EPSG:3857&BBOX={bbox-epsg-3857}&WIDTH=512&HEIGHT=512&FORMAT=image/png&TRANSPARENT=true';

const SRC = 'katastr';
const FONT = ['Noto Sans Regular'];
const FONT_BOLD = ['Noto Sans Bold'];

/** Průhlednost výplně parcel podle podkladu a zoomu. */
const FILL_OPACITY = {
    mapa: ['interpolate', ['linear'], ['zoom'], 8, 0.78, 12, 0.62, 15, 0.42, 18, 0.28],
    letecka: ['interpolate', ['linear'], ['zoom'], 8, 0.55, 12, 0.3, 15, 0.12, 18, 0.05],
    tma: ['interpolate', ['linear'], ['zoom'], 8, 0.85, 12, 0.7, 15, 0.5, 18, 0.35],
};
const LINE_COLOR = { mapa: 'rgba(1, 0, 86, 0.38)', letecka: 'rgba(255, 248, 200, 0.85)', tma: 'rgba(220, 230, 255, 0.4)' };
const LABEL_COLOR = { mapa: '#010056', letecka: '#ffffff', tma: '#e8ecff' };
const LABEL_HALO = { mapa: 'rgba(255,255,255,0.9)', letecka: 'rgba(1,0,86,0.85)', tma: 'rgba(5,6,40,0.9)' };

export class ParcelMap extends EventTarget {
    constructor(container, meta) {
        super();
        this.meta = meta;
        this.containerId = container;
        this.basemap = 'mapa';
        this.hoverId = null;
        this.selectedId = null;
        this.neighbourIds = [];
        this.shortlist = new Set();
        this.activeTypes = null; // null = všechny druhy
        this.radar = { on: false, minArea: 0 };
        // MapLibre si pozici do URL zapíše hned po načtení – proto si to zjistíme předem
        this.hadInitialPosition = location.hash.includes('mapa=');
    }

    async init() {
        const style = await loadBaseStyle();
        this.baseLayerIds = style.layers.map((l) => l.id);
        this.baseSymbolIds = style.layers.filter((l) => l.type === 'symbol').map((l) => l.id);

        const [w, s, e, n] = this.meta.bbox;
        this.bounds = [[w, s], [e, n]];

        this.map = new maplibregl.Map({
            container: this.containerId,
            style,
            center: [15.45, 49.85],
            zoom: 6.4,
            minZoom: 6,
            maxZoom: 20,
            maxBounds: [[w - 1.2, s - 0.8], [e + 1.2, n + 0.8]],
            hash: 'mapa',
            attributionControl: { compact: true },
            dragRotate: false,
            pitchWithRotate: false,
            fadeDuration: 180,
        });
        this.map.touchZoomRotate.disableRotation();
        this.map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
        this.map.addControl(new maplibregl.ScaleControl({ unit: 'metric' }), 'bottom-right');

        await new Promise((resolve) => this.map.once('load', resolve));
        this.addLayers();
        this.bindEvents();
        return this;
    }

    /** Úvodní přelet z celé ČR na okres – jen pokud URL neříká jinak. */
    intro(reducedMotion) {
        if (this.hadInitialPosition) return;
        this.map.fitBounds(this.bounds, {
            padding: this.padding(),
            duration: reducedMotion ? 0 : 2200,
            essential: true,
            curve: 1.6,
        });
    }

    padding() {
        const wide = window.innerWidth > 860;
        return wide ? { top: 90, bottom: 80, left: 380, right: 60 } : { top: 80, bottom: 80, left: 20, right: 20 };
    }

    addLayers() {
        const map = this.map;
        const firstBaseSymbol = this.baseSymbolIds[0];
        const origin = location.origin;

        map.addSource('ortofoto', {
            type: 'raster', tiles: [ORTOFOTO], tileSize: 256, maxzoom: 20,
            attribution: '<a href="https://www.cuzk.gov.cz" target="_blank">Ortofoto © ČÚZK</a>',
        });
        map.addSource('kn-wms', {
            type: 'raster', tiles: [KN_WMS], tileSize: 512, minzoom: 13,
            attribution: '<a href="https://services.cuzk.gov.cz" target="_blank">Katastrální mapa © ČÚZK</a>',
        });
        map.addSource(SRC, {
            type: 'vector',
            tiles: [origin + this.meta.dlazdice.url],
            minzoom: this.meta.dlazdice.minzoom,
            maxzoom: this.meta.dlazdice.maxzoom,
            attribution: '<a href="https://www.cuzk.gov.cz" target="_blank">Data RÚIAN © ČÚZK</a>',
        });
        map.addSource('vyber', { type: 'geojson', data: emptyFc() });

        // Podkladové rastry pod parcelami, ale nad podkladem positron
        map.addLayer({ id: 'ortofoto', type: 'raster', source: 'ortofoto', layout: { visibility: 'none' } }, firstBaseSymbol);

        map.addLayer({
            id: 'parcely-fill', type: 'fill', source: SRC, 'source-layer': 'parcely',
            paint: { 'fill-color': colorExpression(), 'fill-opacity': FILL_OPACITY.mapa, 'fill-antialias': false },
        }, firstBaseSymbol);
        map.addLayer({
            id: 'parcely-state-fill', type: 'fill', source: SRC, 'source-layer': 'parcely',
            paint: {
                'fill-color': ['case', ['boolean', ['feature-state', 'vykup'], false], '#09CE02', '#2790CF'],
                'fill-opacity': ['case',
                    ['boolean', ['feature-state', 'selected'], false], 0.35,
                    ['boolean', ['feature-state', 'vykup'], false], 0.45,
                    ['boolean', ['feature-state', 'hover'], false], 0.2,
                    0],
            },
        }, firstBaseSymbol);
        map.addLayer({
            id: 'parcely-line', type: 'line', source: SRC, 'source-layer': 'parcely', minzoom: 12.5,
            paint: {
                'line-color': LINE_COLOR.mapa,
                'line-width': ['interpolate', ['linear'], ['zoom'], 12.5, 0.15, 15, 0.6, 18, 1.3],
            },
        }, firstBaseSymbol);
        map.addLayer({
            id: 'budovy', type: 'fill', source: SRC, 'source-layer': 'budovy', minzoom: 14,
            paint: {
                'fill-color': '#010056',
                'fill-opacity': ['interpolate', ['linear'], ['zoom'], 14, 0, 15, 0.42, 18, 0.55],
                'fill-outline-color': 'rgba(255,255,255,0.5)',
            },
        }, firstBaseSymbol);
        map.addLayer({ id: 'kn-wms', type: 'raster', source: 'kn-wms', minzoom: 13, layout: { visibility: 'none' }, paint: { 'raster-opacity': 0.9 } }, firstBaseSymbol);
        map.addLayer({
            id: 'ku-fill', type: 'fill', source: SRC, 'source-layer': 'ku',
            paint: { 'fill-color': '#000', 'fill-opacity': 0 },
        }, firstBaseSymbol);
        map.addLayer({
            id: 'ku-line', type: 'line', source: SRC, 'source-layer': 'ku',
            layout: { 'line-join': 'round' },
            paint: {
                'line-color': '#010056',
                'line-opacity': ['interpolate', ['linear'], ['zoom'], 8, 0.35, 13, 0.55],
                'line-width': ['interpolate', ['linear'], ['zoom'], 8, 0.6, 13, 1.6, 17, 2.6],
                'line-dasharray': [3, 2],
            },
        }, firstBaseSymbol);
        map.addLayer({
            id: 'parcely-state', type: 'line', source: SRC, 'source-layer': 'parcely',
            layout: { 'line-join': 'round' },
            paint: {
                'line-color': ['case',
                    ['boolean', ['feature-state', 'selected'], false], '#2790CF',
                    ['boolean', ['feature-state', 'vykup'], false], '#09CE02',
                    ['boolean', ['feature-state', 'soused'], false], '#2790CF',
                    '#010056'],
                'line-width': ['case',
                    ['boolean', ['feature-state', 'selected'], false], 3,
                    ['boolean', ['feature-state', 'vykup'], false], 2.4,
                    ['boolean', ['feature-state', 'soused'], false], 1.6,
                    ['boolean', ['feature-state', 'hover'], false], 2,
                    0],
                'line-opacity': ['case', ['boolean', ['feature-state', 'soused'], false], 0.7, 1],
            },
        });
        // výrazný obrys vybrané parcely (z detailu, tedy přesný i mimo načtené dlaždice)
        map.addLayer({
            id: 'vyber-glow', type: 'line', source: 'vyber',
            paint: { 'line-color': '#2790CF', 'line-width': 12, 'line-opacity': 0.25, 'line-blur': 6 },
        });
        map.addLayer({
            id: 'vyber-line', type: 'line', source: 'vyber',
            paint: { 'line-color': '#ffffff', 'line-width': 1.2, 'line-dasharray': [2, 2] },
        });
        map.addLayer({
            id: 'parcely-cisla', type: 'symbol', source: SRC, 'source-layer': 'parcely_cisla', minzoom: 16.4,
            layout: {
                'text-field': ['get', 'c'], 'text-font': FONT,
                'text-size': ['interpolate', ['linear'], ['zoom'], 16.4, 9.5, 19, 13],
                'text-allow-overlap': false, 'text-padding': 1,
            },
            paint: { 'text-color': LABEL_COLOR.mapa, 'text-halo-color': LABEL_HALO.mapa, 'text-halo-width': 1.4 },
        });
        map.addLayer({
            id: 'ku-popisky', type: 'symbol', source: SRC, 'source-layer': 'ku_popisky', minzoom: 9.6, maxzoom: 15.5,
            layout: {
                'text-field': ['upcase', ['get', 'n']], 'text-font': FONT_BOLD,
                'text-size': ['interpolate', ['linear'], ['zoom'], 9.6, 9.5, 14, 13],
                'text-letter-spacing': 0.12, 'text-max-width': 8, 'text-padding': 6,
            },
            paint: { 'text-color': LABEL_COLOR.mapa, 'text-halo-color': LABEL_HALO.mapa, 'text-halo-width': 1.6, 'text-opacity': 0.8 },
        });
    }

    bindEvents() {
        const map = this.map;
        map.on('mousemove', 'parcely-fill', (e) => {
            const feature = e.features?.[0];
            if (!feature) return;
            map.getCanvas().style.cursor = 'pointer';
            if (feature.id !== this.hoverId) {
                this.setState(this.hoverId, { hover: false });
                this.hoverId = feature.id;
                this.setState(this.hoverId, { hover: true });
            }
            this.dispatchEvent(new CustomEvent('hover', { detail: { feature, point: e.point, original: e.originalEvent } }));
        });
        map.on('mouseleave', 'parcely-fill', () => {
            map.getCanvas().style.cursor = '';
            this.setState(this.hoverId, { hover: false });
            this.hoverId = null;
            this.dispatchEvent(new CustomEvent('hover', { detail: null }));
        });
        map.on('click', 'parcely-fill', (e) => {
            const feature = e.features?.[0];
            if (!feature) return;
            const type = e.originalEvent.shiftKey ? 'toggle-shortlist' : 'select';
            this.dispatchEvent(new CustomEvent(type, { detail: { id: feature.id, lngLat: e.lngLat } }));
        });
        map.on('moveend', () => this.dispatchEvent(new CustomEvent('moveend')));
    }

    setState(id, state) {
        if (id == null) return;
        this.map.setFeatureState({ source: SRC, sourceLayer: 'parcely', id }, state);
    }

    select(detail) {
        this.setState(this.selectedId, { selected: false });
        for (const id of this.neighbourIds) this.setState(id, { soused: false });
        this.selectedId = detail?.id ?? null;
        this.neighbourIds = detail?.sousede?.map((s) => s.id) ?? [];
        this.setState(this.selectedId, { selected: true });
        for (const id of this.neighbourIds) this.setState(id, { soused: true });
        this.map.getSource('vyber').setData(detail
            ? { type: 'Feature', geometry: detail.geometrie, properties: {} }
            : emptyFc());
    }

    setShortlist(ids) {
        for (const id of this.shortlist) if (!ids.has(id)) this.setState(id, { vykup: false });
        for (const id of ids) this.setState(id, { vykup: true });
        this.shortlist = new Set(ids);
    }

    /** Přiblížení na parcelu – s ohledem na panely, které zakrývají okraje mapy. */
    focus(bbox, { instant = false } = {}) {
        const padding = this.padding();
        if (window.innerWidth > 860) padding.right = 460;
        else padding.bottom = window.innerHeight * 0.64;
        this.map.fitBounds([[bbox[0], bbox[1]], [bbox[2], bbox[3]]], {
            padding, maxZoom: 18, duration: instant ? 0 : 1400, essential: true,
        });
    }

    flyTo(lon, lat, zoom = 17.5) {
        const offset = window.innerWidth > 860 ? [-200, 0] : [0, -window.innerHeight * 0.3];
        this.map.flyTo({ center: [lon, lat], zoom, offset, duration: 1400, essential: true });
    }

    setBasemap(name) {
        const map = this.map;
        this.basemap = name;
        map.setLayoutProperty('ortofoto', 'visibility', name === 'letecka' ? 'visible' : 'none');
        this.recolorBase(name === 'tma');
        map.setPaintProperty('parcely-line', 'line-color', LINE_COLOR[name]);
        for (const id of ['parcely-cisla', 'ku-popisky']) {
            map.setPaintProperty(id, 'text-color', LABEL_COLOR[name]);
            map.setPaintProperty(id, 'text-halo-color', LABEL_HALO[name]);
        }
        map.setPaintProperty('ku-line', 'line-color', name === 'mapa' ? '#010056' : '#ffffff');
        this.applyStyle();
    }

    /**
     * Noční režim bez další služby: barvy vektorového podkladu přepočítáme do tmavé
     * námořnické palety (světlost obrátíme, odstín posuneme k modré VIAGEM).
     */
    recolorBase(dark) {
        const map = this.map;
        this.originalPaint ??= new Map();
        for (const id of this.baseLayerIds) {
            const layer = map.getLayer(id);
            if (!layer) continue;
            for (const prop of COLOR_PROPS[layer.type] ?? []) {
                const key = `${id}|${prop}`;
                if (!this.originalPaint.has(key)) this.originalPaint.set(key, map.getPaintProperty(id, prop));
                const original = this.originalPaint.get(key);
                if (original === undefined) continue;
                const isText = prop === 'text-color';
                map.setPaintProperty(id, prop, dark ? mapColors(original, (c) => toNight(c, isText, prop === 'text-halo-color')) : original);
            }
        }
    }

    setKnOverlay(visible) {
        this.map.setLayoutProperty('kn-wms', 'visibility', visible ? 'visible' : 'none');
    }

    setActiveTypes(codes) {
        this.activeTypes = codes;
        const filter = codes === null ? null : ['in', ['get', 'd'], ['literal', codes]];
        for (const id of ['parcely-fill', 'parcely-line']) this.map.setFilter(id, filter);
    }

    setRadar(on, minArea) {
        this.radar = { on, minArea };
        this.applyStyle();
    }

    /** Barvy a průhlednost výplně – běžný režim vs. „výkupní radar“. */
    applyStyle() {
        const map = this.map;
        if (!this.radar.on) {
            map.setPaintProperty('parcely-fill', 'fill-color', colorExpression());
            map.setPaintProperty('parcely-fill', 'fill-opacity', FILL_OPACITY[this.basemap]);
            return;
        }
        const candidate = ['all',
            ['in', ['get', 'd'], ['literal', AGRI_CODES]],
            ['>=', ['get', 'v'], this.radar.minArea]];
        map.setPaintProperty('parcely-fill', 'fill-color', ['case', candidate,
            ['interpolate', ['linear'], ['get', 'v'], 0, '#C9F5BF', 5000, '#5FE04F', 30000, '#09CE02', 150000, '#03700A'],
            this.basemap === 'mapa' ? '#9EA3BC' : '#30345f']);
        // interpolace podle zoomu musí být v MapLibre výrazu nejvýš, podmínka až uvnitř
        map.setPaintProperty('parcely-fill', 'fill-opacity', ['interpolate', ['linear'], ['zoom'],
            8, ['case', candidate, 0.9, 0.12],
            15, ['case', candidate, 0.72, 0.08],
            18, ['case', candidate, 0.5, 0.06]]);
    }

    /** Kód katastrálního území uprostřed mapy (pro kontextový přehled). */
    areaAtCenter() {
        const point = this.map.project(this.map.getCenter());
        const features = this.map.queryRenderedFeatures(point, { layers: ['ku-fill'] });
        return features[0]?.properties ?? null;
    }
}

const COLOR_PROPS = {
    background: ['background-color'],
    fill: ['fill-color', 'fill-outline-color'],
    line: ['line-color'],
    symbol: ['text-color', 'text-halo-color'],
};

const colorCanvas = document.createElement('canvas').getContext('2d');

/** Projde hodnotu (i výraz) a nahradí v ní všechny barvy. */
function mapColors(value, fn) {
    if (Array.isArray(value)) return value.map((v) => mapColors(v, fn));
    if (typeof value !== 'string' || !/^(#|rgb|hsl)/.test(value)) return value;
    return fn(value);
}

/** Světlá barva podkladu → tmavá námořnická (a text naopak světlý). */
function toNight(color, isText, isHalo) {
    colorCanvas.fillStyle = '#000';
    colorCanvas.fillStyle = color;
    const normalized = colorCanvas.fillStyle; // #rrggbb nebo rgba(...)
    let r, g, b, a = 1;
    if (normalized.startsWith('#')) {
        [r, g, b] = [1, 3, 5].map((i) => parseInt(normalized.slice(i, i + 2), 16) / 255);
    } else {
        const parts = normalized.match(/[\d.]+/g).map(Number);
        [r, g, b] = parts.slice(0, 3).map((v) => v / 255);
        a = parts[3] ?? 1;
    }
    const light = (Math.max(r, g, b) + Math.min(r, g, b)) / 2;
    let l;
    if (isText) l = 0.72 + light * 0.1;          // text světlý
    else if (isHalo) l = 0.06;                     // obrys textu tmavý
    else l = 0.07 + (1 - light) * 0.22;           // plochy a čáry: obrátit světlost
    const s = isText ? 0.25 : 0.45;
    return `hsla(238, ${Math.round(s * 100)}%, ${Math.round(l * 100)}%, ${a})`;
}

async function loadBaseStyle() {
    try {
        const response = await fetch(BASE_STYLE_URL);
        if (!response.ok) throw new Error(String(response.status));
        const style = await response.json();
        // stínovaný reliéf Natural Earth při malém zoomu nepotřebujeme
        style.layers = style.layers.filter((l) => l.source !== 'ne2_shaded');
        delete style.sources.ne2_shaded;
        return style;
    } catch (error) {
        console.warn('OpenFreeMap nedostupný, použiji rastrový podklad OpenStreetMap', error);
        return {
            version: 8,
            glyphs: FALLBACK_GLYPHS,
            sources: {
                osm: {
                    type: 'raster', tileSize: 256, maxzoom: 19,
                    tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'],
                    attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank">OpenStreetMap</a>',
                },
            },
            layers: [
                { id: 'background', type: 'background', paint: { 'background-color': '#f3f4f8' } },
                { id: 'osm', type: 'raster', source: 'osm', paint: { 'raster-saturation': -0.8, 'raster-opacity': 0.8 } },
            ],
        };
    }
}

function emptyFc() {
    return { type: 'FeatureCollection', features: [] };
}
