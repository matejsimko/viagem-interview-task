# Parcely Jičínsko

Webová aplikácia, ktorá na mape zobrazuje **všetky parcely okresu Jičín**: 111 obcí, 240 katastrálnych území, 271 714 parciel. Po kliknutí na parcelu ukáže všetko, čo o nej hovorí katastr (otvorené dáta ČÚZK). Mapa zostáva plynulá aj pri pohľade na celý okres naraz.

Backend je čisté PHP 8.2+ bez frameworku, databáza je SQLite a frontend tvorí MapLibre GL JS s vlastnými vektorovými dlaždicami, ktoré generuje PHP.

![Celý okres](docs/screenshots/01-okres.jpg)

| Detail parcely | Výkupný radar na leteckej mape |
|---|---|
| ![Detail](docs/screenshots/02-detail.jpg) | ![Radar](docs/screenshots/03-radar.jpg) |
| **Kontrola proti katastrálnej mape ČÚZK** | **Nočný režim** |
| ![ČÚZK](docs/screenshots/04-katastr-cuzk.jpg) | ![Noc](docs/screenshots/05-noc.jpg) |

<p align="center"><img src="docs/screenshots/06-mobil.jpg" alt="Mobil" width="280"></p>

---

## Spustenie

### Predpoklady

- **PHP ≥ 8.2** s rozšíreniami `pdo_sqlite` (SQLite s R*Tree a FTS5, v bežných buildoch je štandardne), `xmlreader`, `dom`, `zip`, `zlib`, `iconv`, `curl`, `intl`
- **Composer** (inštaluje iba dev nástroje PHPUnit a PHPStan a autoloader; aplikácia samotná nemá runtime závislosti)
- pripojenie na internet pri prvom stiahnutí dát (~60 MB z ČÚZK) a pre podkladové mapy
- moderný Chrome alebo Firefox (WebGL)

macOS: `brew install php composer`. Ubuntu/Debian: `apt install php-cli php-sqlite3 php-xml php-zip php-curl php-intl composer`.

### Tri príkazy

```bash
composer install
composer data     # stiahne VFR dáta ČÚZK → import do SQLite → predgeneruje dlaždice
composer serve    # http://127.0.0.1:8000
```

Na mojom stroji (MacBook, Apple Silicon) trvá `composer data` **~30 s** plus samotné sťahovanie: import 24 s a 8 871 dlaždíc za 6 s. Overil som to na čistej kópii projektu (bez `vendor/`, databázy a cache; čas sťahovania sa líši podľa linky).

Jednotlivé kroky sa dajú spustiť aj samostatne:

| Príkaz | Čo robí |
|---|---|
| `php bin/download.php [kód_obce …]` | nájde najnovšiu mesačnú dávku VFR a stiahne obce okresu a číselníky ISKN (už stiahnuté preskočí) |
| `php bin/import.php` | importuje do `data/parcely.sqlite`; zapisuje do dočasného súboru a na konci ho atomicky prehodí, takže beh aplikácie nepreruší |
| `php bin/warm-tiles.php` | predgeneruje dlaždice z8–16 paralelne (počet procesov = počet jadier) |
| `composer check` | kontrola kvality dát (geometrická plocha oproti výmere z katastra) |
| `composer test` / `composer stan` | PHPUnit (22 testov, 168 assertions) / PHPStan level 6 (0 chýb) |

`composer serve` spúšťa vstavaný PHP server s `PHP_CLI_SERVER_WORKERS=8`, aby prehliadač mohol paralelne sťahovať dlaždice. V produkcii by pred tým bol nginx a PHP-FPM (pozri nižšie).

---

## Čo aplikácia vie

