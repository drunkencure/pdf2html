<?php

use Drunkencure\Pdf2Html\PdfFigureLabels;

/**
 * 그림은 x 100~500, y 100~300. 안에는 작은 글씨(2번)의 눈금 글이 있고 본문(1번)은 더 크다.
 */
function figure_label_box(array $line, bool $has_inner_text = true): array
{
    $text = static fn (array $line): string => sprintf('<text top="%d" left="%d" width="%d" height="14" font="%d">%s</text>', $line[0], $line[1], $line[2], $line[3], $line[4]);
    $xml = '<pdf2xml><page number="1" height="1000" width="1000">'
        .'<fontspec id="1" size="15" family="ABC+Body"/><fontspec id="2" size="11" family="ABC+Chart"/>'
        .$text([600, 100, 700, 1, '본문은 충분히 긴 문장으로 작성되어 있어 이 쪽에서 가장 많이 쓰인 글자 크기를 정한다'])
        .($has_inner_text ? $text([150, 300, 40, 2, '확장']) : '')
        .$text($line)
        .'</page></pdf2xml>';

    $figures = (new PdfFigureLabels)->extend($xml, [0 => [['box' => [0.1, 0.1, 0.5, 0.3]]]]);

    return $figures[0][0]['box'];
}

test('그림 안의 글자와 모양이 같고 그림 옆에 걸친 이름표까지 그림 영역을 넓힌다', function () {
    expect(figure_label_box([200, 490, 60, 2, '선진국'])[2])->toBe(0.55);
});

test('그림의 이름표가 아닌 글은 영역을 넓히지 않는다', function (array $line, bool $has_inner_text) {
    expect(figure_label_box($line, $has_inner_text))->toBe([0.1, 0.1, 0.5, 0.3]);
})->with([
    '그림 아래의 출처 줄' => [[320, 200, 150, 2, '자료: 가상 기관'], true],
    '본문 글꼴의 글' => [[200, 510, 60, 1, '본문 낱말'], true],
    '멀리 떨어진 글' => [[200, 600, 60, 2, '여백 메모'], true],
    '안에 글자가 없는 그림' => [[200, 510, 60, 2, '선진국'], false],
]);

test('넓히면 본문 글이 새로 그림에 들어가게 될 때는 영역을 넓히지 않는다', function () {
    // 그림 윗부분에 걸친 본문 낱말은 지금은 영역 밖(가운데 530)이지만 오른쪽을 550까지 넓히면 들어간다.
    $xml = '<pdf2xml><page number="1" height="1000" width="1000">'
        .'<fontspec id="1" size="15" family="ABC+Body"/><fontspec id="2" size="11" family="ABC+Chart"/>'
        .'<text top="600" left="100" width="700" height="14" font="1">본문은 충분히 긴 문장으로 작성되어 있어 이 쪽에서 가장 많이 쓰인 글자 크기를 정한다</text>'
        .'<text top="110" left="510" width="30" height="14" font="1">낱말</text>'
        .'<text top="150" left="300" width="40" height="14" font="2">확장</text>'
        .'<text top="200" left="490" width="60" height="14" font="2">선진국</text>'
        .'</page></pdf2xml>';
    $regions = [0 => [['box' => [0.1, 0.1, 0.5, 0.3]]]];

    expect((new PdfFigureLabels)->extend($xml, $regions))->toBe($regions);
});
