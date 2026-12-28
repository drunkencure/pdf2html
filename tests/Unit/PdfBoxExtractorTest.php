<?php

use Drunkencure\Pdf2Html\PdfBoxExtractor;

function pdf_svg(string $body): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 1000">'.$body.'</svg>';
}

test('테두리가 있는 큰 사각형의 위치를 페이지 비율로 반환한다', function () {
    $svg = pdf_svg('<path fill="none" stroke="rgb(0%,0%,0%)" d="M 50 100 L 450 100 L 450 600 L 50 600 Z M 50 100 " transform="matrix(1, 0, 0, -1, 0, 1000)"/>');

    expect((new PdfBoxExtractor)->extract($svg))->toBe([[0.1, 0.4, 0.9, 0.9]]);
});

test('박스가 아닌 도형은 무시한다', function (string $body) {
    expect((new PdfBoxExtractor)->extract(pdf_svg($body)))->toBe([]);
})->with([
    '각주 구분선' => ['<path stroke="black" d="M 50 100 L 120 100 "/>'],
    '테두리 없는 배경' => ['<path fill="white" d="M 50 100 L 450 100 L 450 600 L 50 600 Z"/>'],
    '작은 사각형' => ['<path stroke="black" d="M 50 100 L 100 100 L 100 120 L 50 120 Z"/>'],
    '페이지 전체 테두리' => ['<path stroke="black" d="M 2 2 L 498 2 L 498 998 L 2 998 Z"/>'],
    '글꼴 정의 안의 경로' => ['<defs><path stroke="black" d="M 50 100 L 450 100 L 450 600 L 50 600 Z"/></defs>'],
]);

test('해석할 수 없는 SVG는 빈 목록을 반환한다', function () {
    expect((new PdfBoxExtractor)->extract(''))->toBe([]);
});

test('화면에 그려진 글리프의 위치를 페이지 비율로 반환한다', function () {
    $svg = pdf_svg('<defs><g><use x="1" y="1"/></g></defs><g><use x="50" y="100"/></g>');

    expect((new PdfBoxExtractor)->glyph_positions($svg))->toBe([[0.1, 0.1]]);
});

test('클립을 적용하면 보이는 조각만 남겨 이어지는 박스를 합친다', function () {
    $box = fn (int $top, int $bottom) => "M 50 {$top} L 450 {$top} L 450 {$bottom} L 50 {$bottom} Z";
    $clip = fn (string $id, int $left, int $top, int $right, int $bottom) => "<clipPath id=\"{$id}\"><path d=\"M {$left} {$top} L {$right} {$top} L {$right} {$bottom} L {$left} {$bottom} Z\"/></clipPath>";
    $svg = pdf_svg('<defs>'.$clip('hidden', 60, 100, 440, 140).$clip('body', 40, 500, 460, 700).$clip('tail', 40, 699, 460, 720).'</defs>'
        .'<g clip-path="url(#hidden)"><path stroke="black" d="'.$box(50, 300).'"/></g>'
        .'<g clip-path="url(#body)"><path stroke="black" d="'.$box(500, 900).'"/></g>'
        .'<g clip-path="url(#tail)"><path stroke="black" d="'.$box(400, 710).'"/></g>');

    expect((new PdfBoxExtractor)->extract($svg, true))->toBe([[0.1, 0.5, 0.9, 0.71]]);
});

test('네 변이 모두 잘려 보이지 않는 사각형은 박스가 아니고, 일부가 보이면 원래 크기로 둔다', function () {
    // 그림에 딸린 큰 테두리가 그림 크기로 잘리면 화면에는 선이 보이지 않는다.
    $clip = '<defs><clipPath id="picture"><path d="M 100 200 L 400 200 L 400 500 L 100 500 Z"/></clipPath></defs>';
    $hidden = '<path stroke="black" d="M 50 100 L 450 100 L 450 600 L 50 600 Z"/>';
    $partial = '<path stroke="black" d="M 100 300 L 450 300 L 450 800 L 100 800 Z"/>';

    expect((new PdfBoxExtractor)->extract(pdf_svg($clip.'<g clip-path="url(#picture)">'.$hidden.'</g>')))->toBe([])
        ->and((new PdfBoxExtractor)->extract(pdf_svg($clip.'<g clip-path="url(#picture)">'.$partial.'</g>')))->toBe([[0.2, 0.3, 0.9, 0.8]]);
});

