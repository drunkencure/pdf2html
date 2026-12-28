<?php

use Drunkencure\Pdf2Html\PdfCaptionDetector;

function captioned_blocks(array $blocks): array
{
    return (new PdfCaptionDetector(static fn (array $fragments): array => [$fragments]))->attach_paragraphs($blocks);
}

test('괄호로 시작하는 제목과 영어 대문자·문자 번호 제목을 표의 설명으로 묶는다', function (string $title) {
    expect(captioned_blocks(["<p>{$title}</p>", '<table></table>']))->toBe(["<table><caption>{$title}</caption></table>"]);
})->with([
    '홑화살괄호' => ['&lt;가상 모임의 현황 1월~3월&gt;'],
    '괄호 뒤에 이어지는 제목' => ['&lt;가상지&gt; 1호~3호 판매 통계'],
    '홑낫표' => ['〈가상 현황〉'],
    '대문자 TABLE' => ['TABLE 5: MONTHS TO FINISH'],
    '문자가 붙은 번호' => ['Table A-1: Sample Characteristics'],
    '로마 숫자' => ['Table IV Sample Content'],
]);

test('설명이 아닌 글은 표의 설명으로 묶지 않는다', function (string $text) {
    $blocks = ["<p>{$text}</p>", '<table></table>'];

    expect(captioned_blocks($blocks))->toBe($blocks);
})->with([
    '괄호로 시작하는 문장' => ['&lt;가상지&gt;는 매주 발행한다.'],
    '닫히지 않은 부등호' => ['&lt; 5 percent'],
    '번호 없는 영어 문장' => ['Table If needed'],
]);

test('새로 알아보는 제목에는 다음 문단을 이어 붙이지 않는다', function (string $title) {
    $next = '<p>표 아래에 이어지는 본문</p>';

    expect(captioned_blocks(['<figure></figure>', "<p>{$title}</p>", $next]))->toBe(["<figure><figcaption>{$title}</figcaption></figure>", $next]);
})->with([
    '괄호 제목' => ['&lt;가상 지역 모임에 처음 참가한 사람들이 어떤 경로로 오게 되었는지 정리한 현황&gt; 요약'],
    '문자 번호' => ['Table A-1: Sample Characteristics of the Imaginary Prototype Buildings'],
]);

test('제목이 표 위에 놓인 문서에서 새 제목은 다음 표의 것을 가져가지 않는다', function () {
    expect(captioned_blocks(['<p>TABLE 2: FIRST</p>', '<table></table>', '<p>TABLE 3: SECOND</p>', '<table></table>']))
        ->toBe(['<table><caption>TABLE 2: FIRST</caption></table>', '<table><caption>TABLE 3: SECOND</caption></table>']);
});

test('표 아래의 새 제목은 표에 붙이지 않고, 그림 아래의 것도 뒤에 표가 있으면 표의 제목으로 둔다', function () {
    $below = ['<table></table>', '<p>TABLE 3: SECOND</p>'];
    $between = ['<figure></figure>', '<p>TABLE 3: SECOND</p>', '<table></table>'];

    expect(captioned_blocks($below))->toBe($below)
        ->and(captioned_blocks($between))->toBe(['<figure></figure>', '<table><caption>TABLE 3: SECOND</caption></table>']);
});
