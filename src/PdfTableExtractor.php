<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;

/**
 * `pdftocairo -svg` 결과에서 선으로 그려진 표의 칸 구조를 찾는다.
 * 칸마다 변을 따로 그린 표가 많아서, 선이 이어진 덩어리를 표 하나로 보고
 * 사이에 선이 없는 칸은 합쳐진 칸(rowspan, colspan)으로 본다.
 */
class PdfTableExtractor
{
    /** 이보다 굵은 선은 표선이 아니라 색 막대다 */
    private const MAX_LINE_WIDTH = 4.0;

    private const TOLERANCE = 1.5;

    private const MIN_LINE_LENGTH = 3.0;

    /** 선이 칸의 변을 이 비율 이상 덮어야 칸 사이에 선이 있는 것이다 */
    private const COVERAGE = 0.7;

    private const MIN_WIDTH_RATIO = 0.1;

    private const MIN_HEIGHT_RATIO = 0.02;

    /** 선이 지나치게 많은 페이지(그래프 눈금 등)는 건너뛴다 */
    private const MAX_SEGMENTS = 3000;

    private const NUMBER = '-?\d+(?:\.\d+)?(?:e-?\d+)?';

    /**
     * @return array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, rows: int, cols: int, cells: array<int, array{row: int, col: int, rowspan: int, colspan: int, box: array{0: float, 1: float, 2: float, 3: float}}>}>
     */
    public function extract(string $svg): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $svg !== '' && $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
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

        [$horizontal, $vertical] = $this->collect_segments($document);
        if (count($horizontal) + count($vertical) > self::MAX_SEGMENTS) {
            return [];
        }

        $tables = [];
        foreach ($this->connected_components($horizontal, $vertical) as [$component_horizontal, $component_vertical]) {
            $table = $this->build_table($component_horizontal, $component_vertical, $width, $height);
            if ($table !== null) {
                $tables[] = $table;
            }
        }

        usort($tables, static fn (array $a, array $b): int => [$a['box'][1], $a['box'][0]] <=> [$b['box'][1], $b['box'][0]]);

