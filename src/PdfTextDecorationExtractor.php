<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;

/**
 * `pdftocairo -svg` 결과에서 pdftohtml XML에 없는 글자 서식(밑줄, 배경색, 합성 기울임)의 근거를 찾는다.
 * 기울임 글꼴이 없는 글꼴(대부분의 한글 글꼴)은 글자 모양 자체를 기울여 그리므로 글리프의 세로획 기울기로 알아낸다.
 */
class PdfTextDecorationExtractor
{
    private const XLINK = 'http://www.w3.org/1999/xlink';

    /** 이보다 굵은 선이나 두꺼운 사각형은 밑줄이 아니다(pt) */
    private const UNDERLINE_MAX_THICKNESS = 2.5;

    /** 배경색으로 볼 사각형의 높이 범위(pt) */
    private const HIGHLIGHT_MIN_HEIGHT = 5.0;

    private const HIGHLIGHT_MAX_HEIGHT = 60.0;

    /** 모든 색 성분이 이 이상이면 흰 바탕, 이 이하이면 검은 도형으로 보고 배경색에서 뺀다 */
    private const WHITE_LEVEL = 0xF5;

    private const DARK_LEVEL = 0x40;

    /** 세로획의 기울기(가로/세로)가 이 범위면 기운 글자, UPRIGHT 미만이면 바로 선 글자다 */
    private const SLANT_MIN = 0.15;

    private const SLANT_MAX = 0.45;

    private const UPRIGHT_MAX = 0.05;

