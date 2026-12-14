<?php

declare(strict_types=1);

namespace App\Import;

use App\Geo\Arc;
use DOMElement;
use DOMNode;
use Generator;
use RuntimeException;
use XMLReader;

/**
 * Streamové čtení výměnného formátu RÚIAN (VFR).
 *
 * Soubory mají desítky MB, proto je nečteme celé do DOM, ale XMLReaderem
 * procházíme proud a do DOM rozbalíme vždy jen jeden prvek (parcelu, budovu...).
 */
final class VfrReader
{
    private const VF_NS = 'urn:cz:isvs:ruian:schemas:VymennyFormatTypy:v1';
    private const GML_NS = 'http://www.opengis.net/gml/3.2';

    /**
     * Vrací dvojice [typ prvku, DOMElement] pro zadané typy (např. "Parcela", "Obec").
     *
     * @param list<string> $types lokální názvy prvků ve jmenném prostoru vf
     * @return Generator<int, array{string, DOMElement}>
     */
    public static function elements(string $path, array $types): Generator
    {
        $reader = XMLReader::open(self::uri($path));
        if ($reader === false) {
            throw new RuntimeException("Nelze otevřít $path");
        }

        $wanted = array_flip($types);
        $read = $reader->read();
        while ($read) {
            if (
                $reader->nodeType === XMLReader::ELEMENT
                && $reader->namespaceURI === self::VF_NS
                && isset($wanted[$reader->localName])
                // Kontejner a položka se někdy jmenují stejně (vf:KatastralniUzemi),
                // položky ale mají vždy gml:id.
                && $reader->getAttributeNs('id', self::GML_NS) !== null
            ) {
                $node = $reader->expand();
                if ($node instanceof DOMElement) {
                    yield [$reader->localName, $node];
                }
                $read = $reader->next();
                continue;
            }
            $read = $reader->read();
        }
        $reader->close();
    }

    /** První potomek (do libovolné hloubky) s daným lokálním jménem. */
    public static function find(DOMNode $node, string $localName): ?DOMElement
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === $localName) {
                return $child;
            }
            $found = self::find($child, $localName);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return list<DOMElement> všichni potomci s daným lokálním jménem */
    public static function findAll(DOMNode $node, string $localName): array
    {
        $result = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === $localName) {
                $result[] = $child;
            } else {
                array_push($result, ...self::findAll($child, $localName));
            }
        }

        return $result;
    }

    /** Text přímého potomka, např. text($parcela, 'KmenoveCislo'). */
    public static function text(DOMNode $node, string $localName): ?string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                return trim($child->textContent);
            }
        }

        return null;
    }

    /** Kód z vnořené reference, např. <pai:KatastralniUzemi><kui:Kod>627445</kui:Kod></...>. */
    public static function refCode(DOMNode $node, string $localName): ?int
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                $kod = self::text($child, 'Kod');

                return $kod === null ? null : (int) $kod;
            }
        }

        return null;
    }

    /**
     * Polygony z GML (Polygon nebo MultiSurface) jako seznam polygonů,
     * každý polygon = seznam prstenců, prstenec = plochý seznam [x0, y0, x1, y1, ...] v S-JTSK.
     *
     * @return list<list<list<float>>>
     */
    public static function polygons(DOMNode $geometry): array
    {
        $result = [];
        foreach (self::findAll($geometry, 'Polygon') as $polygon) {
            $rings = [];
            foreach ($polygon->childNodes as $boundary) {
                if (!$boundary instanceof DOMElement) {
                    continue;
                }
                if ($boundary->localName !== 'exterior' && $boundary->localName !== 'interior') {
                    continue;
                }
                $ring = self::ringPoints($boundary);
                if (count($ring) < 6) {
                    continue;
                }
                // vnější prstenec musí být první
                if ($boundary->localName === 'exterior') {
                    array_unshift($rings, $ring);
                } else {
                    $rings[] = $ring;
                }
            }
            if ($rings !== []) {
                $result[] = $rings;
            }
        }

        return $result;
    }

    /**
     * Body prstence. Většina hranic je gml:LinearRing (jeden posList), ale část parcel
     * má gml:Ring složený z úseků (LineString) a kruhových oblouků (ArcString, Circle).
     *
     * @return list<float>
     */
    private static function ringPoints(DOMElement $boundary): array
    {
        $points = [];
        foreach (self::findAll($boundary, 'posList') as $posList) {
            $segment = self::parsePosList($posList->textContent);
            $parent = $posList->parentNode instanceof DOMElement ? $posList->parentNode->localName : '';
            $segment = match ($parent) {
                'ArcString', 'Arc' => Arc::densify($segment),
                'Circle' => Arc::circle($segment),
                default => $segment,
            };
            // navazující úseky sdílejí krajní bod – nevkládat ho dvakrát
            $n = count($points);
            if ($n >= 2 && count($segment) >= 2 && $points[$n - 2] === $segment[0] && $points[$n - 1] === $segment[1]) {
                $segment = array_slice($segment, 2);
            }
            array_push($points, ...$segment);
        }

        return $points;
    }

    /** @return array{float, float}|null */
    public static function point(DOMNode $geometry): ?array
    {
        $pos = self::find($geometry, 'pos');
        if ($pos === null) {
            return null;
        }
        $xy = self::parsePosList($pos->textContent);

        return [$xy[0], $xy[1]];
    }

    /** @return list<float> */
    private static function parsePosList(string $text): array
    {
        $parts = preg_split('/\s+/', trim($text)) ?: [];

        return array_map('floatval', $parts);
    }

    private static function uri(string $path): string
    {
        // ZIP čteme přímo bez rozbalování na disk.
        if (str_ends_with($path, '.zip')) {
            $inner = basename($path, '.zip');

            return 'zip://' . $path . '#' . $inner;
        }

        return $path;
    }
}
