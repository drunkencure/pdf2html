<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;

/**
 * `pdftocairo -svg` 결과에서 도형으로 그린 그래프(막대, 꺾은선, 원 그래프)의 영역을 찾는다.
 * 그래프는 이미지 파일이 아니라 선과 면의 모음이므로, 맞닿은 도형을 묶어 그래프다운 특징이 있을 때만 영역으로 본다.
 * 표의 격자나 박스 테두리는 가로세로 직선뿐이라 특징이 없어 걸러진다.
 */
class PdfVectorFigureExtractor
{
    private const XLINK = 'http://www.w3.org/1999/xlink';

    private const NUMBER = '-?\d+(?:\.\d+)?(?:e-?\d+)?';

    /** 이 간격 이내로 맞닿은 도형은 한 그래프로 묶는다 */
    private const MERGE_GAP = 24.0;

    /** 영역에서 이 거리 이내에 시작하는 짧은 글자 덩어리(눈금, 범례 이름)를 영역에 넣는다 */
    private const LABEL_MARGIN = 30.0;

    /** 글자 덩어리를 넣으며 도형 영역에서 이 이상은 넓히지 않는다 */
    private const LABEL_REACH = 50.0;

    private const LABEL_PASSES = 2;

    /** 이 개수보다 긴 글자 덩어리는 본문 줄로 보고 영역에 넣지 않는다 */
    private const MAX_LABEL_GLYPHS = 12;

    /** 같은 줄에서 글리프 사이가 이보다 벌어지면 다른 글자 덩어리로 본다 */
    private const RUN_GAP = 13.5;

    /** 긴 글자 덩어리와 이 거리 안에 붙은 같은 줄의 덩어리는 문장의 일부로 본다 */
    private const SENTENCE_GAP = 40.0;

    /** 그래프 위에서 문단의 마지막 줄로 볼, 윗줄과의 세로 거리 상한(pt) */
    private const PARAGRAPH_LINE_REACH = 28.0;

    /** 영역 아래에 붙은 긴 행을 눈금 행으로 볼 때, 행 윗면과 영역 아랫면의 최대 간격과 행이 영역 밖으로 내려가는 최대 길이 */
    private const TICK_ROW_GAP = 3.0;

    private const TICK_ROW_REACH = 14.0;

    /** 같은 문장으로 볼 때 허용하는 줄 높이 차이(윗첨자 등) */
    private const SENTENCE_ROW_SHIFT = 5.0;

    /** 돌려 쓴 축 글자를 영역에 넣는 최대 거리(그래프 도형 기준) */
    private const ROTATED_LABEL_REACH = 70.0;

    private const MIN_WIDTH = 60.0;

    private const MIN_HEIGHT = 35.0;

    private const MIN_AREA_RATIO = 0.015;

    /** 가로세로 모두 이 비율을 넘는 도형은 쪽 배경이나 테두리로 본다 */
    private const PAGE_BACKGROUND_RATIO = 0.9;

    /** 가로세로 모두 이보다 작은 도형은 글자 윤곽이나 눈금 표시로 보고 묶는 대상에서 뺀다 */
    private const MIN_SHAPE_SIZE = 14.0;

    /** 그래프로 묶인 도형 모음의 최소 크기. 굵은 제목이나 밑줄 장식을 걸러 낸다 */
    private const MIN_GRAPH_WIDTH = 60.0;

    private const MIN_GRAPH_HEIGHT = 50.0;

    /** 묶인 도형이 가로세로 모두 쪽의 이 비율을 넘으면 그래프가 아니라 쪽 전체의 표시(검토 의견 선 등)로 본다 */
    private const PAGE_SPAN_RATIO = 0.75;

    /** 막대 그래프로 보려면 밑변(또는 왼쪽 끝)이 같은 막대가 이 개수 이상이어야 한다 */
    private const MIN_BARS = 5;

    /** 막대 두께가 이보다 얇으면 표의 괘선으로 본다 */
    private const MIN_BAR_THICKNESS = 2.5;

    /** 비스듬한 선분이 이만큼 이어진 열린 선은 선분이 적어도 꺾은선으로 본다. 표의 테두리는 가로세로 직선뿐이라 해당하지 않는다 */
    /** 한 묶음 안에서 글리프의 세로 위치가 이만큼 달라지면 돌려 쓴 글로 본다 */
    private const ROTATION_STEP_MIN = 0.5;

    /** 위로 읽히는 글자(기준점이 글자의 맨 아래)에서 기준점 아래로 남기는 여백. 크게 잡으면 바로 아래의 캡션을 침범한다 */
    private const ROTATED_DESCENT = 3.0;

