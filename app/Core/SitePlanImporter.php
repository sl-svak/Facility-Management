<?php

/**
 * Import podkladu situace z nahraného souboru.
 *
 * Podporované vstupy (lze je i zabalit do .gz, pokud hosting omezuje velikost uploadu):
 *  1) HTML export prohlížeče (výstup převodníku z DXF) - obsahuje <svg> a datový blok
 *     "const D = {...}" s hladinami, skupinami, místnostmi a výchozím pohledem,
 *  2) samostatné SVG - vrstvy = skupiny <g> s atributem id / inkscape:label / data-name,
 *  3) rastrový obrázek PNG/JPG/WebP - podklad bez vrstev.
 *
 * Výsledek je vždy očištěný (SvgSanitizer / převzorkování přes GD).
 */
class SitePlanImporter {

    const MAX_UPLOAD_BYTES = 40 * 1024 * 1024;   // po rozbalení
    const MAX_RASTER_PIXELS = 36000000;          // ~36 Mpx (paměť GD na sdíleném hostingu)

    /**
     * @param string $tmpPath     cesta k nahranému souboru
     * @param string $origName    původní název (jen pro určení typu)
     * @return array {kind, svg?, raster?, width?, height?, layers[], rooms[], init?, full?}
     */
    public static function import($tmpPath, $origName) {
        $data = @file_get_contents($tmpPath, false, null, 0, self::MAX_UPLOAD_BYTES + 1);
        if ($data === false || $data === '') {
            throw new RuntimeException('Soubor se nepodařilo načíst.');
        }

        // .gz komprese (magické bajty 1F 8B)
        if (strncmp($data, "\x1f\x8b", 2) === 0) {
            $decoded = @gzdecode($data, self::MAX_UPLOAD_BYTES + 1);
            if ($decoded === false) {
                throw new RuntimeException('Komprimovaný soubor (.gz) je poškozený nebo po rozbalení přesahuje ' . (self::MAX_UPLOAD_BYTES >> 20) . ' MB.');
            }
            $data = $decoded;
            $origName = preg_replace('/\.gz$/i', '', (string)$origName);
        }
        if (strlen($data) > self::MAX_UPLOAD_BYTES) {
            throw new RuntimeException('Soubor je po rozbalení větší než ' . (self::MAX_UPLOAD_BYTES >> 20) . ' MB.');
        }

        $imgInfo = @getimagesizefromstring($data);
        if ($imgInfo !== false && in_array($imgInfo[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            return self::importRaster($data, $imgInfo);
        }

        $head = ltrim(substr($data, 0, 4096));
        if (stripos($head, '<!doctype html') === 0 || stripos($head, '<html') !== false) {
            return self::importHtmlExport($data);
        }
        if (strpos($head, '<svg') !== false || strpos($head, '<?xml') === 0) {
            return self::importSvg($data, null);
        }
        throw new RuntimeException('Nepodporovaný formát. Nahrajte HTML export prohlížeče, SVG nebo obrázek PNG/JPG/WebP.');
    }

    // ------------------------------------------------------------------
    // HTML export (prohlížeč vygenerovaný z DXF)
    // ------------------------------------------------------------------
    private static function importHtmlExport($html) {
        // Výkres: přednostně <svg id="svg">, jinak první <svg>
        $start = false;
        if (preg_match('/<svg\b[^>]*\bid\s*=\s*["\']svg["\']/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $start = $m[0][1];
        } else {
            $start = stripos($html, '<svg');
        }
        $end = $start === false ? false : stripos($html, '</svg>', $start);
        if ($start === false || $end === false) {
            throw new RuntimeException('V HTML souboru nebyl nalezen výkres (<svg>).');
        }
        // Najdeme odpovídající uzavírací tag (vnořené <svg> v exportu nejsou, ale pro jistotu)
        $depth = 0; $pos = $start;
        while (preg_match('/<(\/?)svg\b/i', $html, $mm, PREG_OFFSET_CAPTURE, $pos)) {
            $depth += $mm[1][0] === '/' ? -1 : 1;
            $pos = $mm[0][1] + 4;
            if ($depth === 0) { $end = $mm[0][1]; break; }
        }
        $svg = substr($html, $start, $end - $start + 6);

        // Metadata: const D = {...};
        $meta = null;
        if (preg_match('/\bconst\s+D\s*=\s*/', $html, $dm, PREG_OFFSET_CAPTURE)) {
            $jsonStart = $dm[0][1] + strlen($dm[0][0]);
            $lineEnd = strpos($html, "\n", $jsonStart);
            $json = rtrim(substr($html, $jsonStart, $lineEnd === false ? null : $lineEnd - $jsonStart));
            $json = rtrim($json, "; \t\r");
            $meta = json_decode($json, true, 32);
            if (!is_array($meta)) {
                $meta = null;
            }
        }

        return self::importSvg($svg, $meta);
    }

    // ------------------------------------------------------------------
    // SVG (samostatné nebo z HTML exportu)
    // ------------------------------------------------------------------
    private static function importSvg($svgString, $meta) {
        // Původní export má hladiny jako <g id="L{i}">, kde i je index v D.layers
        $metaLayers = [];
        if ($meta && isset($meta['layers']) && is_array($meta['layers'])) {
            foreach ($meta['layers'] as $l) {
                if (!is_array($l) || !isset($l['i'], $l['n'])) continue;
                $metaLayers['L' . (int)$l['i']] = $l;
            }
        }
        $groupOrder = [];
        if ($meta && isset($meta['groups']) && is_array($meta['groups'])) {
            foreach (array_values($meta['groups']) as $gi => $gn) {
                if (is_string($gn)) $groupOrder[$gn] = $gi;
            }
        }

        $doc = SvgSanitizer::sanitize($svgString);
        $root = $doc->documentElement;

        // Kandidáti na vrstvy: <g> s názvem; nejvyšší úroveň (případně uvnitř jediného obalového <g>)
        $layerEls = self::findLayerGroups($root, $metaLayers);

        $layers = [];
        $usedNames = [];
        $i = 0;
        foreach ($layerEls as $info) {
            /** @var DOMElement $g */
            $g = $info['el'];
            $sourceName = self::cleanName($info['name']);
            if ($sourceName === '') $sourceName = 'Vrstva ' . ($i + 1);
            // unikátní názvy (párování při výměně podkladu probíhá podle názvu)
            $base = $sourceName; $n = 2;
            while (isset($usedNames[mb_strtolower($sourceName)])) { $sourceName = $base . ' (' . $n++ . ')'; }
            $usedNames[mb_strtolower($sourceName)] = true;

            $key = 'L' . $i;
            $g->setAttribute('data-layer', $key);

            $ml = $info['meta'];
            $group = ($ml && isset($ml['g']) && is_string($ml['g'])) ? $ml['g'] : 'Ostatní';
            $color = ($ml && isset($ml['c']) && is_string($ml['c']) && preg_match('/^#[0-9a-f]{6}$/i', $ml['c'])) ? strtolower($ml['c']) : null;
            $visible = $ml && array_key_exists('v', $ml) ? (bool)$ml['v'] : !self::isHiddenByStyle($g);
            $count = ($ml && isset($ml['k'])) ? (int)$ml['k'] : $g->getElementsByTagName('*')->length;
            $gIdx = $groupOrder[$group] ?? 999;

            $layers[] = [
                'layer_key' => $key,
                'source_name' => $sourceName,
                'group_name' => mb_substr(self::cleanName($group), 0, 100) ?: 'Ostatní',
                'color' => $color,
                'default_visible' => $visible ? 1 : 0,
                'element_count' => $count,
                'sort_order' => $gIdx * 1000 + (($ml && isset($ml['i'])) ? min(999, (int)$ml['i']) : min(999, $i)),
            ];
            $i++;
        }

        // Pomocné atributy názvů a všechna id odstraníme (kolize s prvky stránky)
        $xp = new DOMXPath($doc);
        foreach ($xp->query('//@id | //@data-name') as $a) {
            $a->ownerElement->removeAttributeNode($a);
        }
        foreach ($xp->query('//*[local-name()="g"]') as $g) {
            $attr = $g->getAttributeNodeNS('http://www.inkscape.org/namespaces/inkscape', 'label');
            if ($attr) $g->removeAttributeNode($attr);
            if ($g->hasAttribute('inkscape:label')) $g->removeAttribute('inkscape:label');
            // viditelnost vrstev řídí prohlížeč, ne inline styl ze souboru
            if ($g->hasAttribute('data-layer')) {
                $st = self::stripDisplayNone($g->getAttribute('style'));
                if ($st === '') $g->removeAttribute('style'); else $g->setAttribute('style', $st);
            }
        }

        // Rozměry výkresu
        $full = null;
        if ($meta && isset($meta['full'])) $full = self::cleanViewBox($meta['full']);
        if (!$full && $root->hasAttribute('viewBox')) {
            $full = self::cleanViewBox(preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))));
        }
        if (!$full && is_numeric($root->getAttribute('width')) && is_numeric($root->getAttribute('height'))) {
            $full = self::cleanViewBox([0, 0, $root->getAttribute('width'), $root->getAttribute('height')]);
        }
        $init = ($meta && isset($meta['init'])) ? self::cleanViewBox($meta['init']) : null;

        // Kořen <svg> se v prohlížeči nahrazuje vlastním, ukládá se jen obsah
        foreach (['width', 'height', 'viewBox', 'preserveAspectRatio', 'style', 'class'] as $a) {
            $root->removeAttribute($a);
        }

        $rooms = [];
        if ($meta && isset($meta['rooms']) && is_array($meta['rooms'])) {
            $rooms = self::cleanRooms($meta['rooms']);
        }

        $out = $doc->saveXML($root);
        if ($out === false) {
            throw new RuntimeException('Výkres se nepodařilo uložit.');
        }

        return [
            'kind' => 'svg',
            'svg' => $out,
            'layers' => $layers,
            'rooms' => $rooms,
            'full' => $full,
            'init' => $init ?: $full,
            'width' => null,
            'height' => null,
        ];
    }

