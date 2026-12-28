<?php

use Drunkencure\Pdf2Html\Executable;
use Drunkencure\Pdf2Html\PdfConverter;
use Drunkencure\Pdf2Html\PdfInvisibleText;

/** 한 쪽짜리 PDF를 만든다. $content는 쪽의 그리기 명령이다. */
function invisible_text_pdf(string $content): string
{
    $objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        '<< /Length '.strlen($content)." >>\nstream\n{$content}\nendstream",
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ];
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $pdf .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 6\n0000000000 65535 f \n".implode('', array_map(static fn (int $offset): string => sprintf("%010d 00000 n \n", $offset), $offsets));

    return $pdf."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
}

function invisible_text_line(int $y, string $text): string
{
    return "BT /F1 12 Tf 72 {$y} Td ({$text}) Tj ET\n";
}

$without_poppler = fn (): bool => Executable::resolve('pdftohtml') === null || Executable::resolve('pdftocairo') === null || Executable::resolve('pdftoppm') === null;

test('잘려 나가거나 흰색이라 보이지 않는 줄은 빼고 보이는 줄은 남긴다', function () {
    $html = (new PdfConverter)->convertContent(invisible_text_pdf(
        invisible_text_line(700, 'This visible sentence stays in the result')
        ."q 0 0 10 10 re W n\n".invisible_text_line(600, 'Clipped away contents line')."Q\n"
        ."q 1 g\n".invisible_text_line(500, 'White contents line')."Q\n"
    ));

    expect($html)->toContain('This visible sentence')->not->toContain('Clipped away')->not->toContain('White contents');
})->skip($without_poppler, 'Poppler 실행 파일이 필요합니다.');

test('어두운 바탕의 흰 글씨는 남긴다', function () {
    $html = (new PdfConverter)->convertContent(invisible_text_pdf(
        invisible_text_line(700, 'This visible sentence stays in the result')
        ."q 0 g 60 490 300 30 re f Q\nq 1 g\n".invisible_text_line(500, 'White title on black')."Q\n"
    ));

    expect($html)->toContain('White title on black');
})->skip($without_poppler, 'Poppler 실행 파일이 필요합니다.');

test('빈자리의 작은 조각만 있는 쪽은 건드리지 않는다', function () {
    $finder = new PdfInvisibleText('<pdf2xml><page width="100" height="100"><fontspec id="0" color="#ffffff"/>'
        .'<text top="10" left="10" width="6" height="10" font="0">*</text></page></pdf2xml>');

    expect($finder->candidates(0, []))->toBe([]);
});

test('보이는 줄과 겹친 안 보이는 줄도 뺀다', function () {
    $html = (new PdfConverter)->convertContent(invisible_text_pdf(
        invisible_text_line(700, 'This visible sentence stays in the result')
        ."BT /F1 12 Tf 150 600 Td (Another visible sentence in the middle) Tj ET\n"
        ."q 0 0 10 10 re W n\n".invisible_text_line(597, 'Clipped line overlapping the visible one').invisible_text_line(400, 'Clipped line on an empty area')."Q\n"
    ));

    expect($html)->toContain('This visible sentence')->toContain('Another visible sentence')->not->toContain('overlapping')->not->toContain('empty area');
})->skip($without_poppler, 'Poppler 실행 파일이 필요합니다.');

test('글 위치가 글리프와 대부분 어긋난 쪽에서는 지우지 않는다', function () {
    $lines = implode('', array_map(
        static fn (int $index): string => '<text top="'.(100 + $index * 40).'" left="100" width="300" height="16" font="0">Sentence number '.$index.' on this page</text>',
        range(0, 9),
    ));
    $filter = new PdfInvisibleText('<pdf2xml><page width="900" height="1200"><fontspec id="0" color="#000000"/>'.$lines.'</page></pdf2xml>');

    // 열 줄 가운데 두 줄만 줄 시작 위치에 글리프가 있다.
    $glyphs = [[100 / 900, 112 / 1200], [100 / 900, 152 / 1200]];

    expect($filter->candidates(0, $glyphs))->toBe([]);
});
