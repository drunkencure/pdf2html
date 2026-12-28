<?php

use Drunkencure\Pdf2Html\PdfTableExtractor;

/** 셀마다 변을 따로 그린 격자 SVG. 세로 1000, 가로 500 */
function table_svg(string $body): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 1000">'.$body.'</svg>';
}

function table_line(float $x1, float $y1, float $x2, float $y2, string $width = '0.5'): string
{
    return "<path fill=\"none\" stroke=\"black\" stroke-width=\"{$width}\" d=\"M {$x1} {$y1} L {$x2} {$y2}\"/>";
}

/**
 * 칸마다 네 변을 따로 그린 격자. 합친 칸은 하나의 사각형으로 그린다.
 *
 * @param  array<int, float>  $xs
 * @param  array<int, float>  $ys
 * @param  array<string, array{0: int, 1: int}>  $merged  "행,열" => [rowspan, colspan]
 * @param  bool  $inner_verticals  false이면 안쪽 세로선은 그리지 않아, 가로선이 칸 경계에서 끊기기만 한다
 */
function table_grid(array $xs, array $ys, array $merged = [], bool $inner_verticals = true): string
{
    $svg = '';
    $covered = [];
    $last_col = count($xs) - 2;

    foreach (array_slice($ys, 0, -1) as $row => $top) {
        foreach (array_slice($xs, 0, -1) as $col => $left) {
            if (isset($covered["{$row},{$col}"])) {
                continue;
            }
            [$rowspan, $colspan] = $merged["{$row},{$col}"] ?? [1, 1];
            foreach (range($row, $row + $rowspan - 1) as $r) {
                foreach (range($col, $col + $colspan - 1) as $c) {
                    $covered["{$r},{$c}"] = true;
                }
            }
            $right = $xs[$col + $colspan];
            $bottom = $ys[$row + $rowspan];
            $svg .= table_line($left, $top, $right, $top).table_line($left, $bottom, $right, $bottom);
            if ($inner_verticals || $col === 0) {
                $svg .= table_line($left, $top, $left, $bottom);
            }
            if ($inner_verticals || $col + $colspan - 1 === $last_col) {
                $svg .= table_line($right, $top, $right, $bottom);
            }
        }
    }

    return $svg;
}

test('칸마다 따로 그린 선에서 행과 열을 찾는다', function () {
    $tables = (new PdfTableExtractor)->extract(table_svg(table_grid([50, 200, 350, 450], [100, 130, 160, 190])));

    expect($tables)->toHaveCount(1)
        ->and($tables[0]['box'])->toBe([0.1, 0.1, 0.9, 0.19])
        ->and($tables[0]['cells'])->toHaveCount(9)
        ->and($tables[0]['cells'][0])->toBe(['row' => 0, 'col' => 0, 'rowspan' => 1, 'colspan' => 1, 'box' => [0.1, 0.1, 0.4, 0.13]]);
});

test('사이의 선이 없으면 칸을 합친다', function () {
    // 첫 행은 두 칸이 하나로 합쳐져 있고, 1열의 둘째·셋째 행도 하나로 합쳐져 있다.
    $svg = table_svg(table_grid([50, 200, 350], [100, 130, 160, 190], ['0,0' => [1, 2], '1,0' => [2, 1]]));
    $cells = (new PdfTableExtractor)->extract($svg)[0]['cells'];

    expect(array_values(array_filter($cells, fn ($cell) => $cell['row'] === 0 && $cell['col'] === 0))[0])
        ->toMatchArray(['colspan' => 2, 'rowspan' => 1])
        ->and(array_values(array_filter($cells, fn ($cell) => $cell['row'] === 1 && $cell['col'] === 0))[0])
        ->toMatchArray(['rowspan' => 2, 'colspan' => 1])
        ->and($cells)->toHaveCount(4);
});

test('안쪽 세로선이 없어도 가로선이 끊기는 곳을 열 경계로 본다', function () {
    $tables = (new PdfTableExtractor)->extract(table_svg(table_grid([50, 200, 260, 320, 380], [100, 130, 160, 190], [], false)));

    expect($tables)->toHaveCount(1)
        ->and($tables[0]['cols'])->toBe(4)
        ->and($tables[0]['cells'])->toHaveCount(12);
});

test('색 막대처럼 굵은 선은 표선이 아니다', function () {
    $svg = table_svg(table_grid([50, 200, 350], [100, 130, 160]).table_line(50, 300, 350, 300, '21').table_line(50, 340, 350, 340, '21'));

    expect((new PdfTableExtractor)->extract($svg))->toHaveCount(1);
});

test('격자가 아닌 선은 표로 보지 않는다', function (string $body) {
    expect((new PdfTableExtractor)->extract(table_svg($body)))->toBe([]);
})->with([
    '칸이 하나인 사각형' => [table_grid([50, 450], [100, 400])],
    '열이 하나인 칸막이 박스' => [table_grid([50, 450], [100, 160, 220, 280, 340])],
    '가로선만 있는 그래프 눈금' => [table_line(50, 100, 450, 100).table_line(50, 200, 450, 200).table_line(50, 300, 450, 300).table_line(50, 400, 450, 400)],
    '아주 작은 격자' => [table_grid([50, 60, 70], [100, 105, 110])],
    '글꼴 정의 안의 선' => ['<defs>'.table_grid([50, 200, 350], [100, 130, 160]).'</defs>'],
]);

test('떨어져 있는 두 표는 따로 반환한다', function () {
    $svg = table_svg(table_grid([50, 200, 350], [100, 130, 160]).table_grid([50, 200, 350], [500, 530, 560]));

    expect((new PdfTableExtractor)->extract($svg))->toHaveCount(2);
});

test('해석할 수 없는 SVG는 빈 목록을 반환한다', function () {
    expect((new PdfTableExtractor)->extract(''))->toBe([]);
});
