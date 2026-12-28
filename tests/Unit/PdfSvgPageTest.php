<?php

use Drunkencure\Pdf2Html\PdfSvgPage;
use Drunkencure\Pdf2Html\PdfTableExtractor;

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
