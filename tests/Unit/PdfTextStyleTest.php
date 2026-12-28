<?php

use Drunkencure\Pdf2Html\PdfPageHints;
use Drunkencure\Pdf2Html\PdfTextDecorationExtractor;
use Drunkencure\Pdf2Html\PdfTextStyler;
use Drunkencure\Pdf2Html\PdfXml2Html;

/** 글꼴 색을 지정할 수 있는 한 쪽짜리 XML. 줄 형식: [top, left, width, 내용, 색] */
function styled_xml(array $lines): string
{
    $xml = '<pdf2xml><page number="1" top="0" left="0" height="1000" width="500">';
    $fonts = [];
    foreach ($lines as [$top, $left, $width, $text, $color]) {
        if (! isset($fonts[$color])) {
            $fonts[$color] = count($fonts);
            $xml .= sprintf('<fontspec id="%d" size="16" family="F" color="%s"/>', $fonts[$color], $color);
        }
        $xml .= sprintf('<text top="%d" left="%d" width="%d" height="20" font="%d">%s</text>', $top, $left, $width, $fonts[$color], $text);
    }

    return $xml.'</page></pdf2xml>';
}

function styled_html(array $lines, array $decorations = []): string
{
    return (new PdfXml2Html)->convert(styled_xml($lines), new PdfPageHints(decorations: $decorations));
}

/** 쪽 크기 500x1000에 맞춘 서식 근거. 좌표는 쪽 좌표로 준다. */
function decorations(array $underlines = [], array $highlights = [], array $glyphs = []): array
{
    return [0 => [
        'aspect' => 0.5,
        'glyphs' => array_map(static fn (array $g): array => [$g[0] / 500, $g[1] / 1000, $g[2]], $glyphs),
        'underlines' => array_map(static fn (array $u): array => [$u[0] / 500, $u[1] / 500, $u[2] / 1000], $underlines),
        'highlights' => array_map(static fn (array $h): array => [$h[0] / 500, $h[1] / 1000, $h[2] / 500, $h[3] / 1000, $h[4]], $highlights),
    ]];
}

test('본문과 다른 색의 글자에만 색을 입힌다', function () {
    $html = styled_html([[100, 50, 300, '본문의 대부분을 차지하는 검정 글자이며', '#000000'], [100, 355, 40, '빨강', '#c00000']]);

    expect($html)->toBe('<p>본문의 대부분을 차지하는 검정 글자이며 <span style="color: #c00000">빨강</span></p>');
});

test('검정에 가까운 색과 흰색 글자는 색을 옮기지 않는다', function (string $color) {
    $html = styled_html([[100, 50, 300, '본문의 대부분을 차지하는 검정 글자이며', '#000000'], [100, 355, 40, '낱말', $color]]);

    expect($html)->not->toContain('<span');
})->with(['거의 검정' => '#231f20', '흰색' => '#ffffff']);

test('pdftohtml의 i 태그는 em으로 옮기고 굵은 글씨 안쪽에 둔다', function () {
    $html = styled_html([[100, 50, 80, '<i><b>words</b></i>', '#000000']]);

    expect($html)->toBe('<p><strong><em>words</em></strong></p>');
});

test('줄의 일부에만 그은 밑줄과 칠한 배경은 해당 글자에만 입힌다', function (string $kind, string $expected) {
    // 글자마다 폭 20, 글리프는 x 50부터
    $glyphs = array_map(static fn (int $i): array => [50 + $i * 20, 115, false], range(0, 5));
    $decorations = $kind === 'underline'
        ? decorations(underlines: [[90, 130, 118]], glyphs: $glyphs)
        : decorations(highlights: [[90, 100, 130, 120, '#ffff00']], glyphs: $glyphs);

    expect(styled_html([[100, 50, 120, '가나다라마바', '#000000']], $decorations))->toBe($expected);
})->with([
    '밑줄' => ['underline', '<p>가나<u>다라</u>마바</p>'],
    '배경색' => ['highlight', '<p>가나<span style="background-color: #ffff00">다라</span>마바</p>'],
]);

test('글이 없는 곳까지 뻗은 선은 밑줄이 아니라 구분선이다', function () {
    $html = styled_html([[100, 50, 120, '가나다라마바', '#000000']], decorations(underlines: [[50, 450, 118]]));

    expect($html)->not->toContain('<u>');
});

