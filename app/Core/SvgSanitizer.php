<?php

/**
 * Bezpečnostní očista SVG výkresů (situací).
 *
 * SVG je XML, které umí nést JavaScript (<script>, onload=..., odkazy javascript:,
 * <foreignObject> s HTML, externí zdroje přes href/url()). Výkres se v aplikaci vkládá
 * přímo do stránky, proto se při nahrání propustí jen striktní whitelist prvků
 * a atributů, které výkres z CADu skutečně potřebuje. Vše ostatní se zahodí.
 *
 * - zakázaný DOCTYPE / ENTITY (obrana proti XXE a "billion laughs")
 * - žádné odkazy (href, xlink:href), žádné url(...), žádné obslužné události on*
 * - id atributy se odstraňují (nesmí kolidovat s prvky stránky), vrstvy se značí
 *   atributem data-layer, který doplní až importér
 */
class SvgSanitizer {

    const MAX_NODES = 600000;

    private static $allowedElements = [
        'svg', 'g', 'path', 'text', 'tspan', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'rect', 'title', 'desc',
    ];

    private static $allowedAttributes = [
        'class', 'd', 'transform', 'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width',
        'stroke-opacity', 'stroke-dasharray', 'stroke-linecap', 'stroke-linejoin', 'opacity',
        'font-size', 'font-family', 'font-weight', 'font-style', 'text-anchor', 'dominant-baseline',
        'x', 'y', 'dx', 'dy', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry',
        'width', 'height', 'points', 'viewBox', 'preserveAspectRatio', 'style', 'display',
        'visibility', 'vector-effect',
    ];

    /** Atributy, ze kterých si importér přečte název vrstvy (pak se zahodí). */
    const LABEL_ATTRS = ['inkscape:label', 'data-name', 'id'];

    /**
     * @return DOMDocument  očištěný dokument s kořenem <svg>
     * @throws RuntimeException při neplatném nebo nebezpečném vstupu
     */
    public static function sanitize($svgString) {
        $svgString = (string)$svgString;
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svgString)) {
            throw new RuntimeException('SVG obsahuje DOCTYPE/ENTITY, které nejsou z bezpečnostních důvodů povoleny.');
        }

        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        // LIBXML_NONET: žádné síťové požadavky; bez LIBXML_NOENT => entity se nerozbalují
        $ok = $doc->loadXML($svgString, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            throw new RuntimeException('Soubor neobsahuje platný SVG výkres.');
        }

        $count = 0;
        self::cleanNode($doc->documentElement, $count);
        return $doc;
    }

    private static function cleanNode(DOMElement $el, &$count) {
        if (++$count > self::MAX_NODES) {
            throw new RuntimeException('Výkres je příliš rozsáhlý (více než ' . self::MAX_NODES . ' prvků).');
        }

        // Atributy
        $toRemove = [];
        foreach ($el->attributes as $attr) {
            $name = $attr->nodeName;
            $local = $attr->localName;
            $value = (string)$attr->nodeValue;

            // Pomocné atributy pro název vrstvy necháme importéru, ten je pak smaže
            if ($el->localName === 'g' && in_array($name, self::LABEL_ATTRS, true)) {
                if (mb_strlen($value) > 190 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    $toRemove[] = $attr;
                }
                continue;
            }

            $allowed = in_array($local, self::$allowedAttributes, true)
                && ($attr->namespaceURI === null || $attr->namespaceURI === '');
            if ($allowed && !self::isSafeValue($local, $value)) {
                $allowed = false;
            }
            if (!$allowed) {
                $toRemove[] = $attr;
            }
        }
        foreach ($toRemove as $attr) {
            $el->removeAttributeNode($attr);
        }

        // Potomci
        $children = [];
        foreach ($el->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            if ($child instanceof DOMElement) {
                $ns = $child->namespaceURI;
                if (($ns !== 'http://www.w3.org/2000/svg' && $ns !== null && $ns !== '')
                    || !in_array($child->localName, self::$allowedElements, true)) {
                    $el->removeChild($child);
                    continue;
                }
                self::cleanNode($child, $count);
            } elseif ($child instanceof DOMText) {
                // text i CDATA ponecháme jako prostý text (CDATA převedeme)
                if ($child instanceof DOMCdataSection) {
                    $el->replaceChild($el->ownerDocument->createTextNode($child->data), $child);
                }
            } else {
                // komentáře, processing instructions, entity reference...
                $el->removeChild($child);
            }
        }
    }

    private static function isSafeValue($name, $value) {
        if (strlen($value) > 2000000) return false;
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) return false;
        // url(), javascript:, expression(), @import, escape sekvence => pryč
        if (preg_match('/url\s*\(|javascript:|expression\s*\(|@import|\\\\|&#|<|>/i', $value)) return false;

        switch ($name) {
            case 'class':
                return (bool)preg_match('/^[A-Za-z0-9_\- ]{0,200}$/', $value);
            case 'style':
                // jen jednoduché deklarace vlastnost:hodnota
                return strlen($value) <= 500 && (bool)preg_match('/^[A-Za-z0-9\-:;#.,%()\s]*$/', $value);
            case 'd':
            case 'points':
                return (bool)preg_match('/^[0-9A-Za-z.,+\-\s]*$/', $value);
            case 'transform':
                return strlen($value) <= 500 && (bool)preg_match('/^[a-zA-Z0-9.,+\-()\s]*$/', $value);
            case 'font-family':
                return strlen($value) <= 200 && (bool)preg_match('/^[A-Za-z0-9 ,"\'\-_]*$/u', $value);
            default:
                return strlen($value) <= 500;
        }
    }
}