function pdf_line(int $x1, int $y1, int $x2, int $y2): string
{
    return "<path stroke=\"black\" d=\"M {$x1} {$y1} L {$x2} {$y2} \"/>";
}

test('선 네 개를 따로 그려 만든 박스를 찾는다', function () {
    $svg = pdf_svg(pdf_line(50, 100, 450, 100).pdf_line(50, 100, 50, 600).pdf_line(450, 100, 450, 600).pdf_line(50, 600, 450, 600));

    expect((new PdfBoxExtractor)->extract($svg))->toBe([[0.1, 0.1, 0.9, 0.6]]);
});

test('네 변이 모두 없거나 안에 선이 있으면 박스가 아니다', function (string $extra, bool $has_right) {
    $body = pdf_line(50, 100, 450, 100).pdf_line(50, 100, 50, 600).pdf_line(50, 600, 450, 600).$extra;
    if ($has_right) {
        $body .= pdf_line(450, 100, 450, 600);
    }

    expect((new PdfBoxExtractor)->extract(pdf_svg($body)))->toBe([]);
})->with([
    '오른쪽 변 없음' => ['', false],
    '안쪽 가로선(격자)' => [pdf_line(50, 300, 450, 300), true],
    '안쪽 세로선(격자)' => [pdf_line(250, 100, 250, 600), true],
]);

test('쪽을 덮는 칠보다 먼저 그린 글리프는 가려진 것으로 나눈다', function () {
    $svg = pdf_svg('<g><use x="50" y="100"/></g><path fill="white" d="M 0 0 L 500 0 L 500 1000 L 0 1000 Z"/><g><use x="50" y="200"/></g>');

    expect((new PdfBoxExtractor)->covered_glyphs($svg))->toBe(['aspect' => 0.5, 'covered' => [[0.1, 0.1]], 'visible' => [[0.1, 0.2]]]);
});

test('가려진 글리프가 없으면 아무것도 반환하지 않는다', function (string $body) {
    expect((new PdfBoxExtractor)->covered_glyphs(pdf_svg($body)))->toBeNull();
})->with([
    '글보다 먼저 칠한 바탕' => ['<path fill="white" d="M 0 0 L 500 0 L 500 1000 L 0 1000 Z"/><use x="50" y="100"/>'],
    '작은 칠' => ['<use x="50" y="100"/><path fill="white" d="M 0 0 L 100 0 L 100 100 L 0 100 Z"/>'],
    '반투명 칠' => ['<use x="50" y="100"/><path fill="white" fill-opacity="0.5" d="M 0 0 L 500 0 L 500 1000 L 0 1000 Z"/>'],
]);

test('왼쪽 아래에 홀로 있는 짧은 가로줄을 각주 구분선으로 찾는다', function (string $paths, ?float $expected) {
    $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 800">'.$paths.'</svg>';

    expect((new PdfBoxExtractor)->footnote_rule($svg))->toBe($expected);
})->with([
    '구분선' => ['<path stroke="rgb(0,0,0)" d="M 72 680 L 156 680"/>', 0.85],
    '이어진 표의 선' => ['<path stroke="rgb(0,0,0)" d="M 72 680 L 156 680"/><path stroke="rgb(0,0,0)" d="M 156 680 L 300 680"/>', null],
    '세로선이 닿는 선' => ['<path stroke="rgb(0,0,0)" d="M 72 680 L 156 680"/><path stroke="rgb(0,0,0)" d="M 72 680 L 72 720"/>', null],
    '쪽 위의 선' => ['<path stroke="rgb(0,0,0)" d="M 72 200 L 156 200"/>', null],
    '긴 선' => ['<path stroke="rgb(0,0,0)" d="M 72 680 L 500 680"/>', null],
]);
