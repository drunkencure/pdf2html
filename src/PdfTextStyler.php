<?php

namespace Drunkencure\Pdf2Html;

/**
 * 글 조각의 run에 밑줄, 배경색, 기울임을 입히고, 서식 태그를 정리한다.
 * 밑줄과 배경색은 조각의 일부에만 걸칠 수 있어 글리프 위치로 글자를 나눈다.
 */
class PdfTextStyler
{
    /**
     * @param  array<int, array<string, mixed>>  $fragments  한 쪽의 글 조각
     * @param  array{aspect: float, glyphs: array<int, mixed>, underlines: array<int, mixed>, highlights: array<int, mixed>}  $decorations
     * @param  array<int, array{box: array<int, float>}>  $tables  표 선과 칸 음영을 밑줄, 배경색으로 보지 않기 위한 표 영역
     * @return array<int, array<string, mixed>>
     */
    public function apply(array $fragments, array $decorations, array $tables, int $width, int $height): array
    {
        // 재단 여백이 있는 PDF는 두 도구의 쪽 크기가 달라 위치를 맞출 수 없다.
        if ($height === 0 || abs($width / $height - $decorations['aspect']) > 0.005) {
            return $fragments;
        }

        $glyphs = array_map(static fn (array $glyph): array => [$glyph[0] * $width, $glyph[1] * $height, $glyph[2]], $decorations['glyphs']);
        $in_table = static function (float $x, float $y) use ($tables): bool {
            foreach ($tables as $table) {
                [$left, $top, $right, $bottom] = $table['box'];
                if ($x >= $left - 0.005 && $x <= $right + 0.005 && $y >= $top - 0.005 && $y <= $bottom + 0.005) {
                    return true;
                }
            }

            return false;
        };
        $underlines = array_filter($decorations['underlines'], static fn (array $line): bool => ! $in_table(($line[0] + $line[1]) / 2, $line[2]));
        $highlights = array_filter($decorations['highlights'], static fn (array $box): bool => ! $in_table(($box[0] + $box[2]) / 2, ($box[1] + $box[3]) / 2));

        $styled = [];
        foreach ($fragments as $fragment) {
            $top = $fragment['top'];
            $size = $fragment['height'];

            // 같은 높이의 글이 차지한 범위를 벗어나는 선과 칠은 구분선이나 바탕 장식이다.
            $row = array_filter($fragments, static fn (array $other): bool => abs($other['top'] - $top) < $size * 0.6);
            $row_left = min(array_column($row, 'left'));
            $row_right = max(array_column($row, 'right'));
            $fits = static fn (float $left, float $right): bool => $left >= $row_left - $size && $right <= $row_right + $size
                && $left < $fragment['right'] && $right > $fragment['left'];

            $under = [];
            foreach ($underlines as [$left, $right, $y]) {
                if ($y * $height >= $top + $size * 0.7 && $y * $height <= $top + $size * 1.15 && $fits($left * $width, $right * $width)) {
                    $under[] = [$left * $width, $right * $width];
                }
            }

            $backs = [];
            foreach ($highlights as [$left, $box_top, $right, $bottom, $color]) {
                $middle = $top + $size * 0.5;
                if ($box_top * $height <= $middle && $bottom * $height >= $middle && ($bottom - $box_top) * $height <= $size * 1.8
                    && $fits($left * $width, $right * $width)) {
                    $backs[] = [$left * $width, $right * $width, $color];
                }
            }

            $own = array_values(array_filter($glyphs, static fn (array $glyph): bool => $glyph[0] >= $fragment['left'] - 2
                && $glyph[0] < $fragment['right'] - 1 && $glyph[1] >= $top + $size * 0.5 && $glyph[1] <= $top + $size * 1.05));
            $slanted = count(array_filter($own, static fn (array $glyph): bool => $glyph[2] === true));
            $upright = count(array_filter($own, static fn (array $glyph): bool => $glyph[2] === false));
            $italic = $slanted >= 2 && $slanted > $upright * 3;

            if ($under !== [] || $backs !== [] || $italic) {
                $fragment['runs'] = $this->split_runs($fragment, $own, $under, $backs, $italic);
            }
            $styled[] = $fragment;
        }

        return $styled;
    }

