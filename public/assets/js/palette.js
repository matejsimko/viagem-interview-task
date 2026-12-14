// Barvy druhů pozemků. Laděné tak, aby ladily s modrou a zelenou VIAGEM
// a aby byly odlišitelné i při malém zoomu (orná půda vs. louky vs. les).

export const LAND_TYPES = [
    { kod: 2, nazev: 'orná půda', color: '#E9C46A', agri: true },
    { kod: 7, nazev: 'trvalý travní porost', color: '#7BCB8E', agri: true, alias: [8] },
    { kod: 10, nazev: 'lesní pozemek', color: '#2F7D5B', agri: false },
    { kod: 5, nazev: 'zahrada', color: '#B4E07F', agri: true },
    { kod: 6, nazev: 'ovocný sad', color: '#F2A07B', agri: true },
    { kod: 3, nazev: 'chmelnice', color: '#C3C76A', agri: true },
    { kod: 4, nazev: 'vinice', color: '#9C4F7E', agri: true },
    { kod: 11, nazev: 'vodní plocha', color: '#2790CF', agri: false },
    { kod: 13, nazev: 'zastavěná plocha a nádvoří', color: '#6064C9', agri: false },
    { kod: 14, nazev: 'ostatní plocha', color: '#B9BDCB', agri: false },
];

export const AGRI_CODES = [2, 3, 4, 5, 6, 7, 8];

export function colorOf(kod) {
    const type = LAND_TYPES.find((t) => t.kod === kod || t.alias?.includes(kod));
    return type ? type.color : '#B9BDCB';
}

/** MapLibre výraz: barva podle vlastnosti d (druh pozemku). */
export function colorExpression() {
    const expr = ['match', ['get', 'd']];
    for (const type of LAND_TYPES) {
        expr.push([type.kod, ...(type.alias ?? [])], type.color);
    }
    expr.push('#B9BDCB');
    return expr;
}
