<?php

namespace Drunkencure\Pdf2Html;

/**
 * 앞줄과 다음 줄을 띄어 쓸지 붙여 쓸지 가려 잇는다. 본문과 각주가 함께 쓴다.
 */
class PdfLineJoiner
{
    /** 문장 첫머리에 올 수 없는 조사. MeCab을 쓸 수 없을 때, 그림 뒤의 본문이 이것으로 시작하면 앞 문장의 뒷부분으로 본다. */
    private const CONTINUING_PARTICLE = '/^(?:에서|에게|에는|에도|에|으로|을|를|은|는|와|과|의|까지|부터|처럼|보다|라고|라는)(?=[\s,])/u';

    /** 닫는 따옴표·괄호 바로 뒤에 붙는 조사. "이", "가"는 뒤 낱말을 꾸미는 말("이 때")일 수 있어 뺀다 */
    public const QUOTE_PARTICLE_PATTERN = '/^(?:이라고|이라는|이라며|이란|라고|라는|라며|란|하고|하는|하며|고|는|은|를|을|으로|로|에서|에게|에|와|과|의|도|만)(?![가-힣])/u';

    /**
     * @param  HangulBoundaryJudge|null  $boundary_judge  줄 경계의 한글 낱말이 이어지는지 판단한다. 없으면 줄 끝 공백과 조사 목록만 본다
     */
    public function __construct(private ?HangulBoundaryJudge $boundary_judge = null) {}

    /**
     * @param  array<string, mixed>  $previous  앞줄
     * @param  array<string, mixed>  $line  이어 붙일 줄
     */
    public function join(string $head, string $tail, array $previous, array $line, bool $keeps_trailing_space): string
    {
        // 영어 단어를 하이픈으로 나눈 줄은 하이픈을 지우고 붙인다. 주소(URL)의 하이픈은 원래 글자이므로 남긴다.
        // 굵은 글씨의 줄 끝은 닫는 태그로 끝나므로 태그를 빼고 주소인지 본다.
        $plain_head = preg_replace('#(?:</(?:strong|sup|em|u|span)>)+$#', '', $head) ?? $head;
        $is_url = preg_match('#(?:https?://|www\.)[^\s<>]*$#', $plain_head) === 1;
        if (! $is_url && preg_match('#[A-Za-z]-(?:</(?:strong|em|u|span)>)*$#', $head) === 1 && preg_match('/^(?:<[^>]+>)*[a-z]/', $tail) === 1) {
            return preg_replace('#-((?:</(?:strong|em|u|span)>)*)$#', '$1', $head).$tail;
        }
        if ($is_url && preg_match('#[-/._=&?]$#', $plain_head) === 1) {
            // 굵은 글씨가 이어지면 닫고 여는 태그를 함께 없앤다.
            return preg_replace('#</strong>$#', '', $head, -1, $closed).($closed === 1 ? preg_replace('#^<strong>#', '', $tail) : $tail);
        }

        // 줄 끝 공백을 기록한 문서에서 "3."과 "5퍼센트"처럼 공백 없이 숫자 사이에서 끊긴 점은 소수점이다.
        // 기록하지 않은 문서는 "2009."과 "10월"처럼 띄어 쓴 날짜와 구별할 수 없어 띄운다.
        if ($keeps_trailing_space && ! $previous['trailing_space'] && preg_match('/\d\.$/u', $previous['text']) === 1 && preg_match('/^\d/u', $line['text']) === 1) {
            return $head.$tail;
        }

        // 문장 끝 부호로 끝난 줄 다음은 새 문장이라 띄운다. 줄 끝 공백 기록이 빠진 문서에서 "없었다.그러나"처럼 붙던 것을 막는다.
        // 다만 닫는 따옴표·괄호 뒤에 조사가 오면("…했다.”고", "“No!”)에") 인용이 이어지는 것이라 원래 규칙을 따른다.
        if (preg_match('/[.!?]([\'"’”」』)\]]*)$/u', $previous['text'], $closing) === 1
            && ($closing[1] === '' || preg_match(self::QUOTE_PARTICLE_PATTERN, $line['text']) !== 1)) {
            return "{$head} {$tail}";
        }

        // 줄 끝 공백을 기록한 문서는 그 공백이 원문 그대로이므로 따르고, 기록하지 않은 문서는 형태소 분석으로 낱말이 이어지는지 본다.
        $splits_word = $keeps_trailing_space
            ? ! $previous['trailing_space']
                && (preg_match('/\p{Hangul}$/u', $previous['text']) === 1 || preg_match('/^\p{Hangul}/u', $line['text']) === 1)
            : $this->boundary_judge?->attaches($previous['text'], $line['text']) === true;

        return $splits_word ? $head.$tail : "{$head} {$tail}";
    }

    /**
     * 그림 너머의 줄이 앞 문장의 마지막 낱말에 이어지는지 본다. MeCab을 쓸 수 없으면 조사 목록으로 판단한다.
     */
    public function continues_word(string $previous_text, string $text): bool
    {
        $attaches = $this->boundary_judge?->attaches($previous_text, $text, HangulBoundaryJudge::STRICT_MARGIN);

        return $attaches ?? preg_match(self::CONTINUING_PARTICLE, $text) === 1;
    }

    /**
     * 이어 붙일 수 있는 모든 줄 경계를 미리 모아 형태소 분석을 한 번에 끝낸다.
     *
     * @param  array<int, array<string, mixed>>  $pages
     */
    public function prime(array $pages): void
    {
        if ($this->boundary_judge === null) {
            return;
        }

        $lines = array_merge([], ...array_map(fn (array $page): array => PdfHeaderFooterRemover::lines_of($page), $pages));
        $pairs = [];
        for ($index = 1; $index < count($lines); $index++) {
            $pairs[] = [$lines[$index - 1]['text'], $lines[$index]['text']];
        }

        $this->boundary_judge->prime($pairs);
    }
}