    /** 범례 네모를 찾는 범위(그래프 영역에서의 거리)와 네모의 크기, 줄 수, 네모에서 글까지의 최대 거리 */
    private const LEGEND_REACH = 90.0;

    private const LEGEND_SWATCH_MIN = 4.0;

    private const LEGEND_SWATCH_MAX = 14.0;

    /** 범례 막대는 선 그래프의 표식처럼 가로로 납작할 수 있다 */
    private const LEGEND_SWATCH_LONG = 40.0;

    private const LEGEND_MIN_ITEMS = 2;

    private const LEGEND_TEXT_GAP = 16.0;

    /** 눈금 선: 두께, 눈금 길이 상한, 축 선 최소 길이, 최소 눈금 수, 눈금 사이 최소 간격 */
    private const TICK_THIN = 0.5;

    private const TICK_LENGTH_MAX = 4.5;

    /** 표 선 끝에 남는 아주 짧은 끝마디(0.6pt 등)는 눈금이 아니다 */
    private const TICK_LENGTH_MIN = 1.2;

    private const TICK_AXIS_MIN = 40.0;

    private const MIN_TICKS = 4;

    private const TICK_STEP_MIN = 4.0;

    private const MIN_SLANTED_POLYLINE = 4;

    private const MIN_SLANTED_SEGMENTS = 3;

    /** 가로세로로 이 이상 벗어난 두 점짜리 선은 비스듬한 선분으로 본다. 표에는 없고 짧게 끊어 그린 꺾은선에는 많다 */
    private const DIAGONAL_MIN = 1.5;

    private const MIN_DIAGONALS = 8;

    /** 곡선을 가진 큰 도형이 이 개수 이상이면 원이나 곡선 그래프로 본다 */
    private const MIN_CURVED = 3;

    /** 닫히지 않고 한 번에 이어진 선이 선분 이 개수 이상이면 꺾은선으로 본다. 표 격자나 둥근 박스와 구별한다 */
    private const MIN_POLYLINE_SEGMENTS = 8;

    /** 좌표가 이 이내로 같으면 같은 줄로 본다 */
    private const ALIGN_TOLERANCE = 1.5;

    /**
     * 래스터 그림과 겹치는 도형 그래프는 장식 이미지가 얹힌 그래프로 보고 둘을 한 영역으로 합친다. 그래프의 글자가 따로 새지 않게 하기 위해서다.
     *
     * @param  array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}>  $raster
     * @param  array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}>  $vector
     * @return array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}>
     */
    public function combine(array $raster, array $vector): array
    {
        $result = [];
        foreach ($vector as $figure) {
            foreach ($raster as $key => $image) {
                if ($this->intersects($figure['box'], $image['box'])) {
                    $figure['box'] = $this->union([$figure['box'], $image['box']]);
                    unset($raster[$key]);
                }
            }
            $result[] = $figure;
        }

        $result = [...$raster, ...$result];
        usort($result, static fn (array $a, array $b): int => [$a['box'][1], $a['box'][0]] <=> [$b['box'][1], $b['box'][0]]);

        return $result;
    }