    /**
     * 끊긴 같은 서식 태그를 합친다. 바깥 태그부터 합쳐야 안쪽 태그가 맞닿는다.
     */
    public static function merge_tags(string $html): string
    {
        $html = preg_replace('#</strong>( ?)<strong>#u', '$1', $html) ?? $html;
        do {
            $html = preg_replace('#(<span style="([^"]*)">(?:(?!</?span).)*)</span>( ?)<span style="\2">#us', '$1$3', $html, -1, $count) ?? $html;
        } while ($count > 0);
        $html = preg_replace('#</u>( ?)<u>#u', '$1', $html) ?? $html;

        return preg_replace('#</em>( ?)<em>#u', '$1', $html) ?? $html;
    }

    /**
     * @param  array<string, mixed>  $fragment
     * @param  array<int, array{0: float, 1: float, 2: bool|null}>  $glyphs
     * @param  array<int, array{0: float, 1: float}>  $under
     * @param  array<int, array{0: float, 1: float, 2: string}>  $backs
     * @return array<int, array<string, mixed>>
     */
    private function split_runs(array $fragment, array $glyphs, array $under, array $backs, bool $italic): array
    {
        $centers = $this->character_centers($fragment, array_column($glyphs, 0));
        $runs = [];
        $position = 0;
        foreach ($fragment['runs'] as $run) {
            $last = null;
            foreach (mb_str_split($run['text']) as $character) {
                $x = $centers[$position++] ?? $fragment['right'];
                $underline = array_filter($under, static fn (array $range): bool => $x >= $range[0] && $x <= $range[1]) !== [];
                $background = null;
                foreach ($backs as [$left, $right, $color]) {
                    $background = $x >= $left && $x <= $right ? $color : $background;
                }

                $piece = [...$run, 'text' => $character, 'italic' => $italic || ($run['italic'] ?? false), 'underline' => $underline, 'background' => $background];
                if ($last !== null && $runs[$last]['underline'] === $underline && $runs[$last]['background'] === $background) {
                    $runs[$last]['text'] .= $character;

                    continue;
                }
                $runs[] = $piece;
                $last = array_key_last($runs);
            }
        }

        return $runs;
    }

    /**
     * 글자마다 가운데 x 좌표를 구한다. 글리프 수가 글자 수(공백 포함 또는 제외)와 맞으면 글리프 위치를 쓰고,
     * 맞지 않으면 한글·한자는 넓게, 나머지는 좁게 잡아 조각 폭을 나눈다.
     *
     * @param  array<string, mixed>  $fragment
     * @param  array<int, float>  $xs
     * @return array<int, float>
     */
    private function character_centers(array $fragment, array $xs): array
    {
        sort($xs);
        $characters = mb_str_split($fragment['text']);
        $spaces = count(array_filter($characters, static fn (string $c): bool => preg_match('/^\s$/u', $c) === 1));
        $with_spaces = count($xs) === count($characters);

        if ($xs !== [] && ($with_spaces || count($xs) === count($characters) - $spaces)) {
            $centers = [];
            $glyph = 0;
            foreach ($characters as $character) {
                if (! $with_spaces && preg_match('/^\s$/u', $character) === 1) {
                    $centers[] = $xs[$glyph] ?? $fragment['right'];

                    continue;
                }
                $centers[] = ($xs[$glyph] + ($xs[$glyph + 1] ?? $fragment['right'])) / 2;
                $glyph++;
            }

            return $centers;
        }

        $weights = array_map(static fn (string $c): float => preg_match('/^\s$/u', $c) === 1 ? 0.35 : (mb_strwidth($c) > 1 ? 1.0 : 0.55), $characters);
        $unit = ($fragment['right'] - $fragment['left']) / max(0.01, array_sum($weights));
        $centers = [];
        $x = (float) $fragment['left'];
        foreach ($weights as $weight) {
            $centers[] = $x + $weight * $unit / 2;
            $x += $weight * $unit;
        }

        return $centers;
    }
}
