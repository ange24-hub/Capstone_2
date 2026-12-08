<?php

namespace App\Services;

use DOMDocument;
use ZipArchive;

/** Add transparent signature pictures to the top of the corresponding printed-name cells. */
final class WorksheetSignatures
{
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing';
    private const ART = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private static function document(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        if (!$doc->loadXML($xml, LIBXML_NONET)) throw new \RuntimeException('Invalid worksheet artwork.');
        return $doc;
    }

    private static function relationships(ZipArchive $zip, string $part): DOMDocument
    {
        return self::document($zip->getFromName($part) ?: '<Relationships xmlns="'.self::PACKAGE.'"/>');
    }

    private static function addRelationship(DOMDocument $rels, string $type, string $target): string
    {
        $id = 'rSig'.bin2hex(random_bytes(6));
        $node = $rels->createElementNS(self::PACKAGE, 'Relationship');
        $node->setAttribute('Id', $id);
        $node->setAttribute('Type', self::REL.'/'.$type);
        $node->setAttribute('Target', $target);
        $rels->documentElement->appendChild($node);
        return $id;
    }

    private static function column(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $letter) $n = $n * 26 + ord($letter) - 64;
        return $n;
    }

    public static function add(ZipArchive $zip, string $sheetPath, DOMDocument $sheet, array $pictures): void
    {
        if (!$pictures) return;
        $dir = dirname($sheetPath);
        $sheetRelPath = $dir.'/_rels/'.basename($sheetPath).'.rels';
        $rels = self::relationships($zip, $sheetRelPath);
        $types = self::document($zip->getFromName('[Content_Types].xml'));
        $node = $sheet->getElementsByTagName('drawing')->item(0);
        if ($node) {
            $target = null;
            foreach ($rels->getElementsByTagName('Relationship') as $rel) {
                if ($rel->getAttribute('Id') === $node->getAttributeNS(self::REL, 'id')) $target = $rel->getAttribute('Target');
            }
            if (!$target || !preg_match('~^(?:\.\./|/xl/)(drawings/[\w.-]+\.xml)$~D', $target, $m)) {
                throw new \RuntimeException('Unsupported worksheet drawing location.');
            }
            $drawingPath = 'xl/'.$m[1];
            $drawing = self::document($zip->getFromName($drawingPath));
        } else {
            $drawingPath = 'xl/drawings/signatures-'.bin2hex(random_bytes(5)).'.xml';
            $drawing = self::document('<xdr:wsDr xmlns:xdr="'.self::DRAWING.'" xmlns:a="'.self::ART.'" xmlns:r="'.self::REL.'"/>');
            $node = $sheet->createElementNS($sheet->documentElement->namespaceURI, 'drawing');
            $id = self::addRelationship($rels, 'drawing', '../drawings/'.basename($drawingPath));
            $node->setAttributeNS(self::REL, 'r:id', $id);
            $before = null;
            foreach ($sheet->documentElement->childNodes as $child) {
                if (in_array($child->localName, ['legacyDrawing','legacyDrawingHF','picture','oleObjects','controls','webPublishItems','tableParts','extLst'], true)) { $before = $child; break; }
            }
            $sheet->documentElement->insertBefore($node, $before);
            $override = $types->createElementNS($types->documentElement->namespaceURI, 'Override');
            $override->setAttribute('PartName', '/'.$drawingPath);
            $override->setAttribute('ContentType', 'application/vnd.openxmlformats-officedocument.drawing+xml');
            $types->documentElement->appendChild($override);
        }

        $drawingRelPath = dirname($drawingPath).'/_rels/'.basename($drawingPath).'.rels';
        $drawingRels = self::relationships($zip, $drawingRelPath);
        $stylesXml = $zip->getFromName('xl/styles.xml');
        $styles = $stylesXml ? self::document($stylesXml) : null;
        $xfs = $styles?->getElementsByTagName('cellXfs')->item(0);
        $aligned = [];
        $maxId = 0;
        foreach ($drawing->getElementsByTagName('cNvPr') as $item) $maxId = max($maxId, (int) $item->getAttribute('id'));
        $format = $sheet->getElementsByTagName('sheetFormatPr')->item(0);
        $defaultWidth = (float) ($format?->getAttribute('defaultColWidth') ?: 8.43);
        foreach ($pictures as $cell => $bytes) {
            if (!preg_match('/^([A-Z]+)(\d+)$/D', $cell, $ref)) continue;
            $first = $last = self::column($ref[1]); $row = (int) $ref[2];
            foreach ($sheet->getElementsByTagName('mergeCell') as $merge) {
                if (preg_match('/^'.$cell.':([A-Z]+)\d+$/D', $merge->getAttribute('ref'), $m)) $last = self::column($m[1]);
            }
            $widths = array_fill($first, $last-$first+1, $defaultWidth);
            foreach ($sheet->getElementsByTagName('col') as $col) {
                for ($i=max($first, (int)$col->getAttribute('min')); $i<=min($last, (int)$col->getAttribute('max')); $i++) {
                    $widths[$i] = $col->getAttribute('hidden') === '1' ? 0 : (float) ($col->getAttribute('width') ?: $defaultWidth);
                }
            }
            $widths = array_map(static fn ($v) => max(0, (int) round($v*7)), $widths);
            $width = min(160, array_sum($widths)-4);
            if ($width < 5) continue;
            $height = $width / 5;
            $left = (array_sum($widths)-$width)/2;
            $col = $first;
            while ($col < $last && $left >= $widths[$col]) $left -= $widths[$col++];
            foreach ($sheet->getElementsByTagName('c') as $nameCell) {
                if ($nameCell->getAttribute('r') !== $cell) continue;
                $rowNode = $nameCell->parentNode;
                $base = (int) $nameCell->getAttribute('s');
                if (!isset($aligned[$base]) && $xfs) {
                    $xf = $xfs->getElementsByTagName('xf')->item($base)->cloneNode(true);
                    $align = $xf->getElementsByTagName('alignment')->item(0) ?? $xf->appendChild($styles->createElementNS($xf->namespaceURI,'alignment'));
                    $align->setAttribute('horizontal', 'center'); $align->setAttribute('vertical', 'bottom');
                    $xf->setAttribute('applyAlignment','1');
                    $aligned[$base] = $xfs->getElementsByTagName('xf')->length;
                    $xfs->appendChild($xf); $xfs->setAttribute('count',(string)($aligned[$base]+1));
                }
                if (isset($aligned[$base])) $nameCell->setAttribute('s',(string)$aligned[$base]);
                $rowNode->setAttribute('ht',(string) max((float)$rowNode->getAttribute('ht'), $height*0.75+20));
                $rowNode->setAttribute('customHeight','1');
                break;
            }
            $media = 'signature-'.bin2hex(random_bytes(6)).'.png';
            $zip->addFromString('xl/media/'.$media, $bytes);
            $rid = self::addRelationship($drawingRels, 'image', '../media/'.$media);
            $cx = (int)round($width*9525); $cy = (int)round($height*9525);
            $id = ++$maxId;
            $anchor = self::document('<xdr:oneCellAnchor xmlns:xdr="'.self::DRAWING.'" xmlns:a="'.self::ART.'" xmlns:r="'.self::REL.'"><xdr:from><xdr:col>'.($col-1).'</xdr:col><xdr:colOff>'.(int)round($left*9525).'</xdr:colOff><xdr:row>'.($row-1).'</xdr:row><xdr:rowOff>9525</xdr:rowOff></xdr:from><xdr:ext cx="'.$cx.'" cy="'.$cy.'"/><xdr:pic><xdr:nvPicPr><xdr:cNvPr id="'.$id.'" name="Signature '.$cell.'"/><xdr:cNvPicPr/></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="'.$rid.'"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>');
            $drawing->documentElement->appendChild($drawing->importNode($anchor->documentElement, true));
        }
        $hasPng = false;
        foreach ($types->getElementsByTagName('Default') as $item) $hasPng |= strtolower($item->getAttribute('Extension')) === 'png';
        if (!$hasPng) {
            $png = $types->createElementNS($types->documentElement->namespaceURI, 'Default');
            $png->setAttribute('Extension','png'); $png->setAttribute('ContentType','image/png');
            $types->documentElement->insertBefore($png,$types->documentElement->firstChild);
        }
        $parts = [$sheetRelPath => $rels, $drawingPath => $drawing, $drawingRelPath => $drawingRels, '[Content_Types].xml' => $types];
        if ($styles) $parts['xl/styles.xml'] = $styles;
        foreach ($parts as $path => $xml) {
            $zip->addFromString($path, $xml->saveXML());
        }
    }
}