test('표 영역의 선과 칠은 밑줄과 배경색으로 보지 않는다', function () {
    $fragments = [['top' => 100, 'left' => 50, 'right' => 170, 'height' => 20, 'text' => '가나다라마바', 'runs' => [['text' => '가나다라마바', 'bold' => false]]]];
    $styled = (new PdfTextStyler)->apply($fragments, decorations([[50, 170, 118]], [[50, 100, 170, 120, '#dddddd']])[0], [['box' => [0.05, 0.05, 0.5, 0.2]]], 500, 1000);

    expect($styled)->toBe($fragments);
});

test('기운 글리프로 그린 조각만 기울임으로 보고 다음 조각의 글리프는 세지 않는다', function () {
    $glyphs = [[50, 115, true], [70, 115, true], [90, 115, true], [110, 115, false]];
    $html = styled_html([[100, 50, 60, '기울임', '#000000'], [100, 110, 20, '과', '#000000']], decorations(glyphs: $glyphs));

    expect($html)->toBe('<p><em>기울임</em>과</p>');
});

test('색 값의 숫자는 각주 번호 링크에 영향을 주지 않는다', function () {
    $xml = '<pdf2xml><page number="1" top="0" left="0" height="1200" width="900">'
        .'<fontspec id="0" size="16" family="F" color="#000000"/><fontspec id="1" size="9" family="F" color="#000000"/>'
        .'<fontspec id="2" size="11" family="F" color="#000000"/><fontspec id="3" size="11" family="F" color="#110000"/><fontspec id="4" size="11" family="F" color="#c10000"/>'
        .'<text top="300" left="100" width="200" height="20" font="0">본문의 중요한 용어</text><text top="296" left="300" width="8" height="13" font="1">1</text>'
        .'<text top="300" left="320" width="480" height="20" font="0">에 대한 설명이 이어지는 본문이다.</text>'
        .'<text top="1000" left="100" width="20" height="15" font="2">1 </text><text top="1000" left="125" width="100" height="15" font="4">붉은 각주</text>'
        .'</page></pdf2xml>';

    expect((new PdfXml2Html)->convert($xml))
        ->toContain('<a href="#pdf-fnref-1">1</a> <span style="color: #c10000">붉은 각주</span>');
});

/** 글리프 하나와 지정한 도형을 그린 SVG. 쪽 크기 500x1000 */
function decoration_svg(string $glyph, string $body = ''): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 500 1000">'
        .'<defs><g><g id="glyph-0-0"><path d="'.$glyph.'"/></g></g></defs><use xlink:href="#glyph-0-0" x="50" y="100"/>'.$body.'</svg>';
}

test('세로획의 기울기로 기운 글리프를 가려낸다', function (string $path, ?bool $slanted) {
    expect((new PdfTextDecorationExtractor)->extract(decoration_svg($path))['glyphs'][0][2])->toBe($slanted);
})->with([
    '바로 선 획' => ['M 0 0 L 0 -10 L 2 -10 L 2 0 Z', false],
    '기운 획' => ['M 0 0 L 3 -10 L 5 -10 L 2 0 Z', true],
    '양쪽으로 벌어진 빗금' => ['M 0 0 L 3 -10 L 6 0 Z', null],
    '곡선뿐' => ['M 0 0 C 1 -5 3 -8 5 -10 Z', null],
]);

test('얇은 선과 사각형은 밑줄 후보, 색을 칠한 사각형은 배경색 후보로 찾는다', function () {
    $body = '<path fill="none" stroke-width="0.6" stroke="rgb(0%, 0%, 0%)" d="M 0 0 L 40 0" transform="matrix(1, 0, 0, 1, 50, 102)"/>'
        .'<path fill="rgb(0%, 0%, 0%)" d="M 100 101 L 140 101 L 140 101.75 L 100 101.75 Z"/>'
        .'<path fill="rgb(100%, 100%, 0%)" d="M 200 90 L 240 90 L 240 106 L 200 106 Z"/>'
        .'<path fill="rgb(100%, 100%, 100%)" d="M 0 0 L 500 0 L 500 30 L 0 30 Z"/>';
    $found = (new PdfTextDecorationExtractor)->extract(decoration_svg('M 0 0 L 0 -10', $body));

    expect($found['underlines'])->toHaveCount(2)
        ->and($found['highlights'])->toHaveCount(1)
        ->and($found['highlights'][0][4])->toBe('#ffff00');
});