    private static function findLayerGroups(DOMElement $root, array $metaLayers) {
        // a) HTML export: hledáme <g id="L{i}"> kdekoli
        if ($metaLayers) {
            $found = [];
            foreach ($root->getElementsByTagName('g') as $g) {
                $id = $g->getAttribute('id');
                if ($id !== '' && isset($metaLayers[$id])) {
                    $found[] = ['el' => $g, 'name' => (string)$metaLayers[$id]['n'], 'meta' => $metaLayers[$id]];
                }
            }
            if ($found) return $found;
        }

        // b) obecné SVG: děti kořene; pokud je tam jen jeden obalový <g>, jdeme o úroveň níž
        $container = $root;
        for ($depth = 0; $depth < 3; $depth++) {
            $gs = [];
            foreach ($container->childNodes as $c) {
                if ($c instanceof DOMElement && $c->localName === 'g') $gs[] = $c;
            }
            if (count($gs) === 1 && !self::labelOf($gs[0], true)) {
                $container = $gs[0];
                continue;
            }
            break;
        }

        $found = [];
        foreach ($container->childNodes as $c) {
            if ($c instanceof DOMElement && $c->localName === 'g') {
                $found[] = ['el' => $c, 'name' => self::labelOf($c, false), 'meta' => null];
            }
        }
        return $found;
    }

