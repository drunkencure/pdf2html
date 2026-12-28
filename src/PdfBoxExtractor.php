<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;
use WeakMap;

/**
 * `pdftocairo -svg` 결과에서 글을 둘러싼 박스(테두리가 있는 사각형)를 찾는다.
 * 선 네 개를 따로 그린 박스는 안에 다른 선이 없을 때만 찾는다.
 */
class PdfBoxExtractor
{
    /** @var WeakMap<DOMDocument, array<string, array<int, array<int, float>>>>|null */
    private ?WeakMap $clip_areas = null;

    private const MIN_WIDTH_RATIO = 0.4;

    private const MIN_HEIGHT_RATIO = 0.05;

    /** 가로세로가 모두 이 비율을 넘으면 페이지 장식 테두리로 본다 */
    private const PAGE_BORDER_RATIO = 0.93;

    /** 선의 끝이 이 간격 안이면 맞닿은 것으로 본다 */
    private const LINE_TOLERANCE = 3.0;

    /** 가로세로가 이 비율 이상인 칠은 먼저 그린 내용을 덮는 것으로 본다 */
    private const COVER_RATIO = 0.7;

    private const NUMBER = '-?\d+(?:\.\d+)?(?:e-?\d+)?';

    /**
     * @param  bool  $applies_clip  숨은 복사본이 있는 페이지는 클립에 잘리고 남은 부분만 박스로 본다
     * @return array<int, array{0: float, 1: float, 2: float, 3: float}> 페이지 비율로 나타낸 [왼쪽, 위, 오른쪽, 아래]
     */
    public function extract(string $svg, bool $applies_clip = false): array
    {
        [$document, $width, $height] = $this->load_svg($svg);
        if ($document === null) {
            return [];
        }

        $rectangles = [];
        foreach ($document->getElementsByTagName('path') as $path) {
            $bounds = $this->is_stroked_outside_definitions($path) ? $this->rectangle_bounds($path) : null;
            if ($bounds !== null) {
                // 네 변이 모두 잘려 나간 사각형은 화면에 없다. 일부가 보이면 숨은 복사본이 있는 쪽만 보이는 부분으로 줄인다.
                $visible = $this->visible_part($document, $path, $bounds);
                $bounds = $visible === null || $applies_clip ? $visible : $bounds;
            }
            if ($bounds !== null) {
                $rectangles[] = $bounds;
            }
        }

        // 선에는 클립을 적용하지 않으므로 숨은 복사본이 있는 페이지에서는 선으로 박스를 만들지 않는다.
        if ($applies_clip) {
            $rectangles = $this->merge_connected($rectangles);
        } else {
            array_push($rectangles, ...$this->boxes_from_lines($document));
        }

        $boxes = [];
        foreach ($rectangles as [$left, $top, $right, $bottom]) {
            $width_ratio = ($right - $left) / $width;
            $height_ratio = ($bottom - $top) / $height;

            if ($width_ratio < self::MIN_WIDTH_RATIO || $height_ratio < self::MIN_HEIGHT_RATIO
                || ($width_ratio > self::PAGE_BORDER_RATIO && $height_ratio > self::PAGE_BORDER_RATIO)) {
                continue;
            }

            $box = [round($left / $width, 4), round($top / $height, 4), round($right / $width, 4), round($bottom / $height, 4)];
            if (! in_array($box, $boxes, true)) {
                $boxes[] = $box;
            }
        }

        return $boxes;
    }

    /**
     * 각주 구분선을 찾는다. 쪽 아래쪽 왼편에 홀로 그은 짧은 가로선이다. 표의 선은 옆 선과 이어지거나 세로선이 닿는다.
     *
     * @return float|null 쪽 높이에 대한 세로 위치의 비율
     */
    public function footnote_rule(string $svg): ?float
    {
        [$document, $width, $height] = $this->load_svg($svg);
        if ($document === null) {
            return null;
        }

        $lines = [];
        foreach ($document->getElementsByTagName('path') as $path) {
            $line = $this->is_stroked_outside_definitions($path) ? $this->line_bounds($path) : null;
            if ($line !== null) {
                $lines[] = $line;
            }
        }
        $lines = array_values(array_unique($lines, SORT_REGULAR));

        $found = null;
        foreach ($lines as $index => [$left, $top, $right, $bottom]) {
            $length = ($right - $left) / $width;
            if ($bottom - $top >= 1 || $top < $height * 0.45 || $left > $width * 0.3 || $length < 0.08 || $length > 0.3) {
                continue;
            }

            foreach ($lines as $other_index => $other) {
                $touches = $other_index !== $index
                    && $other[0] <= $right + self::LINE_TOLERANCE && $other[2] >= $left - self::LINE_TOLERANCE
                    && $other[1] <= $top + self::LINE_TOLERANCE && $other[3] >= $top - self::LINE_TOLERANCE;
                if ($touches) {
                    continue 2;
                }
            }

            $found = max($found ?? 0.0, round($top / $height, 4));
        }

        return $found;
    }

