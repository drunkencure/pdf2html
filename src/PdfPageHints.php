<?php

namespace Drunkencure\Pdf2Html;

/**
 * pdftohtml XML에는 없어서 페이지를 SVG로 그려 찾아낸 부가 정보.
 * 모든 배열은 0부터 시작하는 페이지 순번을 키로 쓰며, 정보가 없는 페이지는 키가 없다.
 */
final readonly class PdfPageHints
{
    /**
     * @param  array<int, array<int, array{0: float, 1: float, 2: float, 3: float}>>  $boxes  박스 테두리의 비율 좌표
     * @param  array<int, array<int, array{0: float, 1: float}>>  $visible_glyphs  숨은 사본이 있는 문서에서 실제로 그려진 글리프 위치
     * @param  array<int, array<int, array<string, mixed>>>  $tables  표의 칸 구조(PdfTableExtractor 결과)
     * @param  array<int, array<int, array{box: array<int, float>, src: string}>>  $figures  그림 영역과 이미지 주소
     * @param  array<int, array{covered: array<int, array{0: float, 1: float}>, visible: array<int, array{0: float, 1: float}>}>  $covered_glyphs  페이지를 덮는 도형에 가려진 글리프와 보이는 글리프 위치
     * @param  array<int, array<int, array{0: float, 1: float}>>  $label_glyphs  그림·표가 있는 쪽의 글리프 위치. 그림 밖에 남은 눈금 글자를 가려내는 데 쓴다
     * @param  array<int, array<string, mixed>>  $decorations  밑줄, 배경색, 글리프 기울기(PdfTextDecorationExtractor 결과)
     * @param  array<int, float>  $footnote_rules  각주 구분선의 세로 위치(쪽 높이에 대한 비율)
     * @param  array<int, array<string, true>>  $invisible_text  화면에 없는 글의 위치(PdfInvisibleText::key)
     */
    public function __construct(
        public array $boxes = [],
        public array $visible_glyphs = [],
        public array $tables = [],
        public array $figures = [],
        public array $covered_glyphs = [],
        public array $label_glyphs = [],
        public array $decorations = [],
        public array $footnote_rules = [],
        public array $invisible_text = [],
    ) {}
}