    private static function labelOf(DOMElement $g, $strict) {
        $label = $g->getAttributeNS('http://www.inkscape.org/namespaces/inkscape', 'label');
        if ($label === '') $label = $g->getAttribute('inkscape:label');
        if ($label === '') $label = $g->getAttribute('data-name');
        if ($label === '' && !$strict) $label = $g->getAttribute('id');
        if ($label === '' && $strict && $g->getAttribute('id') !== '' && $g->getAttribute('id') !== 'root') {
            $label = $g->getAttribute('id');
        }
        return $label;
    }

    private static function isHiddenByStyle(DOMElement $g) {
        return $g->getAttribute('display') === 'none'
            || preg_match('/display\s*:\s*none/i', $g->getAttribute('style'));
    }

    private static function stripDisplayNone($style) {
        $parts = array_filter(array_map('trim', explode(';', (string)$style)), function ($p) {
            return $p !== '' && !preg_match('/^display\s*:/i', $p);
        });
        return implode(';', $parts);
    }

    // ------------------------------------------------------------------
    // Rastr
    // ------------------------------------------------------------------
    private static function importRaster($data, $imgInfo) {
        $w = (int)$imgInfo[0]; $h = (int)$imgInfo[1];
        if ($w < 1 || $h < 1) {
            throw new RuntimeException('Obrázek nemá platné rozměry.');
        }
        if ($w * $h > self::MAX_RASTER_PIXELS) {
            throw new RuntimeException('Obrázek je příliš velký (' . $w . '×' . $h . ' px). Maximum je ' . round(self::MAX_RASTER_PIXELS / 1e6) . ' Mpx – zmenšete jej nebo použijte SVG.');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new RuntimeException('Na serveru chybí knihovna GD pro zpracování obrázků.');
        }
        $img = @imagecreatefromstring($data);
        if (!$img) {
            throw new RuntimeException('Obrázek se nepodařilo zpracovat.');
        }
        // Převzorkování odstraní metadata i případný přidaný obsah (polyglot soubory)
        ob_start();
        if ($imgInfo[2] === IMAGETYPE_JPEG) {
            imagejpeg($img, null, 90);
            $ext = 'jpg';
        } else {
            imagesavealpha($img, true);
            imagepng($img, null, 6);
            $ext = 'png';
        }
        $out = ob_get_clean();
        imagedestroy($img);

        $full = [0, 0, $w, $h];
        return [
            'kind' => 'image',
            'raster' => $out,
            'ext' => $ext,
            'layers' => [],
            'rooms' => [],
            'full' => $full,
            'init' => $full,
            'width' => $w,
            'height' => $h,
        ];
    }

