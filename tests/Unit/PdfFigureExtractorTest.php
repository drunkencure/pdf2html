<?php

use Drunkencure\Pdf2Html\PdfFigureExtractor;

/** 이미지를 정의(defs)하고 배치(use)하는 cairo식 SVG. 쪽 크기는 500x1000이다. */
function figure_svg(string $defs, string $body): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 500 1000"><defs>'.$defs.'</defs>'.$body.'</svg>';
}

function figure_image(string $id, int $width, int $height): string
{
    return "<image id=\"{$id}\" x=\"0\" y=\"0\" width=\"{$width}\" height=\"{$height}\" xlink:href=\"data:image/png;base64,AAAA\"/>";
}

function figure_use(string $id, float $scale, float $left, float $top): string
{
    return "<use xlink:href=\"#{$id}\" transform=\"matrix({$scale}, 0, 0, {$scale}, {$left}, {$top})\"/>";
}

test('배치된 이미지의 영역을 페이지 비율로 반환한다', function () {
    // 800x400 이미지를 0.25배로 놓으면 200x100이다. 왼쪽 50, 위 100.
    $svg = figure_svg(figure_image('source-1', 800, 400), figure_use('source-1', 0.25, 50, 100));

    expect((new PdfFigureExtractor)->extract($svg))->toBe([
        ['box' => [0.1, 0.1, 0.5, 0.2], 'width' => 500.0, 'height' => 1000.0],
    ]);
});

test('정의만 하고 배치하지 않은 이미지는 무시한다', function () {
    expect((new PdfFigureExtractor)->extract(figure_svg(figure_image('source-1', 800, 400), '')))->toBe([]);
});

test('맞닿은 이미지는 하나의 영역으로 합친다', function () {
    $svg = figure_svg(
        figure_image('source-1', 400, 400).figure_image('source-2', 400, 400),
        figure_use('source-1', 0.5, 50, 100).figure_use('source-2', 0.5, 255, 100)
    );

    $figures = (new PdfFigureExtractor)->extract($svg);

    expect($figures)->toHaveCount(1)->and($figures[0]['box'])->toBe([0.1, 0.1, 0.91, 0.3]);
});

test('떨어져 있는 이미지는 따로 반환한다', function () {
    $svg = figure_svg(
        figure_image('source-1', 400, 400).figure_image('source-2', 400, 400),
        figure_use('source-1', 0.5, 50, 100).figure_use('source-2', 0.5, 50, 500)
    );

    expect((new PdfFigureExtractor)->extract($svg))->toHaveCount(2);
});

test('아주 작은 이미지와 쪽 전체를 덮는 배경 이미지는 그림으로 보지 않는다', function (string $defs, string $use) {
    expect((new PdfFigureExtractor)->extract(figure_svg($defs, $use)))->toBe([]);
})->with([
    '작은 장식' => [figure_image('source-1', 100, 60), figure_use('source-1', 0.5, 50, 100)],
    '쪽 전체 배경' => [figure_image('source-1', 1000, 2000), figure_use('source-1', 0.5, 0, 0)],
]);

test('해석할 수 없는 SVG는 빈 목록을 반환한다', function () {
    expect((new PdfFigureExtractor)->extract(''))->toBe([]);
});

test('클립에 잘려 일부만 보이는 이미지는 보이는 부분만 영역으로 본다', function () {
    // 800x400 이미지를 0.5배로 놓아 400x200이지만, 클립이 가로 100~300, 세로 100~250만 보이게 한다.
    $clip = '<clipPath id="clip-0"><path d="M 100 100 L 300 100 L 300 250 L 100 250 Z"/></clipPath>';
    $svg = figure_svg(figure_image('source-1', 800, 400).$clip, '<g clip-path="url(#clip-0)">'.figure_use('source-1', 0.5, 50, 100).'</g>');

    expect((new PdfFigureExtractor)->extract($svg)[0]['box'])->toBe([0.2, 0.1, 0.6, 0.25]);
});

test('클립이 이미지와 겹치지 않으면 그림으로 보지 않는다', function () {
    $clip = '<clipPath id="clip-0"><path d="M 400 700 L 450 700 L 450 750 L 400 750 Z"/></clipPath>';
    $svg = figure_svg(figure_image('source-1', 800, 400).$clip, '<g clip-path="url(#clip-0)">'.figure_use('source-1', 0.5, 50, 100).'</g>');

    expect((new PdfFigureExtractor)->extract($svg))->toBe([]);
});
