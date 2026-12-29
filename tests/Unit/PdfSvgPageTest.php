<?php

use Drunkencure\Pdf2Html\PdfBoxExtractor;
use Drunkencure\Pdf2Html\PdfSvgPage;
use Drunkencure\Pdf2Html\PdfTableExtractor;
use Drunkencure\Pdf2Html\PdfTextDecorationExtractor;

function isolated_page_svg(string $outer = 'translate(-60, -80)', string $after = ''): string
{
    $lines = '';
    foreach ([100, 150, 200] as $y) {
        $lines .= "<path fill=\"none\" stroke-width=\"0.5\" stroke=\"rgb(0%, 0%, 0%)\" d=\"M 100 {$y} L 400 {$y} \"/>";
    }
    foreach ([100, 250, 400] as $x) {
        $lines .= "<path fill=\"none\" stroke-width=\"0.5\" stroke=\"rgb(0%, 0%, 0%)\" d=\"M {$x} 100 L {$x} 200 \"/>";
    }

    return <<<SVG
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="600" height="800" viewBox="0 0 600 800">
        <defs>
        <g><g id="glyph-0-0"><path d="M 0 0 L 5 0 L 5 5 Z "/></g></g>
        <g id="compositing-group-0" transform="translate(60, 80)"><path fill="rgb(0%, 0%, 0%)" d="M 0 0 L 600 0 L 600 1 L 0 1 Z "/></g>
        <mask id="mask-0"><use xlink:href="#compositing-group-0"/></mask>
        <g id="compositing-group-1" transform="translate(60, 80)">{$lines}<g fill="rgb(0%, 0%, 0%)"><use xlink:href="#glyph-0-0" x="110" y="120"/></g></g>
        <g id="compositing-group-2" mask="url(#mask-0)"><use xlink:href="#compositing-group-1"/></g>
        </defs>
        <g filter="url(#filter-0)" transform="{$outer}"><rect x="0" y="0" width="720" height="960" fill="rgb(0%, 0%, 0%)"/></g>{$after}
        </svg>
        SVG;
}

test('쪽 전체가 투명 효과 묶음 안에 있으면 꺼내어 표의 선을 찾는다', function () {
    $svg = isolated_page_svg();

    expect((new PdfTableExtractor)->extract($svg))->toBe([]);

    $tables = (new PdfTableExtractor)->extract(PdfSvgPage::unwrap($svg));

    expect($tables)->toHaveCount(1)
        ->and($tables[0]['cells'])->toHaveCount(4)
        ->and($tables[0]['box'])->toBe([0.1667, 0.125, 0.6667, 0.25]);
});

test('투명 효과를 만드는 데만 쓰는 묶음은 꺼내지 않는다', function () {
    expect(substr_count(PdfSvgPage::unwrap(isolated_page_svg()), 'M 0 0 L 600 0'))->toBe(1);
});

test('꺼낼 묶음이 없거나 위치가 어긋나면 그대로 둔다', function (string $svg) {
    expect(PdfSvgPage::unwrap($svg))->toBe($svg);
})->with([
    '위치가 어긋남' => fn () => isolated_page_svg(outer: 'translate(-10, -80)'),
    '묶음이 없음' => fn () => '<svg viewBox="0 0 10 10"><path d="M 0 0 L 9 9 "/></svg>',
    '잘못된 SVG' => fn () => '<svg><g id="compositing-group-0">',
]);

test('묶음 밖에 형광펜 표시가 있어도 내용을 꺼내고 표시는 그 위에 남긴다', function () {
    $svg = PdfSvgPage::unwrap(isolated_page_svg(after: '<path fill="rgb(100%, 100%, 0%)" d="M 1 2 L 9 2 L 9 9 Z "/>'));

    expect((new PdfTableExtractor)->extract($svg))->toHaveCount(1)
        ->and(strpos($svg, 'M 100 100'))->toBeLessThan(strpos($svg, 'M 1 2 L 9 2'));
});

/** cairo 1.16 이하(Ubuntu 22.04의 Poppler 22.02 등)가 만드는 옛 형식의 쪽. 서식을 style 속성에 묶어 적는다. */
function old_cairo_page_svg(string $body): string
{
    return <<<SVG
        <?xml version="1.0" encoding="UTF-8"?>
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="600pt" height="800pt" viewBox="0 0 600 800" version="1.2">
        <defs>
        <g>
        <symbol overflow="visible" id="glyph0-1">
        <path style="stroke:none;" d="M 0 0 L 5 0 L 5 -8 L 0 -8 Z M 0 0 "/>
        </symbol>
        </g>
        </defs>
        <g id="surface1">
        {$body}
        </g>
        </svg>
        SVG;
}

function old_cairo_line(int $x1, int $y1, int $x2, int $y2): string
{
    return "<path style=\"fill:none;stroke-width:0.5;stroke-linecap:butt;stroke-linejoin:miter;stroke:rgb(0%,0%,0%);stroke-opacity:1;stroke-miterlimit:10;\" d=\"M {$x1} {$y1} L {$x2} {$y2} \"/>";
}

test('옛 형식의 SVG에서도 표와 박스를 찾는다', function () {
    $table = implode('', array_map(static fn (int $y): string => old_cairo_line(100, $y, 400, $y), [100, 150, 200]))
        .implode('', array_map(static fn (int $x): string => old_cairo_line($x, 100, $x, 200), [100, 250, 400]));
    $box = '<path style="fill:none;stroke-width:0.5;stroke:rgb(0%,0%,0%);stroke-opacity:1;" d="M 60 400 L 540 400 L 540 640 L 60 640 Z M 60 400 "/>';
    $svg = PdfSvgPage::unwrap(old_cairo_page_svg($table.$box));

    expect((new PdfTableExtractor)->extract($svg)[0]['cells'] ?? [])->toHaveCount(4)
        ->and((new PdfBoxExtractor)->extract($svg))->toContain([0.1, 0.5, 0.9, 0.8]);
});

test('옛 형식의 SVG에서도 글자 위치와 배경색을 찾는다', function () {
    $svg = PdfSvgPage::unwrap(old_cairo_page_svg(
        '<path style=" stroke:none;fill-rule:nonzero;fill:rgb(100%,100%,0%);fill-opacity:1;" d="M 60 85 L 120 85 L 120 105 L 60 105 Z M 60 85 "/>'
        .'<g style="fill:rgb(0%,0%,0%);fill-opacity:1;"><use xlink:href="#glyph0-1" x="60" y="100"/></g>'
    ));

    expect((new PdfBoxExtractor)->glyph_positions($svg))->toBe([[0.1, 0.125]])
        ->and((new PdfTextDecorationExtractor)->extract($svg)['highlights'][0][4] ?? null)->toBe('#ffff00');
});

test('새 형식의 SVG는 style 속성이 있어도 바꾸지 않는다', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 10 10"><g style="mix-blend-mode:multiply;"><path d="M 0 0 L 9 9 "/></g></svg>';

    expect(PdfSvgPage::unwrap($svg))->toBe($svg);
});