/** 글꼴 이름을 지정할 수 있는 한 쪽짜리 XML. 줄 형식: [top, 내용, 글꼴 이름] */
function family_html(array $lines): string
{
    $xml = '<pdf2xml><page number="1" top="0" left="0" height="1000" width="500">';
    foreach ($lines as $id => [$top, $text, $family]) {
        $xml .= sprintf('<fontspec id="%d" size="16" family="%s" color="#000000"/><text top="%d" left="50" width="300" height="20" font="%d">%s</text>', $id, $family, $top, $id, $text);
    }

    return (new PdfXml2Html)->convert($xml.'</page></pdf2xml>');
}

test('본문 글꼴 계열은 전체에 한 번 적고 다른 계열의 글에만 표시한다', function (string $body, string $body_family, string $other, string $expected) {
    $html = family_html([[100, '본문의 대부분을 차지하는 긴 문장입니다.', $body], [200, '다른 글꼴.', $other]]);

    expect($html)->toBe("<div style=\"font-family: {$body_family}\">\n<p>본문의 대부분을 차지하는 긴 문장입니다.</p>\n"
        ."<p>{$expected}</p>\n</div>");
})->with([
    '명조 본문 속 고딕은 굵게도 표시' => ['ABCDEF+HYSinMyeongJo', 'serif', 'ABCDEF+MalgunGothic', '<strong><span style="font-family: sans-serif">다른 글꼴.</span></strong>'],
    '고딕 본문' => ['ABCDEF+NotoSansCJKkr', 'sans-serif', '함초롬바탕', '<span style="font-family: serif">다른 글꼴.</span>'],
]);

test('이름으로 계열을 알 수 없는 글꼴은 표시하지 않는다', function () {
    $html = family_html([[100, '본문의 대부분을 차지하는 긴 문장입니다.', 'ABCDEF+CIDFont']]);

    expect($html)->toBe('<p>본문의 대부분을 차지하는 긴 문장입니다.</p>');
});

test('글꼴 이름의 약자와 제품명으로 명조와 고딕을 가린다', function (string $name, string $family) {
    expect(family_html([[100, '본문의 대부분을 차지하는 긴 문장입니다.', "ABCDEF+{$name}"]]))
        ->toStartWith("<div style=\"font-family: {$family}\">");
})->with([
    ...array_map(static fn (string $name): array => [$name, 'serif'], [
        'YDVYMjOStd32', 'YDIYMjO230', 'H2mjsM', 'HYmjrE', 'RixMMjSEPL', 'SDMjNeoaUni-cRg', 'JeonjuCraftMjOTFB',
        'SandSm', 'SandTm', 'SandKm', '*HCI-Poppy', 'Constantia-Italic', 'Didot', 'BaskervillePro', 'BodoniSvtyTwoOSITCTT-Book',
        'KeplerStd', 'KozMinPr6N', 'AdobeSongStd-Light', 'MingLiU',
    ]),
    ...array_map(static fn (string $name): array => [$name, 'sans-serif'], [
        'YDVYGOStd34', 'YDIYGO320', 'KozGoPr6N-Bold', 'SandJg', 'H2gtrE', 'H2hdrM', 'HYkanB', 'HYwulM', 'HaanYGodic23', 'HaanSomangM',
        'HaanYHeadB', 'KoreanGD14-R', 'YDVCstreL', 'SDGtNeocUni-fBd', 'SDGyeokdongG205Bd', 'RixGoPM',
        'NanumSquareNeo-bRg', 'SegoeUI', 'MyriadPro-Bold', 'DINPro-Black', 'Dinmed', 'FuturaPT-Bold', 'Gotham-Black', 'UniversLTStd',
        'Montserrat-SemiBold', 'Lato', 'Inter18pt-Bold', 'InterGTB', 'SUIT-Bold', 'Paperlogy-4Regular', 'S-CoreDream-6Bold',
        'Freesentation-4Regular', 'Aptos', 'AktivGrotesk-Bold', 'Bahnschrift', 'TrebuchetMS', 'Meiryo', 'SimHei', 'MicrosoftJhengHeiRegular',
    ]),
]);

test('약자가 다른 낱말의 일부이면 계열을 정하지 않는다', function (string $name) {
    expect(family_html([[100, '본문의 대부분을 차지하는 긴 문장입니다.', "ABCDEF+{$name}"]]))->not->toContain('font-family');
})->with(['CIDFont+F1', 'TTD484DCD5tCID', 'T1', 'Wingdings', 'HyhwpEQ', 'GodoB', 'Interpark', 'DINGBAT', 'LOGOTYPE']);
