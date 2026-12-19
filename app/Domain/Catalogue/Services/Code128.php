<?php

namespace App\Domain\Catalogue\Services;

use InvalidArgumentException;

/**
 * Code 128 barcode as SVG, drawn on the server so stickers need no library or network. Code set C
 * packs all-digit values two digits per symbol; everything else printable uses code set B. Every
 * handheld scanner reads Code 128, and the POS scan matches the SKU it carries.
 */
final class Code128
{
    /** Bar/space widths for symbol values 0–106 (106 = stop, which carries a final 2-module bar). */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const START_B = 104;

    private const START_C = 105;

    private const STOP = 106;

    /** @return list<int> symbol values including start, check and stop */
    public function symbols(string $value): array
    {
        if ($value === '' || preg_match('/[^\x20-\x7E]/', $value)) {
            throw new InvalidArgumentException('A Code 128 barcode takes printable ASCII text only.');
        }
        if (preg_match('/^(\d\d){2,}$/', $value)) {
            $symbols = [self::START_C];
            foreach (str_split($value, 2) as $pair) {
                $symbols[] = (int) $pair;
            }
        } else {
            $symbols = [self::START_B];
            foreach (str_split($value) as $character) {
                $symbols[] = ord($character) - 32;
            }
        }
        $check = $symbols[0];
        foreach (array_slice($symbols, 1) as $position => $symbol) {
            $check += ($position + 1) * $symbol;
        }
        $symbols[] = $check % 103;
        $symbols[] = self::STOP;

        return $symbols;
    }

    /** Alternating bar and space widths in modules, starting with a bar. */
    public function modules(string $value): array
    {
        $widths = [];
        foreach ($this->symbols($value) as $symbol) {
            foreach (str_split(self::PATTERNS[$symbol]) as $width) {
                $widths[] = (int) $width;
            }
        }

        return $widths;
    }

    /**
     * An SVG that stretches to the box it is placed in. Quiet zones of 10 modules sit on both sides,
     * so the label layout never has to add its own.
     */
    public function svg(string $value, string $label = ''): string
    {
        $quiet = 10;
        $x = $quiet;
        $bars = '';
        foreach ($this->modules($value) as $index => $width) {
            if ($index % 2 === 0) {
                $bars .= '<rect x="'.$x.'" y="0" width="'.$width.'" height="1"/>';
            }
            $x += $width;
        }
        $total = $x + $quiet;
        $title = htmlspecialchars($label !== '' ? $label : $value, ENT_QUOTES | ENT_XML1);

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$total.' 1" preserveAspectRatio="none" role="img" aria-label="Barcode '.$title.'" shape-rendering="crispEdges"><title>'.$title.'</title><g fill="#000">'.$bars.'</g></svg>';
    }
}
