<?php

namespace Drunkencure\Pdf2Html;

/**
 * 쪽마다 되풀이되는 머리말·꼬리말과 쪽 번호를 찾아 본문에서 뺀다.
 */
class PdfHeaderFooterRemover
{
    /** 페이지 위아래에서 머리말·꼬리말로 의심하는 영역의 비율 */
    private const MARGIN_RATIO = 0.13;

    /** 여러 페이지 중 이 비율 이상 반복되면 머리말·꼬리말로 본다 */
    private const REPEAT_RATIO = 0.3;

    /** 쪽 맨 윗줄이 머리말이려면 다음 줄과 떨어져야 하는 간격(글자 크기 대비) */
    private const RUNNING_HEAD_GAP_RATIO = 2.5;

    /** 같은 맨 윗줄이 이만큼의 쪽에서 나오면 머리말로 본다 */
    private const RUNNING_HEAD_MIN_PAGES = 3;

    /** 본문 크기이면서 이보다 긴 줄은 반복되어도 본문일 수 있으므로 지우지 않는다 */
    private const MAX_REPEATED_TEXT_LENGTH = 50;

    /** 반복되지 않아도 꼬리말로 볼 수 있는 가장자리 영역의 비율 */
    private const EDGE_RATIO = 0.12;

    /** 외따로 떨어진 줄로 보려면 이웃 줄과 글자 크기의 이 배수 이상 떨어져야 한다 */
    private const ISOLATED_GAP_RATIO = 1.8;

    private const MAX_ISOLATED_FOOTER_LENGTH = 120;

    private const ISOLATED_FOOTER_PATTERNS = [
        // 번호 | 제목, 제목 | 번호
        '/^\d{1,4}\s*[|•․]\s*\D/u',
        '/\D\s*[|•․]\s*\d{1,4}$/u',
        // 번호 연도 제목
        '/^\d{1,4}\s+(?:19|20)\d\d년?\s+\D/u',
        // 제목 번호. 번호나 별표로 시작하는 줄은 각주일 수 있어 제외하되, 날짜로 시작하는 머리말은 받는다.
        '/^(?:(?:19|20)\d\d년|(?![\d*†‡])).*[\p{Hangul}’”)\]>?!]\s+\d{1,4}$/u',
    ];

    /** 조판 프로그램이 남긴 인쇄 표식 */
    private const PRINT_MARK_PATTERN = '/\.ind[bd]\s+\d/i';

    private const PAGE_NUMBER_PATTERN = '/^(?:[-–—~<\[(]\s*)?(?:(?:page|p\.)\s*)?(?:\d{1,4}(?:\s*(?:\/|of)\s*\d{1,4})?|[ivx]{1,6})(?:\s*(?:쪽|페이지))?(?:\s*[-–—~>\])])?$/iu';

    /**
     * 페이지 위아래 여백에 있는 페이지 번호와, 같은 위치에 반복되는 문구를 제거한다.
     *
     * @param  array<int, array{height: int, flows: array<int, array<int, array<string, mixed>>>}>  $pages
     * @return array<int, array{height: int, flows: array<int, array<int, array<string, mixed>>>}>
     */
    public function remove(array $pages, int $body_size): array
    {
        $key_of = static function (array $line, int $height): ?string {
            $is_top = $line['top'] < $height * self::MARGIN_RATIO;
            $is_bottom = $line['top'] > $height * (1 - self::MARGIN_RATIO);
            if (! $is_top && ! $is_bottom) {
                return null;
            }

            return ($is_top ? 'top:' : 'bottom:').preg_replace('/\d+/u', '#', $line['text']);
        };

        // 글꼴 문제로 쪽 번호가 추출되지 않는 PDF가 있어, 구분선이 있는 꼬리말은 숫자를 빼고도 비교한다.
        $separated_key_of = static function (array $line, int $height) use ($key_of): ?string {
            $key = $key_of($line, $height);
            if ($key === null || ! str_contains($line['text'], '|') || preg_match('/\p{L}/u', $line['text']) !== 1) {
                return null;
            }

            return 'separated:'.preg_replace('/[#\s\x{FFFD}]+/u', '', $key);
        };

        $occurrences = [];
        foreach ($pages as $index => $page) {
            foreach (self::lines_of($page) as $line) {
                foreach ([$key_of($line, $page['height']), $separated_key_of($line, $page['height'])] as $key) {
                    if ($key !== null) {
                        $occurrences[$key][$index] = true;
                    }
                }
            }
        }

        $threshold = max(2, (int) ceil(count($pages) * self::REPEAT_RATIO));
        $running_heads = $this->running_heads($pages, $body_size);

        foreach ($pages as $index => &$page) {
            $running_head = $running_heads[$index] ?? null;
            $edge_tops = $this->isolated_edge_tops($page);

            foreach ($page['regions'] as &$region) {
                foreach ($region['flows'] as &$flow) {
                    $flow = array_values(array_filter($flow, function (array $line) use ($key_of, $separated_key_of, $page, $occurrences, $threshold, $body_size, $edge_tops, $running_head): bool {
                        if ($running_head !== null && [$line['top'], $line['left'], $line['text']] === $running_head) {
                            return false;
                        }

                        if ($this->is_isolated_footer($line, $page['height'], $body_size, $edge_tops)) {
                            return false;
                        }

                        $key = $key_of($line, $page['height']);
                        if ($key === null) {
                            return true;
                        }

                        // 쪽을 넘어온 문장 끝("다.")은 여러 쪽의 같은 자리에 우연히 겹칠 수 있다. 머리말은 마침표로 끝나지 않는다.
                        $may_be_body = (mb_strlen($line['text']) > self::MAX_REPEATED_TEXT_LENGTH
                            && $line['size'] > $body_size * PdfNoteExtractor::FOOTNOTE_SIZE_RATIO)
                            || preg_match('/^\p{Hangul}{1,4}[.!?]$/u', trim($line['text'])) === 1;

                        $separated_key = $separated_key_of($line, $page['height']);
                        $repeats = count($occurrences[$key]) >= $threshold
                            || ($separated_key !== null && count($occurrences[$separated_key]) >= $threshold);

                        return preg_match(self::PAGE_NUMBER_PATTERN, $line['text']) !== 1
                            && (! $repeats || $may_be_body);
                    }));
                }
                unset($flow);
            }
            unset($region);
        }
        unset($page);

        return $pages;
    }