    /**
     * @return array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float, vector: bool}> 쪽 비율로 나타낸 [왼쪽, 위, 오른쪽, 아래]와 쪽 크기(pt). vector는 도형으로 그린 그래프라는 표시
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

        $shapes = [];
        $glyphs = [];
        $this->collect($document->documentElement, [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], $width, $height, $shapes, $glyphs);

        $large = array_values(array_filter($shapes, static fn (array $shape): bool => max($shape['bounds'][2] - $shape['bounds'][0], $shape['bounds'][3] - $shape['bounds'][1]) >= self::MIN_SHAPE_SIZE));
        $boxes = [];
        foreach ($this->group($large) as $group) {
            $box = $this->union(array_column($group, 'bounds'));
            $is_whole_page = ($box[2] - $box[0]) > $width * self::PAGE_SPAN_RATIO && ($box[3] - $box[1]) > $height * self::PAGE_SPAN_RATIO;
            if ($is_whole_page || $box[2] - $box[0] < self::MIN_GRAPH_WIDTH || $box[3] - $box[1] < self::MIN_GRAPH_HEIGHT || ! $this->looks_like_graph($group, $shapes)) {
                continue;
            }

            $boxes[] = $box;
        }

        $grown = [];
        foreach ($boxes as $index => $box) {
            $others = array_values(array_filter($boxes, static fn (int $other): bool => $other !== $index, ARRAY_FILTER_USE_KEY));
            $box = $this->with_labels($box, $glyphs, $others);
            $box = $this->with_legend($box, $shapes, $glyphs, $others);
            $grown[] = [max(0.0, $box[0]), max(0.0, $box[1]), min($width, $box[2]), min($height, $box[3])];
        }

        // 좌우로 나란히 놓여 영역이 서로 겹치는 그래프(두 그래프가 캡션 하나를 공유)는 한 그림으로 합친다.
        $merged = true;
        while ($merged) {
            $merged = false;
            foreach ($grown as $i => $first) {
                foreach ($grown as $j => $second) {
                    if ($i < $j && $this->intersects($first, $second)) {
                        $grown[$i] = $this->union([$first, $second]);
                        unset($grown[$j]);
                        $grown = array_values($grown);
                        $merged = true;
                        break 2;
                    }
                }
            }
        }

        $figures = [];
        foreach ($grown as $box) {
            $box_width = $box[2] - $box[0];
            $box_height = $box[3] - $box[1];

            if ($box_width < self::MIN_WIDTH || $box_height < self::MIN_HEIGHT || $box_width * $box_height < self::MIN_AREA_RATIO * $width * $height) {
                continue;
            }

            $figures[] = [
                'box' => [round($box[0] / $width, 4), round($box[1] / $height, 4), round($box[2] / $width, 4), round($box[3] / $height, 4)],
                'width' => $width,
                'height' => $height,
                'vector' => true,
            ];
        }

        usort($figures, static fn (array $a, array $b): int => [$a['box'][1], $a['box'][0]] <=> [$b['box'][1], $b['box'][0]]);

        return $figures;
    }

    /**
     * 화면에 그려진 도형과 글리프를 모은다. 정의(defs) 안의 도형은 쓰이기 전까지 보이지 않으므로 건너뛴다.
     *
     * @param  array<int, float>  $matrix
     * @param  array<int, array<string, mixed>>  $shapes
     * @param  array<int, array{x: float, y: float, rotated: bool, upward: bool}>  $glyphs
     */
    private function collect(DOMElement $element, array $matrix, float $width, float $height, array &$shapes, array &$glyphs): void
    {
        if (in_array($element->tagName, ['defs', 'clipPath', 'symbol', 'mask'], true)) {
            return;
        }

        $matrix = $this->multiply($matrix, $this->transform_of($element->getAttribute('transform')));

        if ($element->tagName === 'path') {
            array_push($shapes, ...$this->shapes($element, $matrix, $width, $height));
        } elseif ($element->tagName === 'use' && str_starts_with(ltrim($element->getAttributeNS(self::XLINK, 'href') ?: $element->getAttribute('xlink:href'), '#'), 'glyph')) {
            $x = (float) $element->getAttribute('x');
            $y = (float) $element->getAttribute('y');
            $glyphs[] = [
                'x' => $matrix[0] * $x + $matrix[2] * $y + $matrix[4],
                'y' => $matrix[1] * $x + $matrix[3] * $y + $matrix[5],
                'rotated' => abs($matrix[1]) > 0.01 || abs($matrix[2]) > 0.01,
                'upward' => false,
            ];
        }

        $own_glyphs = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $before = count($glyphs);
                $this->collect($child, $matrix, $width, $height, $shapes, $glyphs);
                if ($child->tagName === 'use' && count($glyphs) > $before) {
                    $own_glyphs[] = $before;
                }
            }
        }

        $this->mark_baked_rotation($glyphs, $own_glyphs);
    }

    /**
     * 글꼴 자체를 돌려 그린 글자는 변환 행렬이 없다. 한 묶음 안에서 글리프의 세로 위치가 바뀌면 세로·비스듬한 글로 보고 회전 글자로 표시한다.
     *
     * @param  array<int, array{x: float, y: float, rotated: bool, upward: bool}>  $glyphs
     * @param  array<int, int>  $indexes  같은 묶음에 직접 들어 있는 글리프의 번호
     */
    private function mark_baked_rotation(array &$glyphs, array $indexes): void
    {
        for ($i = 1; $i < count($indexes); $i++) {
            $step = $glyphs[$indexes[$i]]['y'] - $glyphs[$indexes[$i - 1]]['y'];
            if (abs($step) > self::ROTATION_STEP_MIN) {
                $glyphs[$indexes[$i]]['rotated'] = true;
                $glyphs[$indexes[$i - 1]]['rotated'] = true;
                $glyphs[$indexes[$i]]['upward'] = $step < 0;
                $glyphs[$indexes[$i - 1]]['upward'] = $step < 0;
            }
        }
    }

    /**
     * 같은 색 막대를 한 경로에 여러 하위 경로로 묶어 그린 경우, 하위 경로가 모두 사각형이면 막대를 하나씩 센다.
     *
     * @param  array<int, float>  $matrix
     * @return array<int, array<string, mixed>>
     */
    private function shapes(DOMElement $path, array $matrix, float $width, float $height): array
    {
        $data = $path->getAttribute('d');
        // 끝에 붙은 점만 있는 이동 명령(M x y)은 도형이 아니므로 뺀다.
        $parts = array_values(array_filter(
            preg_split('/(?=M)/', trim($data), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $part): bool => preg_match_all('/'.self::NUMBER.'/', $part) >= 4
        ));
        if (count($parts) > 1 && $path->getAttribute('fill') !== 'none') {
            $bars = [];
            foreach ($parts as $part) {
                $bar = $this->shape($path, $matrix, $width, $height, $part);
                if ($bar === null || ! $bar['rectangle']) {
                    $bars = [];

                    break;
                }
                $bars[] = $bar;
            }

            if ($bars !== []) {
                return $bars;
            }
        }

        $shape = $this->shape($path, $matrix, $width, $height);

        return $shape === null ? [] : [$shape];
    }

    /**
     * @param  array<int, float>  $matrix
     * @param  string|null  $data  경로 일부만 볼 때의 d 값
     * @return array{bounds: array{0: float, 1: float, 2: float, 3: float}, filled: bool, curved: bool, rectangle: bool, segments: int, continuous: bool, slanted: int, diagonal: bool}|null
     */
    private function shape(DOMElement $path, array $matrix, float $width, float $height, ?string $data = null): ?array
    {
        $data ??= $path->getAttribute('d');
        if (preg_match_all('/'.self::NUMBER.'/', $data, $numbers) < 2) {
            return null;
        }

        $values = array_map('floatval', $numbers[0]);
        $xs = [];
        $ys = [];
        for ($i = 0; $i + 1 < count($values); $i += 2) {
            $xs[] = $matrix[0] * $values[$i] + $matrix[2] * $values[$i + 1] + $matrix[4];
            $ys[] = $matrix[1] * $values[$i] + $matrix[3] * $values[$i + 1] + $matrix[5];
        }

        $bounds = [min($xs), min($ys), max($xs), max($ys)];
        if (($bounds[2] - $bounds[0]) > $width * self::PAGE_BACKGROUND_RATIO && ($bounds[3] - $bounds[1]) > $height * self::PAGE_BACKGROUND_RATIO) {
            return null;
        }

        $fill = $path->hasAttribute('fill') ? $path->getAttribute('fill') : 'black';

        $curved = preg_match('/[CcQqAaSs]/', $data) === 1;
        $is_rectangle = ! $curved && count($xs) <= 5 && count(array_unique(array_map(static fn (float $x): string => (string) round($x, 1), $xs))) === 2 && count(array_unique(array_map(static fn (float $y): string => (string) round($y, 1), $ys))) === 2;

        return [
            'bounds' => $bounds,
            'filled' => ! in_array($fill, ['none', 'transparent'], true) && ! $this->is_white($fill),
            'curved' => $curved,
            'rectangle' => $is_rectangle,
            'segments' => preg_match_all('/[LC]/', $data),
            'continuous' => preg_match_all('/M/i', $data) === 1 && preg_match('/Z/i', $data) !== 1,
            'slanted' => $this->slanted_segments($xs, $ys),
            'diagonal' => ! $curved && count($xs) === 2 && abs($xs[1] - $xs[0]) > self::DIAGONAL_MIN && abs($ys[1] - $ys[0]) > self::DIAGONAL_MIN,
        ];
    }

    /**
     * 이어지는 두 점 사이가 가로세로 모두 벗어난 선분의 수.
     *
     * @param  array<int, float>  $xs
     * @param  array<int, float>  $ys
     */
    private function slanted_segments(array $xs, array $ys): int
    {
        $count = 0;
        for ($i = 1; $i < count($xs); $i++) {
            if (abs($xs[$i] - $xs[$i - 1]) > self::DIAGONAL_MIN && abs($ys[$i] - $ys[$i - 1]) > self::DIAGONAL_MIN) {
                $count++;
            }
        }

        return $count;
    }

    private function is_white(string $color): bool
    {
        if (preg_match('/^rgb\(\s*([\d.]+)%\s*,\s*([\d.]+)%\s*,\s*([\d.]+)%\s*\)$/', $color, $m) === 1) {
            return min((float) $m[1], (float) $m[2], (float) $m[3]) >= 99.0;
        }

        return in_array(strtolower($color), ['#fff', '#ffffff', 'white'], true);
    }

    /**
     * 맞닿은 도형끼리 묶는다.
     *
     * @param  array<int, array<string, mixed>>  $shapes
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function group(array $shapes): array
    {
        $groups = [];
        foreach ($shapes as $shape) {
            $merged = [$shape];
            $bounds = $this->grow($shape['bounds'], self::MERGE_GAP / 2);
            do {
                $changed = false;
                foreach ($groups as $key => $group) {
                    if ($this->intersects($bounds, $group['bounds'])) {
                        $merged = [...$merged, ...$group['shapes']];
                        $bounds = $this->union([$bounds, $group['bounds']]);
                        unset($groups[$key]);
                        $changed = true;
                    }
                }
            } while ($changed);
            $groups[] = ['bounds' => $bounds, 'shapes' => $merged];
        }

        return array_map(static fn (array $group): array => $group['shapes'], array_values($groups));
    }

    /**
     * 긴 축 선에 붙은 짧은 눈금 선이 같은 간격으로 늘어서 있으면 그래프로 본다. 막대를 선으로만 그려 막대 규칙에 걸리지 않는 그래프를 위한 것이며, 표의 칸 선에는 이런 눈금이 없다.
     *
     * @param  array<int, array<string, mixed>>  $group
     * @param  array<int, array<string, mixed>>  $all_shapes  묶음에 들지 못한 작은 도형까지 포함한 전체
     */
    private function has_axis_ticks(array $group, array $all_shapes): bool
    {
        foreach ($group as $axis) {
            [$left, $top, $right, $bottom] = $axis['bounds'];
            $is_vertical = ($right - $left) <= self::TICK_THIN && ($bottom - $top) >= self::TICK_AXIS_MIN;
            $is_horizontal = ($bottom - $top) <= self::TICK_THIN && ($right - $left) >= self::TICK_AXIS_MIN;
            if (! $is_vertical && ! $is_horizontal) {
                continue;
            }

            $positions = [];
            foreach ($all_shapes as $tick) {
                [$t_left, $t_top, $t_right, $t_bottom] = $tick['bounds'];
                if ($is_vertical && ($t_bottom - $t_top) <= self::TICK_THIN && ($t_right - $t_left) >= self::TICK_LENGTH_MIN && ($t_right - $t_left) <= self::TICK_LENGTH_MAX
                    && (abs($t_right - $left) <= 1.5 || abs($t_left - $left) <= 1.5) && $t_top >= $top - 1 && $t_top <= $bottom + 1) {
                    $positions[] = round($t_top, 1);
                } elseif ($is_horizontal && ($t_right - $t_left) <= self::TICK_THIN && ($t_bottom - $t_top) >= self::TICK_LENGTH_MIN && ($t_bottom - $t_top) <= self::TICK_LENGTH_MAX
                    && (abs($t_bottom - $top) <= 1.5 || abs($t_top - $top) <= 1.5) && $t_left >= $left - 1 && $t_left <= $right + 1) {
                    $positions[] = round($t_left, 1);
                }
            }

            $positions = array_values(array_unique($positions));
            sort($positions);
            if (count($positions) < self::MIN_TICKS) {
                continue;
            }

            $steps = [];
            for ($i = 1; $i < count($positions); $i++) {
                $steps[] = $positions[$i] - $positions[$i - 1];
            }
            sort($steps);
            $median = $steps[intdiv(count($steps), 2)];
            $even = count(array_filter($steps, static fn (float $step): bool => abs($step - $median) <= 1.0));
            if ($median >= self::TICK_STEP_MIN && $even >= count($steps) * 0.75) {
                return true;
            }
        }

        return false;
    }

    /**
     * 막대, 곡선, 꺾은선 중 하나가 있어야 그래프로 본다.
     * 표의 음영 칸은 높이가 모두 같고 괘선은 얇아서 막대로 세지지 않는다.
     *
     * @param  array<int, array<string, mixed>>  $group
     */
    private function looks_like_graph(array $group, array $all_shapes = []): bool
    {
        $curved = count(array_filter($group, static fn (array $shape): bool => $shape['curved'] && $shape['filled']));
        $polyline = count(array_filter($group, static fn (array $shape): bool => $shape['continuous'] && ($shape['segments'] >= self::MIN_POLYLINE_SEGMENTS || ($shape['segments'] >= self::MIN_SLANTED_POLYLINE && $shape['slanted'] >= self::MIN_SLANTED_SEGMENTS))));

        $diagonal = count(array_filter($group, static fn (array $shape): bool => $shape['diagonal']));

        return $curved >= self::MIN_CURVED || $polyline >= 1 || $diagonal >= self::MIN_DIAGONALS || $this->has_bars($group) || $this->has_axis_ticks($group, $all_shapes);
    }

    /**
     * 같은 밑변(또는 왼쪽 끝)에서 길이가 서로 다르게 자란 면이 여럿 있는지 본다.
     *
     * @param  array<int, array<string, mixed>>  $group
     */
    private function has_bars(array $group): bool
    {
        $bars = array_values(array_filter($group, static fn (array $shape): bool => $shape['filled'] && $shape['rectangle']
            && min($shape['bounds'][2] - $shape['bounds'][0], $shape['bounds'][3] - $shape['bounds'][1]) >= self::MIN_BAR_THICKNESS));

        foreach ([[3, 1], [0, 2]] as [$edge, $length_axis]) {
            $by_edge = [];
            foreach ($bars as $bar) {
                $by_edge[(int) round($bar['bounds'][$edge] / (self::ALIGN_TOLERANCE * 2))][] = $bar['bounds'][$edge === 3 ? 3 : 2] - $bar['bounds'][$length_axis === 1 ? 1 : 0];
            }

            foreach ($by_edge as $lengths) {
                $distinct = [];
                foreach ($lengths as $length) {
                    $distinct[(int) round($length / (self::ALIGN_TOLERANCE * 2))] = true;
                }

                if (count($lengths) >= self::MIN_BARS && count($distinct) >= 3) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 그래프 가까이 놓인 눈금과 범례 글자가 잘리지 않게 영역을 넓힌다.
     * 짧은 글자 덩어리(눈금, 범례 이름)만 넣어서 본문 줄까지 번지지 않게 하고, 돌려 쓴 축 글자는 더 먼 곳까지 포함한다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  array<int, array{x: float, y: float, rotated: bool, upward: bool}>  $glyphs
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function with_labels(array $box, array $glyphs, array $others = []): array
    {
        $result = $box;
        $runs = $this->text_runs(array_filter($glyphs, static fn (array $glyph): bool => ! $glyph['rotated']));
        $runs = array_filter($runs, fn (array $run): bool => ! $this->ends_caption_line($run, $runs, $box));
        $reach = $this->grow($box, self::LABEL_REACH);
        for ($pass = 0; $pass < self::LABEL_PASSES; $pass++) {
            $near = $this->grow($result, self::LABEL_MARGIN);
            foreach ($runs as $run) {
                $is_paragraph_tail = $run['tail'] && $run['bounds'][3] <= $box[1];
                if (! $run['sentence'] && ! $is_paragraph_tail && $run['count'] <= self::MAX_LABEL_GLYPHS && $this->is_closest($box, $others, ($run['bounds'][0] + $run['bounds'][2]) / 2, ($run['bounds'][1] + $run['bounds'][3]) / 2) && $this->intersects($near, $run['bounds']) && $this->contains($reach, $run['bounds'][0], $run['bounds'][1]) && $this->contains($reach, $run['bounds'][2], $run['bounds'][3])) {
                    $result = $this->union([$result, $run['bounds']]);
                }
            }
        }

        // 영역 바로 아래에 붙고 가로 범위가 영역 안에 드는 긴 글리프 행은 촘촘한 눈금 행('00 '01 …)이다.
        foreach ($runs as $run) {
            if ($run['count'] > self::MAX_LABEL_GLYPHS && $run['bounds'][1] <= $box[3] + self::TICK_ROW_GAP && $run['bounds'][3] > $box[3] && $run['bounds'][3] <= $box[3] + self::TICK_ROW_REACH
                && $run['bounds'][0] >= $box[0] - 10 && $run['bounds'][2] <= $box[2] + 10) {
                $result = $this->union([$result, $run['bounds']]);
            }
        }

        $near = $this->grow($result, self::LABEL_MARGIN);
        $limit = $this->grow($box, self::ROTATED_LABEL_REACH);
        $absorbed = true;
        while ($absorbed) {
            $absorbed = false;
            foreach ($glyphs as $glyph) {
                if ($glyph['rotated'] && $this->is_closest($box, $others, $glyph['x'], $glyph['y']) && $this->contains($near, $glyph['x'], $glyph['y']) && $this->contains($limit, $glyph['x'], $glyph['y'])
                    && ! $this->contains($result, $glyph['x'], $glyph['y'])) {
                    $result = [min($result[0], $glyph['x'] - 8), min($result[1], $glyph['y'] - 8), max($result[2], $glyph['x'] + 8), max($result[3], $glyph['y'] + ($glyph['upward'] ? self::ROTATED_DESCENT : 8))];
                    $near = $this->grow($result, self::LABEL_MARGIN);
                    $absorbed = true;
                }
            }
        }

        return $result;
    }

    /**
     * 그림 아래의 설명 줄 오른쪽 끝에 떨어져 놓인 짧은 글("자료: ○○")인지 본다.
     * 그 줄에 글 덩어리가 둘뿐이고 왼쪽 것이 눈금보다 길면 눈금 줄이 아니라 설명 줄이다.
     *
     * @param  array<string, mixed>  $run
     * @param  array<int, array<string, mixed>>  $runs
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     */
    private function ends_caption_line(array $run, array $runs, array $box): bool
    {
        if ($run['count'] > self::MAX_LABEL_GLYPHS || $run['bounds'][3] <= $box[3]) {
            return false;
        }

        $others = array_values(array_filter($runs, static fn (array $other): bool => $other !== $run && abs($other['bounds'][3] - $run['bounds'][3]) <= self::ALIGN_TOLERANCE
            && $other['bounds'][2] > $box[0] && $other['bounds'][0] < $box[2]));

        return count($others) === 1 && $others[0]['count'] > self::MAX_LABEL_GLYPHS && $others[0]['bounds'][2] < $run['bounds'][0];
    }

    /**
     * 그래프 곁의 범례(작은 색 네모와 그 오른쪽 글)를 영역에 포함한다. 네모는 크기가 작아 그래프 묶음에서 빠지므로 따로 찾는다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  array<int, array<string, mixed>>  $shapes
     * @param  array<int, array{x: float, y: float, rotated: bool, upward: bool}>  $glyphs
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function with_legend(array $box, array $shapes, array $glyphs, array $others = []): array
    {
        $reach = $this->grow($box, self::LEGEND_REACH);
        $swatches = array_values(array_filter($shapes, function (array $shape) use ($reach, $box, $others): bool {
            [$left, $top, $right, $bottom] = $shape['bounds'];
            $short = min($right - $left, $bottom - $top);
            $long = max($right - $left, $bottom - $top);

            return $shape['filled'] && $shape['rectangle'] && $short >= self::LEGEND_SWATCH_MIN && $short <= self::LEGEND_SWATCH_MAX && $long <= self::LEGEND_SWATCH_LONG
                && $this->contains($reach, $left, $top) && $this->contains($reach, $right, $bottom)
                && $this->is_closest($box, $others, ($left + $right) / 2, ($top + $bottom) / 2);
        }));

        $columns = [];
        foreach ($swatches as $swatch) {
            $columns[(int) round($swatch['bounds'][0] / self::ALIGN_TOLERANCE / 2)][] = $swatch;
        }

        $runs = $this->text_runs(array_filter($glyphs, static fn (array $glyph): bool => ! $glyph['rotated']));
        $result = $box;
        foreach ($columns as $column) {
            if (count($column) < self::LEGEND_MIN_ITEMS) {
                continue;
            }

            foreach ($column as $swatch) {
                [$left, $top, $right, $bottom] = $swatch['bounds'];
                $result = $this->union([$result, $swatch['bounds']]);
                foreach ($runs as $run) {
                    $center = ($run['bounds'][1] + $run['bounds'][3]) / 2;
                    if ($center >= $top - 3 && $center <= $bottom + 3 && $run['bounds'][0] >= $right && $run['bounds'][0] - $right <= self::LEGEND_TEXT_GAP) {
                        $result = $this->union([$result, $run['bounds']]);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * 같은 줄에서 이어진 글리프를 글자 덩어리로 묶는다. 단어 사이(작은 틈)는 이어 붙이고 눈금 사이(큰 틈)는 나눈다.
     *
     * @param  array<int, array{x: float, y: float, rotated: bool, upward: bool}>  $glyphs
     * @return array<int, array{bounds: array{0: float, 1: float, 2: float, 3: float}, count: int, sentence: bool}>
     */
    private function text_runs(array $glyphs): array
    {
        $lines = [];
        foreach ($glyphs as $glyph) {
            $lines[(int) round($glyph['y'])][] = $glyph['x'];
        }

        $runs = [];
        foreach ($lines as $y => $xs) {
            sort($xs);
            $start = $xs[0];
            $last = $xs[0];
            $count = 1;
            foreach (array_slice($xs, 1) as $x) {
                if ($x - $last > self::RUN_GAP) {
                    $runs[] = ['bounds' => [$start, $y - 8.0, $last + 10.0, $y + 2.0], 'count' => $count, 'sentence' => false, 'tail' => false];
                    $start = $x;
                    $count = 0;
                }
                $last = $x;
                $count++;
            }
            $runs[] = ['bounds' => [$start, $y - 8.0, $last + 10.0, $y + 2.0], 'count' => $count, 'sentence' => false, 'tail' => false];
        }

        // 긴 글자 덩어리 바로 옆(윗첨자처럼 세로로 조금 어긋난 줄 포함)에 붙은 짧은 덩어리는 눈금이 아니라 문장의 일부(예: 캡션의 "그림 3.", 윗첨자 "2")이다.
        $long = array_filter($runs, static fn (array $run): bool => $run['count'] > self::MAX_LABEL_GLYPHS);
        foreach ($runs as $index => $run) {
            if ($run['count'] > self::MAX_LABEL_GLYPHS) {
                continue;
            }

            foreach ($long as $other) {
                $gap = max($other['bounds'][0] - $run['bounds'][2], $run['bounds'][0] - $other['bounds'][2]);
                if ($gap <= self::SENTENCE_GAP && abs($other['bounds'][3] - $run['bounds'][3]) <= self::SENTENCE_ROW_SHIFT) {
                    $runs[$index]['sentence'] = true;
                    break;
                }

                // 바로 윗줄의 긴 글자 덩어리와 왼쪽이 맞는 짧은 덩어리는 문단의 마지막 줄이다.
                $drop = $run['bounds'][3] - $other['bounds'][3];
                if ($drop > 0 && $drop <= self::PARAGRAPH_LINE_REACH && abs($other['bounds'][0] - $run['bounds'][0]) <= 3.0) {
                    $runs[$index]['tail'] = true;
                }
            }
        }

        return $runs;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     */
    private function contains(array $box, float $x, float $y): bool
    {
        return $x >= $box[0] && $x <= $box[2] && $y >= $box[1] && $y <= $box[3];
    }

    /**
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $boxes
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function union(array $boxes): array
    {
        return [
            min(array_column($boxes, 0)),
            min(array_column($boxes, 1)),
            max(array_column($boxes, 2)),
            max(array_column($boxes, 3)),
        ];
    }

    /**
     * 점이 이 영역에서 다른 그래프 영역들보다 가깝거나 같은 거리인지 본다. 이웃한 그래프의 눈금 글자를 서로 가로채지 않게 한다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $others
     */
    private function is_closest(array $box, array $others, float $x, float $y): bool
    {
        $distance = fn (array $target): float => hypot(max($target[0] - $x, 0.0, $x - $target[2]), max($target[1] - $y, 0.0, $y - $target[3]));
        $own = $distance($box);
        foreach ($others as $other) {
            if ($distance($other) < $own) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function grow(array $box, float $by): array
    {
        return [$box[0] - $by, $box[1] - $by, $box[2] + $by, $box[3] + $by];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $a
     * @param  array{0: float, 1: float, 2: float, 3: float}  $b
     */
    private function intersects(array $a, array $b): bool
    {
        return $a[0] <= $b[2] && $b[0] <= $a[2] && $a[1] <= $b[3] && $b[1] <= $a[3];
    }

    /**
     * @return array<int, float>
     */
    private function transform_of(string $transform): array
    {
        $matrix = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
        if ($transform === '' || preg_match_all('/(matrix|translate|scale)\(([^)]*)\)/', $transform, $parts, PREG_SET_ORDER) < 1) {
            return $matrix;
        }

        foreach ($parts as [, $name, $arguments]) {
            $values = array_map('floatval', preg_split('/[\s,]+/', trim($arguments)) ?: []);
            $next = match ($name) {
                'matrix' => array_pad($values, 6, 0.0),
                'translate' => [1.0, 0.0, 0.0, 1.0, $values[0] ?? 0.0, $values[1] ?? 0.0],
                default => [$values[0] ?? 1.0, 0.0, 0.0, $values[1] ?? ($values[0] ?? 1.0), 0.0, 0.0],
            };
            $matrix = $this->multiply($matrix, $next);
        }

        return $matrix;
    }

    /**
     * @param  array<int, float>  $parent
     * @param  array<int, float>  $child
     * @return array<int, float>
     */
    private function multiply(array $parent, array $child): array
    {
        return [
            $parent[0] * $child[0] + $parent[2] * $child[1],
            $parent[1] * $child[0] + $parent[3] * $child[1],
            $parent[0] * $child[2] + $parent[2] * $child[3],
            $parent[1] * $child[2] + $parent[3] * $child[3],
            $parent[0] * $child[4] + $parent[2] * $child[5] + $parent[4],
            $parent[1] * $child[4] + $parent[3] * $child[5] + $parent[5],
        ];
    }
}
