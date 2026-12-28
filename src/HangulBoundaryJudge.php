<?php

namespace Drunkencure\Pdf2Html;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * 줄이 바뀌며 갈라진 두 한글 낱말 조각이 한 낱말인지 MeCab으로 판단한다.
 *
 * 앞줄의 마지막 어절과 다음 줄의 첫 어절을 붙인 글과 띄운 글을 각각 분석해,
 * 붙인 쪽의 분석 비용이 정해진 여유 이상 낮으면(더 자연스러운 한국어이면) 한 낱말로 본다.
 * 명사와 명사처럼 붙이든 띄우든 비용이 같은 경계는 붙인다고 하지 않는다.
 */
class HangulBoundaryJudge
{
    /** 띄어쓰기 판단에 쓰는 여유. 띄어쓰기 정답이 있는 경계 10만 개에서 붙인 판단의 98.7%가 맞았다. */
    public const SPACING_MARGIN = 500;

    /** 틀리면 문서 구조가 바뀌는 판단에 쓰는 여유. 같은 데이터에서 99.4%가 맞았다. */
    public const STRICT_MARGIN = 2000;

    /** @var array<string, int|null> 띄운 글의 비용에서 붙인 글의 비용을 뺀 값 */
    private array $cache = [];

    private ?bool $available = null;

    /**
     * @param  string  $binary  MeCab 실행 파일 이름이나 경로
     * @param  array<int, string>  $extra_args  사전 경로 등 MeCab에 더 넘길 인자
     */
    public function __construct(
        private string $binary = 'mecab',
        private array $extra_args = [],
    ) {}

    /**
     * 판단할 경계를 미리 모아 MeCab 실행 횟수를 줄인다.
     *
     * @param  array<int, array{0: string, 1: string}>  $pairs  [앞 조각, 뒤 조각]
     */
    public function prime(array $pairs): void
    {
        $words = [];
        foreach ($pairs as [$head, $tail]) {
            $key = $this->key($head, $tail);
            if ($key !== null && ! array_key_exists($key, $this->cache)) {
                $words[$key] = [$this->head_word($head), $this->tail_word($tail)];
            }
        }

        if ($words === []) {
            return;
        }

        $joined = $this->costs(array_map(static fn (array $pair): string => $pair[0].$pair[1], array_values($words)));
        $spaced = $joined === null ? null : $this->costs(array_map(static fn (array $pair): string => $pair[0].' '.$pair[1], array_values($words)));
        foreach (array_keys($words) as $index => $key) {
            $this->cache[$key] = $spaced === null ? null : $spaced[$index] - $joined[$index];
        }
    }

    /**
     * 앞 조각 끝 어절과 뒤 조각 첫 어절이 한 낱말로 이어지는지 판단한다. 판단할 수 없으면 null이다.
     */
    public function attaches(string $head, string $tail, int $margin = self::SPACING_MARGIN): ?bool
    {
        $key = $this->key($head, $tail);
        if ($key === null) {
            return null;
        }

        if (! array_key_exists($key, $this->cache)) {
            $this->prime([[$head, $tail]]);
        }

        $saving = $this->cache[$key] ?? null;

        return $saving === null ? null : $saving >= $margin;
    }

    private function key(string $head, string $tail): ?string
    {
        $head_word = $this->head_word($head);
        $tail_word = $this->tail_word($tail);

        return $head_word === '' || $tail_word === '' ? null : $head_word."\t".$tail_word;
    }

    /** 앞 조각의 마지막 어절. 문맥을 주려고 숫자·기호까지 함께 쓰되, 한글로 끝나야 한다. */
    private function head_word(string $text): string
    {
        return preg_match('/\S*\p{Hangul}$/u', $text, $match) === 1 ? $match[0] : '';
    }

    /** 뒤 조각의 첫 어절. 한글로 시작해야 한다. */
    private function tail_word(string $text): string
    {
        return preg_match('/^\p{Hangul}\S*/u', $text, $match) === 1 ? $match[0] : '';
    }

    /**
     * 한 줄에 하나씩 분석해 줄마다 가장 자연스러운 분석의 누적 비용을 구한다. MeCab을 쓸 수 없으면 null이다.
     *
     * @param  array<int, string>  $lines
     * @return array<int, int>|null
     */
    private function costs(array $lines): ?array
    {
        if ($this->available === false) {
            return null;
        }

        $command = [$this->binary];
        foreach ($this->extra_args as $argument) {
            if (is_string($argument) && trim($argument) !== '') {
                $command[] = trim($argument);
            }
        }
        // 형태소는 출력하지 않고, 문장 끝마다 누적 비용만 한 줄로 받는다.
        array_push($command, '--node-format=', '--unk-format=', '--eos-format=%pc\n');

        try {
            $process = new Process($command);
            $process->setInput(implode("\n", $lines)."\n");
            $process->setTimeout(60);
            $process->mustRun();
        } catch (Throwable) {
            $this->available = false;

            return null;
        }

        $costs = preg_split('/\R/u', trim($process->getOutput())) ?: [];
        if (count($costs) !== count($lines) || preg_grep('/^-?\d+$/', $costs) !== $costs) {
            return null;
        }

        $this->available = true;

        return array_map('intval', $costs);
    }
}
