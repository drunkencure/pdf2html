<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;

/**
 * `pdftocairo -svg` 결과에서 화면에 배치된 래스터 이미지의 영역을 찾는다.
 * cairo는 이미지를 defs에 정의하고 `<use href="#source-N" transform="matrix(…)">`로 배치한다.
 */
class PdfFigureExtractor
{
    private const XLINK = 'http://www.w3.org/1999/xlink';

    /** 이 크기(쪽 대비)보다 작은 이미지는 장식이나 아이콘으로 본다 */
    private const MIN_WIDTH = 60.0;

    private const MIN_HEIGHT = 35.0;

    private const MIN_AREA_RATIO = 0.015;

    /** 가로세로 모두 이 비율을 넘으면 쪽 전체 배경(스캔 문서 등)으로 본다 */
    private const PAGE_BACKGROUND_RATIO = 0.9;

    /** 이 간격 이내로 맞닿은 이미지는 한 그림으로 합친다 */
    private const MERGE_GAP = 14.0;

    /**
     * @return array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}> 쪽 비율로 나타낸 [왼쪽, 위, 오른쪽, 아래]와 쪽 크기(pt)
     */
    public function extract(string $svg): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $svg !== '' && $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [];
        }

        $view_box = preg_split('/\s+/', trim($document->documentElement->getAttribute('viewBox')));
        $width = (float) ($view_box[2] ?? 0);
        $height = (float) ($view_box[3] ?? 0);
        if ($width <= 0 || $height <= 0) {
            return [];
        }

        $sizes = [];
        foreach ($document->getElementsByTagName('image') as $image) {
            $sizes[$image->getAttribute('id')] = [(float) $image->getAttribute('width'), (float) $image->getAttribute('height')];
        }

        $boxes = [];
        foreach ($document->getElementsByTagName('use') as $use) {
            $target = ltrim($use->getAttributeNS(self::XLINK, 'href') ?: $use->getAttribute('xlink:href'), '#');
            $box = isset($sizes[$target]) && ! $this->is_inside_definitions($use) ? $this->placed_box($use, $sizes[$target]) : null;
            $box = $box === null ? null : $this->clipped($document, $use, $box);
            if ($box !== null) {
                $boxes[] = $box;
            }
        }

        $figures = [];
        foreach ($this->merge($boxes) as [$left, $top, $right, $bottom]) {
            $box_width = $right - $left;
            $box_height = $bottom - $top;

            if ($box_width < self::MIN_WIDTH || $box_height < self::MIN_HEIGHT || $box_width * $box_height < self::MIN_AREA_RATIO * $width * $height) {
                continue;
            }

            if ($box_width / $width > self::PAGE_BACKGROUND_RATIO && $box_height / $height > self::PAGE_BACKGROUND_RATIO) {
                continue;
            }

            $figures[] = [
                'box' => [round($left / $width, 4), round($top / $height, 4), round($right / $width, 4), round($bottom / $height, 4)],
                'width' => $width,
                'height' => $height,
            ];
        }

        usort($figures, static fn (array $a, array $b): int => [$a['box'][1], $a['box'][0]] <=> [$b['box'][1], $b['box'][0]]);

        return $figures;
    }

    private function is_inside_definitions(DOMElement $element): bool
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if (in_array($node->tagName, ['defs', 'clipPath', 'symbol', 'mask'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{0: float, 1: float}  $size  이미지의 원래 가로세로
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function placed_box(DOMElement $use, array $size): ?array
    {
        $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if (preg_match('/matrix\(([^)]*)\)/', $use->getAttribute('transform'), $matches) === 1) {
            $matrix = array_map('floatval', array_pad(explode(',', $matches[1]), 6, '0'));
        }

        [$a, $b, $c, $d, $e, $f] = $matrix;
        if ($b !== 0.0 || $c !== 0.0) {
            return null;
        }

        $xs = [$e, $e + $size[0] * $a];
        $ys = [$f, $f + $size[1] * $d];

        return [min($xs), min($ys), max($xs), max($ys)];
    }

    /**
     * 이미지가 클립에 잘려 있으면 화면에 보이는 부분만 남긴다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private function clipped(DOMDocument $document, DOMElement $use, array $box): ?array
    {
        for ($node = $use; $node instanceof DOMElement; $node = $node->parentNode) {
            if (preg_match('/url\(#([^)]+)\)/', $node->getAttribute('clip-path'), $matches) !== 1) {
                continue;
            }

            foreach ($document->getElementsByTagName('clipPath') as $clip_path) {
                if ($clip_path->getAttribute('id') !== $matches[1]) {
                    continue;
                }

                $shape = $clip_path->getElementsByTagName('path')->item(0);
                preg_match_all('/(-?\d+(?:\.\d+)?(?:e-?\d+)?)\s+(-?\d+(?:\.\d+)?(?:e-?\d+)?)/', $shape?->getAttribute('d') ?? '', $points, PREG_SET_ORDER);
                if ($points === []) {
                    continue;
                }

                $xs = array_map(static fn (array $point): float => (float) $point[1], $points);
                $ys = array_map(static fn (array $point): float => (float) $point[2], $points);
                $box = [max($box[0], min($xs)), max($box[1], min($ys)), min($box[2], max($xs)), min($box[3], max($ys))];

                if ($box[0] >= $box[2] || $box[1] >= $box[3]) {
                    return null;
                }
            }
        }

        return $box;
    }

    /**
     * 맞닿거나 겹친 사각형을 하나로 합친다.
     *
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $boxes
     * @return array<int, array{0: float, 1: float, 2: float, 3: float}>
     */
    private function merge(array $boxes): array
    {
        do {
            $merged = false;
            $result = [];

            foreach ($boxes as $box) {
                foreach ($result as $index => $other) {
                    if ($box[0] <= $other[2] + self::MERGE_GAP && $other[0] <= $box[2] + self::MERGE_GAP
                        && $box[1] <= $other[3] + self::MERGE_GAP && $other[1] <= $box[3] + self::MERGE_GAP) {
                        $result[$index] = [min($box[0], $other[0]), min($box[1], $other[1]), max($box[2], $other[2]), max($box[3], $other[3])];
                        $merged = true;

                        continue 2;
                    }
                }

                $result[] = $box;
            }

            $boxes = $result;
        } while ($merged);

        return $boxes;
    }
}
