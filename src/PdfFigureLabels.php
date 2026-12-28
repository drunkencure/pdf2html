<?php

namespace Drunkencure\Pdf2Html;

/**
 * 삽입 그림 위에 글자로 얹은 그래프 이름표("선진국")가 그림 밖으로 걸치면, 그림 영역을 넓혀 이미지에 함께 담는다.
 * 그림 안에 이미 있는 글자와 글꼴·크기가 같고, 본문보다 작고, 그림 높이 안에서 옆에 붙은 글만 이름표로 본다.
 */
class PdfFigureLabels
{
    /** 그림 가장자리와 이름표 사이 빈틈의 상한(글자 높이 배수) */
    private const MAX_GAP = 2;

    /**
     * @param  array<int, array<int, array{box: array{0: float, 1: float, 2: float, 3: float}}>>  $figure_regions  페이지 순번별 그림 영역(쪽 크기 비율)
     * @return array<int, array<int, array{box: array{0: float, 1: float, 2: float, 3: float}}>>
     */
    public function extend(string $xml, array $figure_regions): array
    {
        preg_match_all('#<fontspec\b[^>]*\bid="(\d+)"[^>]*\bsize="(\d+)"[^>]*\bfamily="(?:[^"+]*\+)?([^"]*)"#', $xml, $specs, PREG_SET_ORDER);
        $fonts = [];
        foreach ($specs as [, $id, $size, $family]) {
            $fonts[$id] = ['size' => (int) $size, 'style' => $family.'/'.$size];
        }
        preg_match_all('#<page\b[^>]*>.*?</page>#s', $xml, $pages);

        foreach ($figure_regions as $index => $figures) {
            $page = $pages[0][$index] ?? '';
            if ($figures === [] || preg_match('#<page\b[^>]*\bheight="(\d+)"[^>]*\bwidth="(\d+)"#', $page, $size) !== 1) {
                continue;
            }
            [, $height, $width] = $size;
            $lines = $this->lines($page, $fonts);
            $body_size = $this->body_size($lines);

            foreach ($figures as $key => $figure) {
                [$left, $top, $right, $bottom] = [$figure['box'][0] * $width, $figure['box'][1] * $height, $figure['box'][2] * $width, $figure['box'][3] * $height];
                $is_within_height = static fn (array $line): bool => $top <= $line['top'] + $line['height'] / 2 && $bottom >= $line['top'] + $line['height'] / 2;

                $inner_styles = [];
                foreach ($lines as $line) {
                    if ($is_within_height($line) && $line['left'] >= $left && $line['right'] <= $right) {
                        $inner_styles[$line['style']] = true;
                    }
                }

                $box = $figure['box'];
                $labels = [];
                foreach ($lines as $number => $line) {
                    $gap = max($left - $line['right'], $line['left'] - $right);
                    if (! isset($inner_styles[$line['style']]) || $line['size'] >= $body_size || ! $is_within_height($line)
                        || $gap > $line['height'] * self::MAX_GAP || $line['right'] - $line['left'] > ($right - $left) / 2) {
                        continue;
                    }
                    $labels[$number] = true;
                    if ($line['left'] < $left) {
                        $box[0] = min($box[0], $line['left'] / $width);
                    }
                    if ($line['right'] > $right) {
                        $box[2] = max($box[2], $line['right'] / $width);
                    }
                }
                // 이름표가 아닌 글까지 새로 들어오면 그 글은 본문에서 사라지고 그림에 잘려 남으므로 넓히지 않는다.
                foreach ($lines as $number => $line) {
                    $center = ($line['left'] + $line['right']) / 2;
                    if (! isset($labels[$number]) && $is_within_height($line) && ($center < $left || $center > $right)
                        && $center >= $box[0] * $width && $center <= $box[2] * $width) {
                        $box = $figure['box'];
                        break;
                    }
                }
                $figure_regions[$index][$key]['box'] = $box;
            }
        }

        return $figure_regions;
    }

    /**
     * @param  array<int|string, array{size: int, style: string}>  $fonts
     * @return array<int, array{top: int, left: int, right: int, height: int, size: int, style: string, length: int}>
     */
    private function lines(string $page, array $fonts): array
    {
        preg_match_all('#<text top="(-?\d+)" left="(-?\d+)" width="(\d+)" height="(\d+)" font="(\d+)"[^>]*>(.*?)</text>#s', $page, $texts, PREG_SET_ORDER);
        $lines = [];
        foreach ($texts as [, $top, $left, $width, $height, $font, $html]) {
            $text = preg_replace('/[\s\x{00A0}]+/u', '', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_XML1)) ?? '';
            if ($text !== '' && isset($fonts[$font])) {
                $lines[] = ['top' => (int) $top, 'left' => (int) $left, 'right' => $left + $width, 'height' => (int) $height, 'length' => mb_strlen($text), ...$fonts[$font]];
            }
        }

        return $lines;
    }

    /**
     * 쪽에서 글자가 가장 많이 쓰인 크기.
     *
     * @param  array<int, array{size: int, length: int}>  $lines
     */
    private function body_size(array $lines): int
    {
        $lengths = [];
        foreach ($lines as $line) {
            $lengths[$line['size']] = ($lengths[$line['size']] ?? 0) + $line['length'];
        }

        return $lengths === [] ? 0 : (int) array_search(max($lengths), $lengths, true);
    }
}