    // ------------------------------------------------------------------
    // Pomocné
    // ------------------------------------------------------------------
    public static function cleanViewBox($v) {
        if (!is_array($v) || count($v) !== 4) return null;
        $out = [];
        foreach (array_values($v) as $n) {
            if (!is_numeric($n) || !is_finite((float)$n)) return null;
            $out[] = round((float)$n, 3);
        }
        if ($out[2] <= 0 || $out[3] <= 0) return null;
        return $out;
    }

    public static function cleanRooms($rooms) {
        $out = [];
        foreach ($rooms as $r) {
            if (!is_array($r) || count($r) < 3) continue;
            $name = self::cleanName((string)$r[0]);
            if ($name === '' || !is_numeric($r[1]) || !is_numeric($r[2])) continue;
            $size = isset($r[3]) && is_numeric($r[3]) ? (float)$r[3] : 0;
            $out[] = [mb_substr($name, 0, 60), round((float)$r[1], 2), round((float)$r[2], 2), round($size, 2)];
            if (count($out) >= 20000) break;
        }
        return $out;
    }

    /**
     * Vytáhne čísla místností z textů jedné vrstvy uloženého SVG.
     * Pozice = posun z transform="matrix(a b c d e f)" / translate() nebo x,y.
     */
    public static function extractRooms($svgString, $layerKey) {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svgString, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) return [];

        $rooms = [];
        $xp = new DOMXPath($doc);
        $key = preg_replace('/[^A-Za-z0-9_]/', '', (string)$layerKey);
        foreach ($xp->query('//*[@data-layer="' . $key . '"]//*[local-name()="text"]') as $t) {
            $name = self::cleanName(preg_replace('/\s+/u', ' ', $t->textContent));
            if ($name === '') continue;
            $x = (float)$t->getAttribute('x'); $y = (float)$t->getAttribute('y');
            $tr = $t->getAttribute('transform');
            if (preg_match('/matrix\(\s*([^)]+)\)/', $tr, $m)) {
                $p = preg_split('/[\s,]+/', trim($m[1]));
                if (count($p) === 6) { $x += (float)$p[4]; $y += (float)$p[5]; }
            } elseif (preg_match('/translate\(\s*([-\d.eE+]+)[\s,]*([-\d.eE+]*)\s*\)/', $tr, $m)) {
                $x += (float)$m[1]; $y += (float)($m[2] !== '' ? $m[2] : 0);
            }
            $fs = (float)$t->getAttribute('font-size');
            $rooms[] = [$name, $x, $y, $fs];
        }
        return self::cleanRooms($rooms);
    }

    private static function cleanName($s) {
        $s = preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$s);
        return trim(mb_substr((string)$s, 0, 190));
    }
}