    /**
     * 단행본의 장 제목 머리말은 그 장 안에서만 반복되어 전체 쪽 대비 비율로는 걸리지 않는다.
     * 쪽 맨 위에 본문보다 작은 글씨로 뚝 떨어져 놓인 줄이 여러 쪽에서 같은 글이면 머리말로 본다.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<int, array{0: int, 1: int, 2: string}> 쪽 번호마다 지울 줄의 [위, 왼쪽, 글]
     */
    private function running_heads(array $pages, int $body_size): array
    {
        $candidates = [];
        foreach ($pages as $index => $page) {
            $lines = self::lines_of($page);
            usort($lines, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);
            $first = $lines[0] ?? null;
            if ($first === null || $first['top'] >= $page['height'] * self::MARGIN_RATIO || $first['size'] >= $body_size
                || (isset($lines[1]) && $lines[1]['top'] - $first['top'] < $first['size'] * self::RUNNING_HEAD_GAP_RATIO)) {
                continue;
            }

            $candidates[preg_replace('/[\d\s]+/u', '', $first['text'])][$index] = [$first['top'], $first['left'], $first['text']];
        }

        $heads = [];
        foreach ($candidates as $text => $found) {
            if ($text !== '' && count($found) >= self::RUNNING_HEAD_MIN_PAGES) {
                $heads += $found;
            }
        }

        return $heads;
    }

    /**
     * 페이지의 맨 위와 맨 아래 줄 중, 다른 글과 멀리 떨어진 줄의 위치를 구한다.
     *
     * @param  array{regions: array<int, array{flows: array<int, mixed>}>}  $page
     * @return array<int, int>
     */
    private function isolated_edge_tops(array $page): array
    {
        // 인쇄 표식은 어차피 지우는 줄이다. 함께 세면 그 위의 꼬리말이 맨 끝 줄로 보이지 않는다.
        $lines = array_values(array_filter(self::lines_of($page), static fn (array $line): bool => preg_match(self::PRINT_MARK_PATTERN, $line['text']) !== 1));
        usort($lines, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);

        $tops = [];
        foreach ([$lines, array_reverse($lines)] as $ordered) {
            if (count($ordered) > 1
                && abs($ordered[1]['top'] - $ordered[0]['top']) >= $ordered[0]['size'] * self::ISOLATED_GAP_RATIO) {
                $tops[] = $ordered[0]['top'];
            }
        }

        return $tops;
    }

    /**
     * 쪽수가 적은 문서는 반복 여부를 알 수 없으므로 위치, 크기, 모양을 모두 확인한다.
     *
     * @param  array<string, mixed>  $line
     * @param  array<int, int>  $edge_tops
     */
    private function is_isolated_footer(array $line, int $page_height, int $body_size, array $edge_tops): bool
    {
        $is_at_edge = $line['top'] < $page_height * self::EDGE_RATIO || $line['top'] > $page_height * (1 - self::EDGE_RATIO);
        if (! $is_at_edge) {
            return false;
        }

        if (preg_match(self::PRINT_MARK_PATTERN, $line['text']) === 1) {
            return true;
        }

        if ($line['size'] >= $body_size || ! in_array($line['top'], $edge_tops, true)
            || mb_strlen($line['text']) > self::MAX_ISOLATED_FOOTER_LENGTH) {
            return false;
        }

        foreach (self::ISOLATED_FOOTER_PATTERNS as $pattern) {
            if (preg_match($pattern, $line['text']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function is_in_margin(array $line, int $page_height): bool
    {
        return $line['top'] < $page_height * self::MARGIN_RATIO
            || $line['top'] > $page_height * (1 - self::MARGIN_RATIO);
    }

    /**
     * @param  array{regions: array<int, array{flows: array<int, mixed>}>}  $page
     * @return array<int, array<string, mixed>>
     */
    public static function lines_of(array $page): array
    {
        return array_merge([], ...array_merge([], ...array_column($page['regions'], 'flows')));
    }
}