    /**
     * 양 끝이 같은 가로선 두 개와 그 끝을 잇는 세로선 두 개를 박스로 본다.
     * 안에 다른 선이 있으면 표나 그래프의 격자일 수 있어 제외한다.
     *
     * @return array<int, array{0: float, 1: float, 2: float, 3: float}>
     */
    private function boxes_from_lines(DOMDocument $document): array
    {
        $horizontals = [];
        $verticals = [];
        foreach ($document->getElementsByTagName('path') as $path) {
            $line = $this->is_stroked_outside_definitions($path) ? $this->line_bounds($path) : null;
            if ($line === null) {
                continue;
            }

            if ($line[3] - $line[1] < 1) {
                $horizontals[] = $line;
            } elseif ($line[2] - $line[0] < 1) {
                $verticals[] = $line;
            }
        }

        // 같은 선을 겹쳐 그린 문서가 있다. 같은 선은 같은 상자만 만들므로 하나만 남긴다.
        $horizontals = array_values(array_unique($horizontals, SORT_REGULAR));
        $verticals = array_values(array_unique($verticals, SORT_REGULAR));
        $lines = [...$horizontals, ...$verticals];

        $near = static fn (float $a, float $b): bool => abs($a - $b) < self::LINE_TOLERANCE;
        $boxes = [];
        // 상자의 위아래 선은 양 끝이 세로선에 닿아야 한다. 그래프 눈금처럼 가로선만 만 개가 넘는 쪽은 닿는 선만 짝지어야 끝난다.
        // 아랫선의 끝은 윗선에서 오차만큼 벗어날 수 있어 좌우는 두 배까지 본다.
        $tops = array_filter($horizontals, fn (array $line): bool => $this->touches_vertical($verticals, $line, 1, self::LINE_TOLERANCE));
        $bottoms = array_filter($horizontals, fn (array $line): bool => $this->touches_vertical($verticals, $line, 3, self::LINE_TOLERANCE * 2));
        foreach ($tops as $top) {
            foreach ($bottoms as $bottom) {
                if ($bottom[1] - $top[1] < self::LINE_TOLERANCE || ! $near($top[0], $bottom[0]) || ! $near($top[2], $bottom[2])) {
                    continue;
                }

                $box = [$top[0], $top[1], $top[2], $bottom[1]];
                if ($this->has_side($verticals, $box[0], $box) && $this->has_side($verticals, $box[2], $box) && ! $this->is_crossed($lines, $box)) {
                    $boxes[] = $box;
                }
            }
        }

        return $boxes;
    }