    /**
     * 좌표는 모두 페이지에 대한 비율이다.
     *
     * @return array{aspect: float, glyphs: array<int, array{0: float, 1: float, 2: bool|null}>, underlines: array<int, array{0: float, 1: float, 2: float}>, highlights: array<int, array{0: float, 1: float, 2: float, 3: float, 4: string}>}|null
     */
    public function extract(string $svg): ?array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $svg !== '' && $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return null;
        }

        $view_box = preg_split('/\s+/', trim($document->documentElement->getAttribute('viewBox')));
        $width = (float) ($view_box[2] ?? 0);
        $height = (float) ($view_box[3] ?? 0);
        if ($width <= 0 || $height <= 0) {
            return null;
        }

        $slants = [];
        foreach ($document->getElementsByTagName('g') as $group) {
            $id = $group->getAttribute('id');
            if (str_starts_with($id, 'glyph')) {
                $path = $group->getElementsByTagName('path')->item(0);
                $slants[$id] = $path === null ? null : $this->slant_of($path->getAttribute('d'));
            }
        }

        $glyphs = [];
        foreach ($document->getElementsByTagName('use') as $use) {
            $id = ltrim($use->getAttributeNS(self::XLINK, 'href') ?: $use->getAttribute('href'), '#');
            if (array_key_exists($id, $slants) && $this->is_drawn($use)) {
                $glyphs[] = [(float) $use->getAttribute('x') / $width, (float) $use->getAttribute('y') / $height, $slants[$id]];
            }
        }

        $underlines = [];
        $highlights = [];
        foreach ($document->getElementsByTagName('path') as $path) {
            if (! $this->is_drawn($path)) {
                continue;
            }

            $stroke = $this->color_of($path->getAttribute('stroke'));
            $fill = $this->color_of($path->getAttribute('fill'));
            if ($stroke === null && $fill === null) {
                continue;
            }

            $bounds = $this->bounds_of($path);
            if ($bounds === null) {
                continue;
            }

            [$left, $top, $right, $bottom, $is_rectangle, $scale] = $bounds;
            $thickness = $bottom - $top + ($stroke === null ? 0 : (float) ($path->getAttribute('stroke-width') ?: 1) * $scale);

            if ($thickness <= self::UNDERLINE_MAX_THICKNESS) {
                $color = $stroke ?? $fill;
                if ($right - $left > 3 && $this->darkest($color) < self::WHITE_LEVEL) {
                    $underlines[] = [$left / $width, $right / $width, ($top + $bottom) / 2 / $height];
                }

                continue;
            }

            if ($fill !== null && $is_rectangle && $path->getAttribute('fill-opacity') !== '0'
                && $bottom - $top >= self::HIGHLIGHT_MIN_HEIGHT && $bottom - $top <= self::HIGHLIGHT_MAX_HEIGHT
                && $this->darkest($fill) < self::WHITE_LEVEL && $this->lightest($fill) > self::DARK_LEVEL) {
                $highlights[] = [$left / $width, $top / $height, $right / $width, $bottom / $height, $fill];
            }
        }

        return ['aspect' => $width / $height, 'glyphs' => $glyphs, 'underlines' => $underlines, 'highlights' => $highlights];
    }

    /** 정의(defs, clipPath, 글리프) 안의 요소는 화면에 직접 그려지지 않는다. */
    private function is_drawn(DOMElement $element): bool
    {
        for ($parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if (in_array($parent->tagName, ['defs', 'clipPath', 'mask', 'symbol', 'pattern'], true) || str_starts_with($parent->getAttribute('id'), 'glyph')) {
                return false;
            }
        }

        return true;
    }

    /** 긴 직선 획이 모두 같은 쪽으로 기울었으면 true, 바로 선 획이 있으면 false, 획이 없어 알 수 없으면 null. */
    private function slant_of(string $data): ?bool
    {
        preg_match_all('/([MLCZ])([^MLCZ]*)/', $data, $commands, PREG_SET_ORDER);
        $segments = [];
        $ys = [];
        $start = $current = null;
        foreach ($commands as [, $command, $arguments]) {
            $numbers = array_map('floatval', preg_split('/\s+/', trim($arguments), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $point = count($numbers) >= 2 ? array_slice($numbers, -2) : $start;
            if ($point === null) {
                continue;
            }
            if ($command === 'M') {
                $start = $point;
            } elseif ($command !== 'C' && $current !== null) {
                $segments[] = [$current, $point];
            }
            $current = $point;
            $ys[] = $point[1];
        }

        if ($ys === []) {
            return null;
        }

        $min_length = max(2.0, (max($ys) - min($ys)) * 0.2);
        $slanted = 0;
        $upright = 0;
        $backward = 0;
        foreach ($segments as [$from, $to]) {
            $rise = $to[1] - $from[1];
            if (abs($rise) < $min_length) {
                continue;
            }

            $slope = -($to[0] - $from[0]) / $rise;
            if (abs($slope) < self::UPRIGHT_MAX) {
                $upright++;
            } elseif ($slope >= self::SLANT_MIN && $slope <= self::SLANT_MAX) {
                $slanted++;
            } elseif ($slope < 0) {
                $backward++;
            }
        }

        if ($upright > 0) {
            return false;
        }

        return $slanted >= 2 && $backward === 0 ? true : null;
    }

    /**
     * 직선으로만 이루어진 경로의 범위를 구한다. 곡선이 있으면 null이다.
     *
     * @return array{0: float, 1: float, 2: float, 3: float, 4: bool, 5: float}|null [왼쪽, 위, 오른쪽, 아래, 사각형인지, 배율]
     */
    private function bounds_of(DOMElement $path): ?array
    {
        $data = $path->getAttribute('d');
        if (preg_match('/[^MLZ\d\s.\-e]/', $data) === 1) {
            return null;
        }

        $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if (preg_match('/matrix\(([^)]+)\)/', $path->getAttribute('transform'), $match) === 1) {
            $matrix = array_map('floatval', preg_split('/[\s,]+/', trim($match[1])) ?: []);
        }
        [$a, $b, $c, $d, $e, $f] = $matrix;

        preg_match_all('/[ML]\s*(-?[\d.]+(?:e-?\d+)?)\s+(-?[\d.]+(?:e-?\d+)?)/', $data, $points, PREG_SET_ORDER);
        if (count($points) < 2) {
            return null;
        }

        $xs = [];
        $ys = [];
        foreach ($points as [, $x, $y]) {
            $xs[] = $a * $x + $c * $y + $e;
            $ys[] = $b * $x + $d * $y + $f;
        }

        $left = min($xs);
        $right = max($xs);
        $top = min($ys);
        $bottom = max($ys);
        $is_rectangle = true;
        foreach ($xs as $index => $x) {
            $is_rectangle = $is_rectangle && min($x - $left, $right - $x) < 0.5 && min($ys[$index] - $top, $bottom - $ys[$index]) < 0.5;
        }

        return [$left, $top, $right, $bottom, $is_rectangle && count($points) >= 4, abs($d) ?: 1.0];
    }

    private function color_of(string $value): ?string
    {
        if (preg_match('/^rgb\(\s*([\d.]+)%\s*,\s*([\d.]+)%\s*,\s*([\d.]+)%\s*\)$/', $value, $match) !== 1) {
            return null;
        }

        return sprintf('#%02x%02x%02x', ...array_map(static fn (string $percent): int => (int) round((float) $percent * 2.55), array_slice($match, 1)));
    }

    private function darkest(string $color): int
    {
        return (int) min(array_map('hexdec', str_split(substr($color, 1), 2)));
    }

    private function lightest(string $color): int
    {
        return (int) max(array_map('hexdec', str_split(substr($color, 1), 2)));
    }
}
