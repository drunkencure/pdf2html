<?php

use Drunkencure\Pdf2Html\PdfConverter;
use Drunkencure\Pdf2Html\PdfFontSizeRestorer;

/**
 * @param  array<int, int>  $sizes  글꼴 번호별 크기
 * @param  array<int, array{0: int, 1: string}>  $texts  글꼴 번호와 글
 */
function sized_xml(array $sizes, array $texts, string $version = '22.02.0'): string
{
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<pdf2xml producer=\"poppler\" version=\"{$version}\">\n<page number=\"1\" position=\"absolute\" top=\"0\" left=\"0\" height=\"1000\" width=\"800\">\n";
    foreach ($sizes as $id => $size) {
        $xml .= "\t<fontspec id=\"{$id}\" size=\"{$size}\" family=\"Batang\" color=\"#000000\"/>\n";
    }
    foreach ($texts as $index => [$font, $text]) {
        $xml .= '<text top="'.(100 + $index * 30)."\" left=\"100\" width=\"500\" height=\"17\" font=\"{$font}\">{$text}</text>\n";
    }

    return $xml."</page>\n</pdf2xml>\n";
}

/** @return array<int, int> 글마다 적용된 글자 크기 */
function sizes_by_text(string $xml): array
{
    preg_match_all('/<fontspec id="(\d+)" size="(\d+)"/', $xml, $specs);
    preg_match_all('/<text [^>]*font="(\d+)"/', $xml, $texts);
    $sizes = array_combine($specs[1], $specs[2]);

    return array_map(static fn (string $id): int => (int) $sizes[$id], $texts[1]);
}

test('소수점을 버리는 Poppler에서만 글자 크기를 복원한다', function (string $version, bool $expected) {
    expect(PdfFontSizeRestorer::is_needed(sized_xml([15], [[0, '본문']], $version)))->toBe($expected);
})->with([['22.02.0', true], ['22.12.0', false], ['24.02.0', false]]);

test('버려진 소수점 때문에 같아진 본문과 꼬리말의 크기를 나눈다', function () {
    $xml = sized_xml([15], [[0, '<b>날씨</b>가 맑다.'], [0, '산책 안내 3']]);
    $doubled = sized_xml([31, 30], [[0, '<b>날씨</b>가 맑다.'], [1, '산책 안내 3']]);

    expect(sizes_by_text(PdfFontSizeRestorer::restore($xml, $doubled)))->toBe([16, 15]);
});

test('복원한 뒤 모양이 같아진 글꼴은 하나로 합친다', function () {
    $xml = sized_xml([15, 16], [[0, '첫 줄'], [1, '둘째 줄']]);
    $restored = PdfFontSizeRestorer::restore($xml, sized_xml([31, 32], [[0, '첫 줄'], [1, '둘째 줄']]));

    expect(sizes_by_text($restored))->toBe([16, 16])
        ->and(substr_count($restored, 'font="0"'))->toBe(2);
});

test('확대본에서 짝을 찾지 못한 글은 같은 글꼴에서 가장 많이 쓴 크기를 따른다', function () {
    $xml = sized_xml([15], [[0, '첫 줄'], [0, '둘째 줄'], [0, '나뉜 줄']]);
    $doubled = sized_xml([31], [[0, '첫 줄'], [0, '둘째 줄'], [0, '나뉜'], [0, '줄']]);

    expect(sizes_by_text(PdfFontSizeRestorer::restore($xml, $doubled)))->toBe([16, 16, 16]);
});

test('확대본의 크기가 원래 크기와 맞지 않으면 그대로 둔다', function () {
    $xml = sized_xml([15], [[0, '첫 줄']]);

    expect(PdfFontSizeRestorer::restore($xml, sized_xml([44], [[0, '첫 줄']])))->toBe($xml)
        ->and(PdfFontSizeRestorer::restore($xml, ''))->toBe($xml);
});

test('Poppler 22.02로 변환해도 본문보다 작은 꼬리말을 지운다', function (string $doubled_command) {
    $texts = [];
    foreach (range(1, 20) as $line) {
        $texts[] = [0, "산책길에서 만난 나무와 꽃을 차례로 적은 기록 {$line}번째 줄이다."];
    }
    $page = static fn (array $sizes, int $footer): string => str_replace(
        '</page>',
        "<text top=\"950\" left=\"100\" width=\"200\" height=\"16\" font=\"{$footer}\">산책 기록 모음 12</text>\n</page>",
        sized_xml($sizes, $texts)
    );
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pdf2html-test-'.uniqid();
    mkdir($directory);
    file_put_contents($directory.'/plain.xml', $page([15], 0));
    file_put_contents($directory.'/doubled.xml', $page([31, 30], 1));
    $pdftohtml = $directory.'/pdftohtml';
    file_put_contents($pdftohtml, "#!/bin/sh\nfor last; do :; done\ncase \" \$* \" in\n*' -zoom 3 '*) ".str_replace('DIR', $directory, $doubled_command)." ;;\n*) cp '{$directory}/plain.xml' \"\$last\" ;;\nesac\n");
    chmod($pdftohtml, 0755);

    $html = (new PdfConverter(pdftohtml: $pdftohtml, pdftocairo: null, pdftoppm: null, pdffonts: null, boundary_judge: null))->convertContent('내용');

    expect($html)->toContain('20번째 줄이다.');
    if ($doubled_command !== 'exit 1') {
        expect($html)->not->toContain('산책 기록 모음');
    }
})->with([
    '확대본이 있을 때' => ["cp 'DIR/doubled.xml' \"\$last\""],
    '확대본을 만들지 못해도 변환은 한다' => ['exit 1'],
])->skip(PHP_OS_FAMILY === 'Windows', '셸 스크립트를 실행할 수 있어야 합니다.');