**Povinné zo zadania**
- mapa parciel, ktorá **pokrýva celý okres**, nielen k. ú. Jičín a 3 ďalšie
- klik na parcelu zobrazí detail: parcelné číslo, druh pozemku, spôsob využitia, výmera, k. ú., ochrana, platnosť údajov, BPEJ (bonita pôdy), budova na parcele aj s adresou, susedné parcely a odkazy do Nahlížení do KN, Mapy.cz a Google Maps
- plynulosť pri zobrazení celého okresu (pozri [Výkon](#výkon))

**Navyše, s ohľadom na to, čím sa Viagem zaoberá (výkup pozemkov)**
- **Výkupný radar**: zvýrazní poľnohospodárske parcely nad zvolenou výmerou, takže veľké celky sú na leteckej mape vidieť na prvý pohľad.
- **Výkupný zoznam a scelovanie**: parcely sa pridávajú klikom so Shiftom, klávesom `S`, tlačidlom „+“ pri susedoch alebo jedným klikom cez **„+ Scelit zemědělský blok“** (pridá parcelu aj dotýkajúcich sa poľnohospodárskych susedov naraz). Zoznam zobrazuje súčet plochy, rozpad podľa druhov pozemkov a počtu ochrán, dá sa **zdieľať odkazom (`?vykup=…`)** a exportovať do **Excelu (CSV)** (vrátane výmery v ha, BPEJ, ochrany, GPS a ochrany proti formula injection) alebo **GeoJSON** (napr. pre QGIS). Ukladá sa v prehliadači.
- **BPEJ rozpad**: koľko z parcely pripadá na ktorú bonitu pôdy. Od BPEJ sa odvíja úradná cena poľnohospodárskeho pozemku.
- **Susedné parcely**: pri výkupe sa obvykle skladajú súvislé celky.
- **Štatistiky** okresu a k. ú. v strede mapy: druhy pozemkov, podiel poľnohospodárskej pôdy, top 5 najväčších poľnohospodárskych parciel. Kliknutím na legendu sa druhy filtrujú, Alt+klik nechá iba jeden druh.
- **Hľadanie** parcely (`355 Jičín`, `st. 1 Jičín`, `1746/1 Jičín`, `Husova`), adresy, obce aj k. ú., bez ohľadu na diakritiku.
- Podklady: mapa, ortofoto ČÚZK, nočný režim a **prekrytie oficiálnou katastrálnou mapou ČÚZK (WMS)**, ktoré slúži ako vizuálny dôkaz, že geometrie sedia.
- Zdieľateľný odkaz: URL obsahuje pozíciu mapy, otvorenú parcelu (`?parcela=…`) aj zdieľaný výkupný zoznam (`?vykup=…`).
- Mobil (bottom sheet), klávesové skratky, `prefers-reduced-motion`, `prefers-contrast`, ARIA pre hľadanie.

Rozhranie je **v češtine**, pretože používatelia sú v ČR a celá terminológia (k. ú., BPEJ, parcela st./parc. č.) pochádza z českého katastra.

---

## Architektúra

```
ČÚZK VFR (XML, S-JTSK)  ──bin/download.php──►  data/raw/*.xml.zip
                                                  │
                          bin/import.php  (stream XMLReader, Křovák→WGS84→Web Mercator)
                                                  ▼
                                   data/parcely.sqlite
                          parcela · budova · adresa · ku · obec · číselníky
                          R*Tree (x, y, plocha) · FTS5 hľadanie
                                                  │
          public/index.php ─► Router ─► /tiles/{verze}/{z}/{x}/{y}.pbf  (MVT, gzip cache)
                                     └► /api/parcely/{id}, /api/hledat, /api/ku/{kod}, /api/okres, /api/export
                                                  │
                     public/index.html + assets/js (ES moduly, bez buildu) + MapLibre GL
```

| Adresár | Obsah |
|---|---|
| `src/Import` | sťahovanie VFR, streamové čítanie GML (aj oblúky), import, číselníky |
| `src/Geo` | Křovák (EPSG:5514) → WGS84, Web Mercator, kompaktné kódovanie geometrie, zhusťovanie oblúkov |
| `src/Tile` | vlastný enkóder **Mapbox Vector Tiles** (protobuf), orezanie, zjednodušenie, cache |
| `src/Repository` | dotazy pre API (detail, susedia, štatistiky, hľadanie) |
| `src/Http` | minimalistický router a response |
| `public/assets/js` | `map.js` (vrstvy, štýl), `detail.js`, `sidebar.js`, `search.js`, `shortlist.js`, `main.js` |

API vracia JSON a dá sa skúšať priamo, napr. `/api/parcely/1753220604` (st. 1 – zámok Jičín) alebo `/api/hledat?q=355 jicin`.

---

## Výkon

271 tisíc polygónov sa nedá poslať do prehliadača ako jeden GeoJSON: mal by stovky MB a vykresľoval by sa sekundy. Riešenie je rovnaké ako pri bežných mapách, teda **vektorové dlaždice**. Prehliadač si stiahne iba to, čo vidí, v detaile primeranom zoomu, a kreslí cez WebGL na GPU.

- **Zoom 8–14**: vynechávajú sa parcely menšie ako ~1–4 px a geometria sa zjednodušuje (Douglas–Peucker). Výber podľa plochy rieši tretí rozmer R*Tree indexu (`min_area`), takže ide o čistý indexový dotaz.
- **Zoom 15+**: plná presnosť, k tomu čísla parciel a budovy.
- Dlaždice sa generujú v PHP **na požiadanie** (9–200 ms), ukladajú sa gzipnuté na disk a `warm-tiles` ich predgeneruje. Cesta obsahuje verziu dát, takže HTTP hlavička je `Cache-Control: immutable` a po novom importe sa cache neplatí ručne.

Namerané hodnoty (dlaždice okolo Jičína, gzip):

| zoom | 8 | 9 | 10 | 11 | 12 | 13 | 14 | 15 | 16 |
|---|---|---|---|---|---|---|---|---|---|
| veľkosť | 15 kB | 32 kB | 253 kB | 308 kB | 224 kB | 211 kB | 161 kB | 65 kB | 21 kB |

- Odpoveď z cache: ~1–3 ms. Detail parcely: ~3 ms. Hľadanie: ~10 ms.
- Reálne meranie na GPU (Chrome, Apple M4 Metal): **60 fps** pri plynulom posune nad celým okresom (zoom 10), až **120 fps** pri priblížení na katastrálne územie. V stavovej lište vpravo dole je počas pohybu mapy živý ukazovateľ **fps**.

---

## Testy a kvalita

- `composer test`: **22 testov (168 assertions)** – projekcia Křovák overená na **oficiálnom príklade EPSG** (rozdiel 1·10⁻⁷ °), enkóder MVT na **príkladoch zo špecifikácie** Mapbox Vector Tile, protobuf varint/zigzag, kódovanie geometrie, oblúky, HTTP router a integračné testy repozitárov, vyhľadávania, štatistík a CSV/GeoJSON exportov nad izolovanou SQLite databázou.
- `composer stan`: PHPStan level 6 bez chýb.
- `composer check`: geometrická plocha oproti výmere z katastra. 65 % parciel sa líši o menej než 1 %, 89 % o menej než 5 %. Zvyšok sú hlavne malé parcely a staré mapy, kde výmera v katastri nie je vypočítaná z dnešnej geometrie. Je to známa vlastnosť KN, nie chyba importu.
- Vizuálna kontrola: vrstva „Katastr ČÚZK“ (oficiálna WMS) sa kryje s našimi hranicami (screenshot vyššie).

---

## Zápisník

### Rozhodnutia

1. **Dáta: predstiahnutý VFR namiesto živého WFS ČÚZK.** WFS má limity na počet objektov, je pomalý a aplikácia by stála a padala s dostupnosťou ČÚZK. VFR (výmenný formát RÚIAN) obsahuje kompletné dáta, vychádza mesačne a import trvá 24 s. Na mapu, ktorá musí byť plynulá, je lokálna kópia jednoznačne lepšia. Cenou je aktualizácia raz za mesiac (`composer data`).
2. **Celý okres, nie iba 4 k. ú.** Keď už existuje pipeline, je to iba dlhší zoznam obcí. Celý okres zároveň poctivo testuje požiadavku na plynulosť.
3. **SQLite.** Je súčasťou PHP, nič sa neinštaluje a má priestorový index (R*Tree) aj fulltext (FTS5). Pri dátach, ktoré sa iba čítajú a menia raz mesačne, PostGIS nič podstatné nepridá, iba zložitejšie spustenie.
4. **Vlastné vektorové dlaždice v čistom PHP** (~700 riadkov vrátane orezania, zjednodušenia a cache) namiesto tippecanoe alebo PostGIS `ST_AsMVT`. Zadanie chcelo PHP a projekt sa vďaka tomu spúšťa troma príkazmi bez ďalších binárok. Formát je jednoduchý protobuf a overujú ho testy proti špecifikácii.
5. **Vlastná projekcia Křovák** namiesto knižnice alebo `proj`. Ide o jednu triedu s presne definovanými konštantami EPSG. Overená je testom a vizuálne proti WMS ČÚZK.
6. **Geometrie uložené ako int32 v centimetroch Web Mercatora.** Polovičná veľkosť oproti double, presnosť 1 cm a pri tvorbe dlaždíc sa už nič nepreočítava.
7. **Frontend bez build kroku**: natívne ES moduly, vlastné CSS a MapLibre lokálne vo `public/vendor`. Projekt sa nedá „rozbiť“ verziou Node a nič sa nestiahne z CDN.
8. **MapLibre 5 (UMD), nie 6.** Verzia 6 je iba ESM a mení API. Pre rýchle a spoľahlivé odovzdanie som zvolil stabilnú 5.24.
9. **Dizajn**: farby z viagem.cz (modrá #2790CF, tmavomodrá #010056, zelená #09CE02), písmo Manrope (OFL, lokálne). Logo Viagem som zámerne nepoužil a značka je vlastná.

### Nejednoznačné miesta v zadaní a ako som rozhodol

| Otázka | Rozhodnutie | Prečo |
|---|---|---|
| Aký rozsah? (minimum Jičín + 3 k. ú.) | celý okres, 240 k. ú. | rovnaká pipeline, iba viac obcí; poctivo to testuje plynulosť pri najväčšom rozsahu |
| Live z ČÚZK, alebo predstiahnuť? | predstiahnuť VFR, mesačná aktualizácia | plynulosť a nezávislosť od dostupnosti ČÚZK (pozri rozhodnutie 1) |
| Čo znamená „plynulo“? | posun a zoom bez sekania pri celom okrese aj pri detaile; detail parcely do ~100 ms | merateľné: veľkosti dlaždíc, časy API, živé fps v aplikácii |
| Aké „informácie o parcele“? | všetko, čo je v otvorených dátach: číslo, druh, využitie, výmera, ochrana, BPEJ, budovy, adresy, susedia | vlastníci nie sú otvorené dáta, detail preto odkazuje do Nahlížení do KN |
| Framework? | čisté PHP, Composer iba pre autoload a dev nástroje | zadanie ho preferuje a pri ~15 triedach by framework pridal viac, než ušetril |

### Prekvapenia

- **Oblúky v GML.** Hranice niektorých parciel nie sú iba lomené čiary, ale `gml:Ring` zložený z `LineString` a `ArcString`/`Circle` (v okrese 1 533 oblúkov a 74 kružníc). Prvá verzia čítala iba prvý segment a zámok v Jičíne mal namiesto obrysu trojuholník. Oblúky sa teraz zhusťujú s maximálnou odchýlkou 2 cm.
- **ČÚZK sa presťahoval na `cuzk.gov.cz`.** Staré URL vracajú presmerovanie a niektoré návody na webe už nefungujú.
- **Číselníky ISKN sú CSV vo Windows-1250** a `mb_convert_encoding` toto kódovanie nepozná, preto `iconv`.
- **Adresy v okrese Jičín nemajú orientačné čísla**, iba čísla popisné.
- **Výmera v katastri ≠ plocha geometrie** (pozri `composer check`). Pri výkupe treba vždy pracovať s úradnou výmerou, čo aplikácia robí.
- **CARTO podklady** dnes bez API kľúča vykresľujú vodoznak. Nočný režim som preto urobil prefarbením otvoreného štýlu OpenFreeMap priamo v klientovi.

### S viac časom by som

- **Odhad ceny pozemku** podľa BPEJ (vyhláška o úradných cenách) a porovnanie s trhovými cenami. Pre výkupcu by to bola najsilnejšia funkcia.
- **Vlastníci a LV**: nie sú v otvorených dátach. Ďalší krok je napojenie na platenú službu ČÚZK (WSDP) a zobrazenie zjednodušených vlastníckych pomerov (napr. podielové spoluvlastníctvo komplikuje výkup).
- **Prírastkové aktualizácie** z denných zmenových súborov VFR namiesto mesačného plného importu.
- **Produkčné nasadenie**: nginx + PHP-FPM, dlaždice servírované nginxom priamo z disku (PHP iba pri neexistujúcej dlaždici), mazanie starých verzií cache, ETag.
- **Meranie plynulosti na reálnych zariadeniach** (FPS profil na slabšom notebooku a mobile) a podľa toho ladiť prahy zjednodušenia.
- **Viac okresov / celá ČR**: architektúra to unesie (VFR je po obciach), ale pre ~23 mil. parciel by som dlaždice predgeneroval do jedného súboru (MBTiles/PMTiles).
- E2E testy frontendu (Playwright) a CI.

### Čas a nástroje

Viagem v zadaní uvádza, že používanie AI nástrojov podporuje, a ja som ich využil naplno:

- **~30 min (ja):** prečítanie zadania, premyslenie priorít (plynulosť, čisté PHP, celý okres, funkcie užitočné pri výkupe pozemkov) a napísanie podrobného zadania pre AI agenta.
- **~1 h (Claude Code, autonómne):** výber zdroja dát, implementácia backendu aj frontendu, testy, overenie v prehliadači, screenshoty a tento README. Priebežne som dopĺňal požiadavky (napr. vlastné potvrdzovacie dialógy namiesto systémových).
- **Spolu ~1 h 30 min**, teda pod odhadom 4–12 h zo zadania.

---

## Zdroje dát a licencie

- Parcely, budovy, adresy: **RÚIAN – výmenný formát VFR**, © ČÚZK, otvorené dáta (CC BY 4.0), stav k 30. 11. 2026
- Číselníky ISKN: © ČÚZK
- Ortofoto a katastrálna mapa (WMS): © ČÚZK
- Podkladová mapa: © OpenStreetMap contributors, OpenFreeMap / OpenMapTiles
- [MapLibre GL JS](https://maplibre.org) (BSD-3), písmo [Manrope](https://github.com/sharanda/manrope) (OFL)
