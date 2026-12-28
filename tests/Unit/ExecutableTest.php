<?php

use Drunkencure\Pdf2Html\Executable;

test('이름만 주면 PATH에서 실행 파일을 찾는다', function () {
    expect(Executable::resolve('sh'))->toEndWith(DIRECTORY_SEPARATOR.'sh');
});

test('찾을 수 없거나 빈 이름이면 null이다', function (string $command) {
    expect(Executable::resolve($command))->toBeNull();
})->with([
    '없는 이름' => ['pdf2html-없는-명령'],
    '없는 경로' => ['/없는/경로/pdftohtml'],
    '빈 이름' => ['  '],
]);

test('Windows에서는 확장자가 없는 이름에 .exe를 붙인 후보도 찾아 본다', function () {
    expect(Executable::candidates('pdftohtml', true))->toBe(['pdftohtml', 'pdftohtml.exe', 'pdftohtml.com']);
});

test('Windows에서 확장자가 이미 있으면 그대로 쓴다', function (string $command) {
    expect(Executable::candidates($command, true))->toBe([$command]);
})->with(['pdftohtml.exe', 'C:/poppler/bin/PDFTOHTML.EXE']);

test('Windows가 아니면 이름을 그대로 쓴다', function () {
    expect(Executable::candidates('pdftohtml', false))->toBe(['pdftohtml']);
});