    /**
     * 가로선의 양 끝이 각각 어떤 세로선의 끝에 닿는지 본다.
     *
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $verticals
     * @param  array{0: float, 1: float, 2: float, 3: float}  $horizontal
     * @param  int  $end  세로선의 위쪽 끝(1)과 아래쪽 끝(3)
     */
    private function touches_vertical(array $verticals, array $horizontal, int $end, float $x_tolerance): bool
    {
        foreach ([$horizontal[0], $horizontal[2]] as $x) {
            foreach ($verticals as $line) {
                if (abs($line[0] - $x) < $x_tolerance && abs($line[$end] - $horizontal[1]) < self::LINE_TOLERANCE) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $verticals
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     */
    private function has_side(array $verticals, float $x, array $box): bool
    {
        foreach ($verticals as $line) {
            if (abs($line[0] - $x) < self::LINE_TOLERANCE && abs($line[1] - $box[1]) < self::LINE_TOLERANCE && abs($line[3] - $box[3]) < self::LINE_TOLERANCE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $lines
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     */
    private function is_crossed(array $lines, array $box): bool
    {
        foreach ($lines as $line) {
            if ($line[0] < $box[2] - self::LINE_TOLERANCE && $line[2] > $box[0] + self::LINE_TOLERANCE
                && $line[1] < $box[3] - self::LINE_TOLERANCE && $line[3] > $box[1] + self::LINE_TOLERANCE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: float}|null 점 두 개로 된 직선의 좌표 범위
     */
    private function line_bounds(DOMElement $path): ?array
    {
        $point = '\s*('.self::NUMBER.')\s+('.self::NUMBER.')\s*';
        if (preg_match("/^\s*M{$point}L{$point}$/", $path->getAttribute('d'), $matches) !== 1) {
            return null;
        }

        $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if (preg_match('/matrix\(([^)]*)\)/', $path->getAttribute('transform'), $transform) === 1) {
            $matrix = array_map('floatval', explode(',', $transform[1]));
        }
        [$a, $b, $c, $d, $e, $f] = $matrix;
        if ($b !== 0.0 || $c !== 0.0) {
            return null;
        }

        $xs = [$a * (float) $matches[1] + $e, $a * (float) $matches[3] + $e];
        $ys = [$d * (float) $matches[2] + $f, $d * (float) $matches[4] + $f];

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * 사각형의 변이 하나도 클립 안에 없으면 화면에 선이 보이지 않는다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bounds
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function visible_part(DOMDocument $document, DOMElement $path, array $bounds): ?array
    {
        $clip = null;
        for ($node = $path; $node instanceof DOMElement; $node = $node->parentNode) {
            if (preg_match('/url\(#([^)]+)\)/', $node->getAttribute('clip-path'), $matches) !== 1) {
                continue;
            }

            foreach ($this->clip_areas($document)[$matches[1]] ?? [] as $area) {
                $clip = $clip === null ? $area : [max($clip[0], $area[0]), max($clip[1], $area[1]), min($clip[2], $area[2]), min($clip[3], $area[3])];
            }
        }

        if ($clip === null) {
            return $bounds;
        }

        $part = [max($bounds[0], $clip[0]), max($bounds[1], $clip[1]), min($bounds[2], $clip[2]), min($bounds[3], $clip[3])];
        if ($part[0] >= $part[2] || $part[1] >= $part[3]) {
            return null;
        }

        $shows_vertical_edge = abs($part[0] - $bounds[0]) < 1 || abs($part[2] - $bounds[2]) < 1;
        $shows_horizontal_edge = abs($part[1] - $bounds[1]) < 1 || abs($part[3] - $bounds[3]) < 1;

        return $shows_vertical_edge || $shows_horizontal_edge ? $part : null;
    }

    /**
     * 클립 번호별 사각형. 선마다 문서를 다시 훑으면 선과 클립이 많은 쪽에서 몇 분씩 걸려 문서마다 한 번만 만든다.
     *
     * @return array<string, array<int, array{0: float, 1: float, 2: float, 3: float}>>
     */
    private function clip_areas(DOMDocument $document): array
    {
        $this->clip_areas ??= new WeakMap;

        if (! isset($this->clip_areas[$document])) {
            $areas = [];
            foreach ($document->getElementsByTagName('clipPath') as $candidate) {
                $shape = $candidate->getElementsByTagName('path')->item(0);
                $area = $shape === null ? null : $this->rectangle_bounds($shape);
                if ($area !== null) {
                    $areas[$candidate->getAttribute('id')][] = $area;
                }
            }
            $this->clip_areas[$document] = $areas;
        }

        return $this->clip_areas[$document];
    }

    /**
     * 좌우 위치가 같고 위아래로 맞닿은 조각은 하나의 박스다.
     *
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $rectangles
     * @return array<int, array{0: float, 1: float, 2: float, 3: float}>
     */
    private function merge_connected(array $rectangles): array
    {
        usort($rectangles, static fn (array $a, array $b): int => $a[1] <=> $b[1]);

        $merged = [];
        foreach ($rectangles as $rectangle) {
            foreach ($merged as $index => $other) {
                if (abs($other[0] - $rectangle[0]) < 3 && abs($other[2] - $rectangle[2]) < 3 && $rectangle[1] <= $other[3] + 2) {
                    $merged[$index][3] = max($other[3], $rectangle[3]);

                    continue 2;
                }
            }

            $merged[] = $rectangle;
        }

        return $merged;
    }

    /**
     * 글을 그린 뒤 쪽 대부분을 불투명하게 덮어 칠하면, 먼저 그린 글은 화면에 보이지 않지만 글자 추출에는 남는다.
     * 그런 쪽만 마지막 덮기를 기준으로 글리프를 나눈다.
     *
     * @return array{aspect: float, covered: array<int, array{0: float, 1: float}>, visible: array<int, array{0: float, 1: float}>}|null
     */
    public function covered_glyphs(string $svg): ?array
    {
        [$document, $width, $height] = $this->load_svg($svg);
        if ($document === null) {
            return null;
        }

        $glyphs = [];
        $covered_count = 0;
        foreach ($document->getElementsByTagName('*') as $element) {
            if ($element->tagName === 'use' && $element->hasAttribute('x') && $this->is_outside_definitions($element)) {
                $glyphs[] = [round((float) $element->getAttribute('x') / $width, 4), round((float) $element->getAttribute('y') / $height, 4)];
            } elseif ($element->tagName === 'path' && $this->covers_page($document, $element, $width, $height)) {
                $covered_count = count($glyphs);
            }
        }

        return $covered_count === 0
            ? null
            : ['aspect' => round($width / $height, 3), 'covered' => array_slice($glyphs, 0, $covered_count), 'visible' => array_slice($glyphs, $covered_count)];
    }

    private function covers_page(DOMDocument $document, DOMElement $path, float $width, float $height): bool
    {
        if (in_array($path->getAttribute('fill'), ['', 'none'], true) || ! $this->is_outside_definitions($path)) {
            return false;
        }

        for ($node = $path; $node instanceof DOMElement; $node = $node->parentNode) {
            foreach (['opacity', 'fill-opacity'] as $attribute) {
                if ($node->hasAttribute($attribute) && (float) $node->getAttribute($attribute) < 1) {
                    return false;
                }
            }
            if ($node->hasAttribute('mask')) {
                return false;
            }
        }

        $bounds = $this->rectangle_bounds($path);
        $bounds = $bounds === null ? null : $this->visible_part($document, $path, $bounds);

        return $bounds !== null
            && min($bounds[2], $width) - max($bounds[0], 0) >= $width * self::COVER_RATIO
            && min($bounds[3], $height) - max($bounds[1], 0) >= $height * self::COVER_RATIO;
    }

    /**
     * @return array<int, array{0: float, 1: float}> 화면에 그려진 글리프의 페이지 비율 좌표
     */
    public function glyph_positions(string $svg): array
    {
        [$document, $width, $height] = $this->load_svg($svg);
        if ($document === null) {
            return [];
        }

        $glyphs = [];
        foreach ($document->getElementsByTagName('use') as $use) {
            if ($this->is_outside_definitions($use)) {
                $glyphs[] = [round((float) $use->getAttribute('x') / $width, 4), round((float) $use->getAttribute('y') / $height, 4)];
            }
        }

        return $glyphs;
    }

    /**
     * @return array{0: DOMDocument|null, 1: float, 2: float}
     */
    private function load_svg(string $svg): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $svg !== '' && $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [null, 0, 0];
        }

        $view_box = preg_split('/\s+/', trim($document->documentElement->getAttribute('viewBox')));
        $width = (float) ($view_box[2] ?? 0);
        $height = (float) ($view_box[3] ?? 0);

        return $width > 0 && $height > 0 ? [$document, $width, $height] : [null, 0, 0];
    }

    private function is_stroked_outside_definitions(DOMElement $path): bool
    {
        return ! in_array($path->getAttribute('stroke'), ['', 'none'], true) && $this->is_outside_definitions($path);
    }

    private function is_outside_definitions(DOMElement $element): bool
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if (in_array($node->tagName, ['defs', 'clipPath', 'symbol', 'mask'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * 가로선과 세로선만으로 닫힌 사각형이면 좌표 범위를 반환한다.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function rectangle_bounds(DOMElement $path): ?array
    {
        $point = '\s*'.self::NUMBER.'\s+'.self::NUMBER.'\s*';
        if (preg_match("/^\s*M{$point}(?:L{$point}){3,4}Z(?:\s*M{$point})?\s*$/", $path->getAttribute('d'), $matches) !== 1) {
            return null;
        }

        preg_match_all('/'.self::NUMBER.'/', strstr($path->getAttribute('d'), 'Z', true), $numbers);
        $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if (preg_match('/matrix\(([^)]*)\)/', $path->getAttribute('transform'), $transform) === 1) {
            $matrix = array_map('floatval', explode(',', $transform[1]));
        }
        [$a, $b, $c, $d, $e, $f] = $matrix;
        if ($b !== 0.0 || $c !== 0.0) {
            return null;
        }

        $xs = [];
        $ys = [];
        foreach (array_chunk(array_map('floatval', $numbers[0]), 2) as [$x, $y]) {
            $xs[] = $a * $x + $e;
            $ys[] = $d * $y + $f;
        }

        $bounds = [min($xs), min($ys), max($xs), max($ys)];

        foreach ($xs as $index => $x) {
            $on_vertical = abs($x - $bounds[0]) < 1 || abs($x - $bounds[2]) < 1;
            $on_horizontal = abs($ys[$index] - $bounds[1]) < 1 || abs($ys[$index] - $bounds[3]) < 1;
            if (! $on_vertical || ! $on_horizontal) {
                return null;
            }
        }

        return $bounds;
    }
}
