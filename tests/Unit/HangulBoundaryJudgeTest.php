<?php

use Drunkencure\Pdf2Html\Executable;
use Drunkencure\Pdf2Html\HangulBoundaryJudge;

beforeEach(function () {
    if (Executable::resolve('mecab') === null) {
        $this->markTestSkipped('MeCab 실행 파일이 없습니다.');
    }
});

test('줄 경계의 두 조각이 한 낱말로 이어지는지 판단한다', function (string $head, string $tail, bool $attaches) {
    expect((new HangulBoundaryJudge)->attaches($head, $tail))->toBe($attaches);
})->with([
    '낱말 중간에서 끊김' => ['시립 도서', '관은 늘었다', true],
    '조사로 시작' => ['정기 회의', '에서 정했다', true],
    '접미사로 시작' => ['모임 참석', '률과 회원', true],
    '어미로 시작' => ['문제가 있는', '가. 그렇다', true],
    '명사와 명사' => ['올해 요금', '인상을 발표했다', false],
    '새 문장' => ['끝났다', '그래서 다시', false],
]);

test('한글로 끝나거나 시작하지 않는 경계는 판단하지 않는다', function (string $head, string $tail) {
    expect((new HangulBoundaryJudge)->attaches($head, $tail))->toBeNull();
})->with([
    '앞이 기호로 끝남' => ['[그림19]', '에서 다음'],
    '뒤가 숫자로 시작' => ['모두', '2009년에'],
    '빈 줄' => ['', '에서'],
]);

test('미리 분석한 경계와 하나씩 분석한 경계의 결과가 같다', function () {
    $pairs = [['시립 도서', '관은'], ['정기 회의', '에서'], ['올해 요금', '인상을']];
    $primed = new HangulBoundaryJudge;
    $primed->prime($pairs);
    $single = new HangulBoundaryJudge;

    foreach ($pairs as [$head, $tail]) {
        expect($primed->attaches($head, $tail))->toBe($single->attaches($head, $tail));
    }
});

test('MeCab을 실행할 수 없으면 판단하지 않는다', function () {
    expect((new HangulBoundaryJudge('/없는/경로/mecab'))->attaches('시립 도서', '관은'))->toBeNull();
});

test('엄격한 여유를 주면 비용 차이가 작은 애매한 경계는 붙이지 않는다', function () {
    $judge = new HangulBoundaryJudge;

    expect($judge->attaches('연도별 방문자 비교', '이처럼 도서 대출이', HangulBoundaryJudge::STRICT_MARGIN))->toBeFalse()
        ->and($judge->attaches('이번 축', '제에 함께', HangulBoundaryJudge::STRICT_MARGIN))->toBeTrue();
});