        return $tables;
    }

    /**
     * @return array{0: array<int, array{0: float, 1: float, 2: float}>, 1: array<int, array{0: float, 1: float, 2: float}>} 가로선 [x1, x2, y], 세로선 [y1, y2, x]
     */
    private function collect_segments(DOMDocument $document): array
    {
        $horizontal = [];
        $vertical = [];

        foreach ($document->getElementsByTagName('path') as $path) {
            if (! $this->is_outside_definitions($path)) {
                continue;
            }

            $matrix = $this->matrix($path);
            if ($matrix === null) {
                continue;
            }

            $stroke = $path->getAttribute('stroke');
            $is_stroked = ! in_array($stroke, ['', 'none'], true);
            if ($is_stroked && (float) ($path->getAttribute('stroke-width') ?: 1) > self::MAX_LINE_WIDTH) {
                continue;
            }

            $polylines = $this->polylines($path->getAttribute('d'), $matrix);

            if ($is_stroked) {
                foreach ($polylines as $points) {
                    foreach (array_keys($points) as $index) {
                        if (isset($points[$index + 1])) {
                            $this->add_segment($points[$index], $points[$index + 1], $horizontal, $vertical);
                        }
                    }
                }
            } elseif (! in_array($path->getAttribute('fill'), ['', 'none'], true)) {
                $this->add_thin_rectangle($polylines, $horizontal, $vertical);
            }
        }

        return [$horizontal, $vertical];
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
     * @return array{0: float, 1: float, 2: float, 3: float}|null [a, d, e, f]. 회전이 있으면 null
     */
    private function matrix(DOMElement $path): ?array
    {
        if (preg_match('/matrix\(([^)]*)\)/', $path->getAttribute('transform'), $matches) !== 1) {
            return [1.0, 1.0, 0.0, 0.0];
        }

        [$a, $b, $c, $d, $e, $f] = array_map('floatval', array_pad(explode(',', $matches[1]), 6, '0'));

        return $b !== 0.0 || $c !== 0.0 ? null : [$a, $d, $e, $f];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $matrix
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    private function polylines(string $d, array $matrix): array
    {
        [$a, $dd, $e, $f] = $matrix;
        $polylines = [];
        $current = [];

        preg_match_all('/([MLZ])([^MLZ]*)/', $d, $commands, PREG_SET_ORDER);
        foreach ($commands as [, $command, $arguments]) {
            if ($command === 'Z') {
                if ($current !== []) {
                    $current[] = $current[0];
                }

                continue;
            }

            preg_match_all('/('.self::NUMBER.')\s+('.self::NUMBER.')/', $arguments, $points, PREG_SET_ORDER);
            foreach ($points as $point) {
                $coordinate = [(float) $point[1] * $a + $e, (float) $point[2] * $dd + $f];
                if ($command === 'M') {
                    if (count($current) > 1) {
                        $polylines[] = $current;
                    }
                    $current = [$coordinate];
                } else {
                    $current[] = $coordinate;
                }
            }
        }

        if (count($current) > 1) {
            $polylines[] = $current;
        }

        return $polylines;
    }

    /**
     * @param  array{0: float, 1: float}  $from
     * @param  array{0: float, 1: float}  $to
     * @param  array<int, array{0: float, 1: float, 2: float}>  $horizontal
     * @param  array<int, array{0: float, 1: float, 2: float}>  $vertical
     */
    private function add_segment(array $from, array $to, array &$horizontal, array &$vertical): void
    {
        if (abs($from[1] - $to[1]) < 0.6 && abs($from[0] - $to[0]) > self::MIN_LINE_LENGTH) {
            $horizontal[] = [min($from[0], $to[0]), max($from[0], $to[0]), ($from[1] + $to[1]) / 2];
        } elseif (abs($from[0] - $to[0]) < 0.6 && abs($from[1] - $to[1]) > self::MIN_LINE_LENGTH) {
            $vertical[] = [min($from[1], $to[1]), max($from[1], $to[1]), ($from[0] + $to[0]) / 2];
        }
    }

    /**
     * 선을 아주 얇은 사각형으로 채워 그린 표도 있다.
     *
     * @param  array<int, array<int, array{0: float, 1: float}>>  $polylines
     * @param  array<int, array{0: float, 1: float, 2: float}>  $horizontal
     * @param  array<int, array{0: float, 1: float, 2: float}>  $vertical
     */
    private function add_thin_rectangle(array $polylines, array &$horizontal, array &$vertical): void
    {
        foreach ($polylines as $points) {
            $xs = array_column($points, 0);
            $ys = array_column($points, 1);
            $width = max($xs) - min($xs);
            $height = max($ys) - min($ys);

            if ($height < 1.6 && $width > self::MIN_LINE_LENGTH) {
                $horizontal[] = [min($xs), max($xs), (min($ys) + max($ys)) / 2];
            } elseif ($width < 1.6 && $height > self::MIN_LINE_LENGTH) {
                $vertical[] = [min($ys), max($ys), (min($xs) + max($xs)) / 2];
            }
        }
    }

    /**
     * 가로선과 세로선이 서로 만나 이어진 덩어리끼리 묶는다.
     *
     * @param  array<int, array{0: float, 1: float, 2: float}>  $horizontal
     * @param  array<int, array{0: float, 1: float, 2: float}>  $vertical
     * @return array<int, array{0: array<int, array{0: float, 1: float, 2: float}>, 1: array<int, array{0: float, 1: float, 2: float}>}>
     */
    private function connected_components(array $horizontal, array $vertical): array
    {
        $count = count($horizontal) + count($vertical);
        $parent = range(0, max(0, $count - 1));
        $find = static function (int $index) use (&$parent): int {
            while ($parent[$index] !== $index) {
                $parent[$index] = $parent[$parent[$index]];
                $index = $parent[$index];
            }

            return $index;
        };

        $offset = count($horizontal);
        // 같은 줄에서 끝과 끝이 맞닿은 선은 하나의 선이다. 칸마다 변을 따로 그리면 이렇게 끊긴다.
        foreach ($horizontal as $a => [$a1, $a2, $ay]) {
            foreach ($horizontal as $b => [$b1, $b2, $by]) {
                if ($b > $a && abs($ay - $by) <= self::TOLERANCE && $b1 <= $a2 + self::TOLERANCE && $a1 <= $b2 + self::TOLERANCE) {
                    $parent[$find($a)] = $find($b);
                }
            }
        }
        foreach ($vertical as $a => [$a1, $a2, $ax]) {
            foreach ($vertical as $b => [$b1, $b2, $bx]) {
                if ($b > $a && abs($ax - $bx) <= self::TOLERANCE && $b1 <= $a2 + self::TOLERANCE && $a1 <= $b2 + self::TOLERANCE) {
                    $parent[$find($offset + $a)] = $find($offset + $b);
                }
            }
        }
        foreach ($horizontal as $h_index => [$x1, $x2, $y]) {
            foreach ($vertical as $v_index => [$y1, $y2, $x]) {
                if ($x >= $x1 - self::TOLERANCE && $x <= $x2 + self::TOLERANCE
                    && $y >= $y1 - self::TOLERANCE && $y <= $y2 + self::TOLERANCE) {
                    $parent[$find($h_index)] = $find($offset + $v_index);
                }
            }
        }

        $components = [];
        foreach ($horizontal as $index => $segment) {
            $components[$find($index)][0][] = $segment;
        }
        foreach ($vertical as $index => $segment) {
            $components[$find($offset + $index)][1][] = $segment;
        }

        return array_map(static fn (array $component): array => [$component[0] ?? [], $component[1] ?? []], array_values($components));
    }

    /**
     * @param  array<int, array{0: float, 1: float, 2: float}>  $horizontal
     * @param  array<int, array{0: float, 1: float, 2: float}>  $vertical
     * @return array{box: array{0: float, 1: float, 2: float, 3: float}, rows: int, cols: int, cells: array<int, array<string, mixed>>}|null
     */
    private function build_table(array $horizontal, array $vertical, float $width, float $height): ?array
    {
        if ($horizontal === [] || $vertical === []) {
            return null;
        }

        // 세로선이 없는 열 사이는 가로선이 끊기는 곳이, 가로선이 없는 행 사이는 세로선이 끊기는 곳이 경계다.
        $ys = $this->cluster([...array_column($horizontal, 2), ...array_column($vertical, 0), ...array_column($vertical, 1)]);
        $xs = $this->cluster([...array_column($vertical, 2), ...array_column($horizontal, 0), ...array_column($horizontal, 1)]);
        $rows = count($ys) - 1;
        $cols = count($xs) - 1;

        // 열이 하나인 칸막이는 표가 아니라 줄로 나뉜 박스다.
        if ($rows < 1 || $cols < 2) {
            return null;
        }

        $table_width = ($xs[$cols] - $xs[0]) / $width;
        $table_height = ($ys[$rows] - $ys[0]) / $height;
        if ($table_width < self::MIN_WIDTH_RATIO || $table_height < self::MIN_HEIGHT_RATIO) {
            return null;
        }

        $horizontal_by_line = $this->group_by_cluster($horizontal, $ys, 2, [0, 1]);
        $vertical_by_line = $this->group_by_cluster($vertical, $xs, 2, [0, 1]);

        $parent = range(0, $rows * $cols - 1);
        $find = static function (int $index) use (&$parent): int {
            while ($parent[$index] !== $index) {
                $parent[$index] = $parent[$parent[$index]];
                $index = $parent[$index];
            }

            return $index;
        };

        for ($row = 0; $row < $rows; $row++) {
            for ($col = 0; $col < $cols - 1; $col++) {
                $has_line = $this->is_covered($vertical_by_line[$col + 1], $ys[$row], $ys[$row + 1]);
                $is_cut = $this->is_cut_at($horizontal_by_line[$row], $xs[$col + 1]) || $this->is_cut_at($horizontal_by_line[$row + 1], $xs[$col + 1]);

                if (! $has_line && ! $is_cut) {
                    $parent[$find($row * $cols + $col)] = $find($row * $cols + $col + 1);
                }
            }
        }
        for ($row = 0; $row < $rows - 1; $row++) {
            for ($col = 0; $col < $cols; $col++) {
                $has_line = $this->is_covered($horizontal_by_line[$row + 1], $xs[$col], $xs[$col + 1]);
                $is_cut = $this->is_cut_at($vertical_by_line[$col], $ys[$row + 1]) || $this->is_cut_at($vertical_by_line[$col + 1], $ys[$row + 1]);

                if (! $has_line && ! $is_cut) {
                    $parent[$find($row * $cols + $col)] = $find(($row + 1) * $cols + $col);
                }
            }
        }

        $sets = [];
        for ($index = 0; $index < $rows * $cols; $index++) {
            $sets[$find($index)][] = $index;
        }

        $cells = [];
        foreach ($sets as $members) {
            foreach ($this->rectangles($members, $cols) as [$row, $col, $rowspan, $colspan]) {
                $cells[] = [
                    'row' => $row,
                    'col' => $col,
                    'rowspan' => $rowspan,
                    'colspan' => $colspan,
                    'box' => [
                        round($xs[$col] / $width, 4),
                        round($ys[$row] / $height, 4),
                        round($xs[$col + $colspan] / $width, 4),
                        round($ys[$row + $rowspan] / $height, 4),
                    ],
                ];
            }
        }

        usort($cells, static fn (array $a, array $b): int => [$a['row'], $a['col']] <=> [$b['row'], $b['col']]);

        return [
            'box' => [round($xs[0] / $width, 4), round($ys[0] / $height, 4), round($xs[$cols] / $width, 4), round($ys[$rows] / $height, 4)],
            'rows' => $rows,
            'cols' => $cols,
            'cells' => $cells,
        ];
    }

    /**
     * 가까운 좌표를 하나의 선으로 묶는다.
     *
     * @param  array<int, float>  $values
     * @return array<int, float>
     */
    private function cluster(array $values): array
    {
        sort($values);

        $clusters = [];
        foreach ($values as $value) {
            $last = array_key_last($clusters);
            if ($last !== null && $value - end($clusters[$last]) <= self::TOLERANCE) {
                $clusters[$last][] = $value;
            } else {
                $clusters[] = [$value];
            }
        }

        return array_map(static fn (array $group): float => array_sum($group) / count($group), $clusters);
    }

    /**
     * @param  array<int, array<int, float>>  $segments
     * @param  array<int, float>  $lines
     * @param  array{0: int, 1: int}  $range  구간 시작·끝의 위치
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    private function group_by_cluster(array $segments, array $lines, int $position_index, array $range): array
    {
        $grouped = array_fill(0, count($lines), []);
        foreach ($segments as $segment) {
            foreach ($lines as $index => $line) {
                if (abs($segment[$position_index] - $line) <= self::TOLERANCE) {
                    $grouped[$index][] = [$segment[$range[0]], $segment[$range[1]]];

                    break;
                }
            }
        }

        return $grouped;
    }

    /**
     * 선이 그 위치에서 끝나고 그 위치를 가로지르는 선이 없으면, 선이 끊겨 칸의 경계가 된 것이다.
     *
     * @param  array<int, array{0: float, 1: float}>  $intervals
     */
    private function is_cut_at(array $intervals, float $position): bool
    {
        $has_end = false;
        foreach ($intervals as [$start, $stop]) {
            if ($start + self::TOLERANCE < $position && $position < $stop - self::TOLERANCE) {
                return false;
            }

            $has_end = $has_end || abs($start - $position) <= self::TOLERANCE || abs($stop - $position) <= self::TOLERANCE;
        }

        return $has_end;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $intervals
     */
    private function is_covered(array $intervals, float $from, float $to): bool
    {
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $covered = 0.0;
        $end = $from;
        foreach ($intervals as [$start, $stop]) {
            $start = max($start, $end, $from);
            $stop = min($stop, $to);
            if ($stop > $start) {
                $covered += $stop - $start;
                $end = $stop;
            }
        }

        return $covered >= ($to - $from) * self::COVERAGE;
    }

    /**
     * 합쳐진 칸이 직사각형이 아니면 낱칸으로 나눈다.
     *
     * @param  array<int, int>  $members
     * @return array<int, array{0: int, 1: int, 2: int, 3: int}>
     */
    private function rectangles(array $members, int $cols): array
    {
        $rows_of = array_map(static fn (int $index): int => intdiv($index, $cols), $members);
        $cols_of = array_map(static fn (int $index): int => $index % $cols, $members);
        $rowspan = max($rows_of) - min($rows_of) + 1;
        $colspan = max($cols_of) - min($cols_of) + 1;

        if ($rowspan * $colspan === count($members)) {
            return [[min($rows_of), min($cols_of), $rowspan, $colspan]];
        }

        return array_map(static fn (int $index): array => [intdiv($index, $cols), $index % $cols, 1, 1], $members);
    }
}
