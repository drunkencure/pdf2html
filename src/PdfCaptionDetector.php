<?php

namespace Drunkencure\Pdf2Html;

use Closure;

/**
 * 그림·표 곁의 어느 글이 설명인지 가려 figcaption이나 caption으로 묶는다.
 * 글의 위치로 보는 것(그림 위·아래·오른쪽)은 줄을 만들기 전에, 시작말로 보는 것은 HTML 문단이 만들어진 뒤에 부른다.
 */
class PdfCaptionDetector
{
    /** 그림을 가리키는 낱말 */
    private const FIGURE_WORDS = '그림|도표|Figure|Fig\.?';

    /** 그림이나 표를 가리키는 낱말 */
    private const TITLE_WORDS = self::FIGURE_WORDS.'|표|Table';

    /** 모두 대문자로 쓴 영어 제목의 낱말 */
    private const UPPERCASE_WORDS = 'TABLE|FIGURE|FIG\.?';

    /** "그림 1을 보면"처럼 조사가 이어지는 문장을 제외한다 */
    private const NO_PARTICLE = '(?!\s*(?:을|를|은|는|이|가|와|과|의|에|도)(?:\s|$|[,.]))';

    /** "그림 1", "[표2]"처럼 그림·표 이름으로 시작하는 제목 */
    private const NAMED_TITLE = '#^(?:\[|&lt;|\()?\s*(?:'.self::TITLE_WORDS.')\s*(?:\d++(?:\s*+(?:\]|&gt;|\)))?+|(?=\]|&gt;|\)))'.self::NO_PARTICLE.'#u';

    /** "그림 1.", "Table A-1:"처럼 번호 뒤에 마침표나 쌍점이 있는 제목 */
    private const NUMBERED_TITLE = '#^(?:'.self::TITLE_WORDS.'|'.self::UPPERCASE_WORDS.')\s*(?:[A-Z][-.]?)?(?:\d+|[IVXL]+)\s*[.:](?!\d)#u';

    /** "TABLE 5", "Table A-1", "Table IV" 꼴의 영어 제목 */
    private const ENGLISH_TITLE = '#^(?:(?:'.self::UPPERCASE_WORDS.')\s*\d+|(?:'.self::UPPERCASE_WORDS.'|Table|Figure|Fig\.?)\s*(?:[A-Z][-.]?\d+|[IVXL]+))(?![\p{L}\d])#u';

    /** 그림 설명으로 묶을 문단의 최대 글자 수 */
    private const CAPTION_MAX_LENGTH = 120;

    /** "그림 1."처럼 번호 뒤에 마침표나 쌍점이 있어 설명이 확실한 문단의 최대 글자 수 */
    private const NUMBERED_CAPTION_MAX_LENGTH = 700;

    /** 끝맺음 없는 캡션을 다음 문단과 이어 붙이려면 첫 부분이 줄이 꺾일 만큼 길어야 한다 */
    private const CAPTION_WRAP_MIN_LENGTH = 50;

    /** 그림·표 제목이나 출처 줄의 시작 */
    public const CAPTION_START = '#^\s*(?:\[|<|&lt;|\(|〈)?\s*(?:'.self::TITLE_WORDS.'|출처|자료)\s*(?:\d++(?:\s*+(?:[\]>)〉]|&gt;))?+|(?=\]|>|&gt;|\)|〉|:))'.self::NO_PARTICLE.'#u';

    /** 그림 경계 밖으로 이 이상 벗어난 줄은 그림 글자가 아닌 본문으로 본다(XML 좌표 단위) */
    public const FIGURE_EDGE_TOLERANCE = 4;

    /** 글과 나란히 놓인 그림으로 볼 그림 폭의 상한(쪽 폭 비율) */
    private const SIDE_FIGURE_MAX_WIDTH_RATIO = 0.6;

    /** 글 옆 그림 위에 놓인 설명의 시작 */
    private const SIDE_FIGURE_CAPTION_START = '#^\s*(?:'.self::FIGURE_WORDS.')\s*\d+'.self::NO_PARTICLE.'#u';

    /** 글 옆 그림 위에서 설명을 찾을 범위(줄 수) */
    private const SIDE_FIGURE_CAPTION_ROWS = 4;

    /** 그림과 그 오른쪽 설명 사이 빈틈의 상한(글자 높이 배수) */
    private const RIGHT_FIGURE_CAPTION_MAX_GAP = 4;

    /** 그림 아래 붙은 이름표로 볼 글 길이의 상한 */
    private const SIDE_FIGURE_LABEL_MAX_LENGTH = 30;

    /** 그림 아래에서 이름표를 찾을 범위(줄 수) */
    private const SIDE_FIGURE_LABEL_ROWS = 3;

    /** 이름표의 다음 줄로 이어 볼 줄 간격의 상한(글자 높이 배수) */
    private const SIDE_FIGURE_LABEL_LINE_GAP = 1.6;

    /** 그림·표 아래의 출처·주석 줄. "자료를 보면" 같은 문장은 제외한다. */
    private const CAPTION_NOTE_PATTERN = '/^(?:\(\s*)?(?:출처|자료|주)\s*[:：)\]]|^[※*]/u';

    private const CAPTION_NOTE_MAX_LENGTH = 300;

    /**
     * @param  Closure(array<int, array<string, mixed>>): array<int, array<int, array<string, mixed>>>  $group_rows  높이가 겹치는 글 조각을 줄로 묶는 함수
     */
    public function __construct(private Closure $group_rows) {}

    /**
     * 그림 아래·위·오른쪽에 놓인 설명을 그림으로 옮기고, 남은 글 조각을 함께 돌려준다.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    public function attach_beside(array $blocks, array $fragments, int $width, int $height): array
    {
        [$blocks, $fragments] = $this->beside_below($blocks, $fragments, $width, $height);
        [$blocks, $fragments] = $this->beside_above($blocks, $fragments, $width, $height);

        return $this->on_right($blocks, $fragments, $width, $height);
    }

    /**
     * 글과 나란히 놓인 좁은 그림 바로 아래, 그림 폭 안에 붙은 짧은 한 줄("대화창 5")은 그 그림의 설명이다.
     * 옆 단의 본문 줄과 높이가 겹쳐 본문에 끼어들지 않도록 그림 설명으로 옮긴다.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function beside_below(array $blocks, array $fragments, int $width, int $height): array
    {
        foreach ($blocks as &$block) {
            [$left, , $right, $bottom] = [$block['bounds'][0] * $width, $block['bounds'][1] * $height, $block['bounds'][2] * $width, $block['bounds'][3] * $height];
            if ($right - $left > $width * self::SIDE_FIGURE_MAX_WIDTH_RATIO) {
                continue;
            }

            $label = array_filter($fragments, static fn (array $fragment): bool => trim($fragment['text']) !== ''
                && $fragment['top'] >= $bottom - self::FIGURE_EDGE_TOLERANCE
                && $fragment['top'] <= $bottom + $fragment['height'] * self::SIDE_FIGURE_LABEL_ROWS
                && $fragment['left'] >= $left - self::FIGURE_EDGE_TOLERANCE
                && $fragment['right'] <= $right + self::FIGURE_EDGE_TOLERANCE);
            if ($label === []) {
                continue;
            }

            // 맨 윗줄부터, 같은 왼쪽에서 바로 이어지는 줄까지 설명으로 본다.
            uasort($label, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);
            $rows = [];
            foreach ($label as $key => $fragment) {
                $last = array_key_last($rows);
                if ($last === null || $fragment['top'] - $rows[$last]['top'] > self::FIGURE_EDGE_TOLERANCE) {
                    $rows[] = ['top' => $fragment['top'], 'fragments' => []];
                    $last = array_key_last($rows);
                }
                $rows[$last]['fragments'][$key] = $fragment;
            }
            $taken = [];
            $text = '';
            $previous = null;
            foreach ($rows as ['fragments' => $row]) {
                uasort($row, static fn (array $a, array $b): int => $a['left'] <=> $b['left']);
                $first = reset($row);
                if ($previous === null && $first['top'] > $bottom + $first['height']) {
                    break;
                }
                if ($previous !== null && ($first['top'] - $previous['top'] > $previous['height'] * self::SIDE_FIGURE_LABEL_LINE_GAP
                    || abs($first['left'] - $previous['left']) > self::FIGURE_EDGE_TOLERANCE)) {
                    break;
                }
                $row_text = $this->join_fragment_texts($row);
                if (mb_strlen($text.$row_text) > self::SIDE_FIGURE_LABEL_MAX_LENGTH * ($previous === null ? 1 : 2)) {
                    break;
                }
                $text = trim($text.' '.$row_text);
                $taken += $row;
                $previous = $first;
            }
            // "그림 3." 꼴은 굵은 글씨까지 살리는 기존 설명 처리(attach_paragraphs)에 맡긴다.
            if ($taken === [] || preg_match(self::CAPTION_START, $text) === 1) {
                continue;
            }
            $block['html'] = $this->add_caption($block['html'], htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $fragments = array_diff_key($fragments, $taken);
        }
        unset($block);

        return [$blocks, array_values($fragments)];
    }

    /**
     * 글과 나란히 놓인 좁은 그림 바로 위의 "그림 1 …" 줄은 그 그림의 설명이다.
     * 왼쪽 본문 줄과 높이가 겹쳐 문장에 섞이지 않도록 그림 설명으로 옮긴다. 왼쪽에 나란한 글이 없으면 섞일 일이 없으므로 그대로 둔다.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function beside_above(array $blocks, array $fragments, int $width, int $height): array
    {
        foreach ($blocks as &$block) {
            [$left, $top, $right] = [$block['bounds'][0] * $width, $block['bounds'][1] * $height, $block['bounds'][2] * $width];
            if ($right - $left > $width * self::SIDE_FIGURE_MAX_WIDTH_RATIO) {
                continue;
            }

            $above = array_filter($fragments, static fn (array $fragment): bool => trim($fragment['text']) !== ''
                && $top + self::FIGURE_EDGE_TOLERANCE >= $fragment['top'] + $fragment['height']
                && $fragment['top'] >= $top - $fragment['height'] * self::SIDE_FIGURE_CAPTION_ROWS
                && $fragment['left'] >= $left - $fragment['height']
                && $fragment['right'] <= $right + $fragment['height']);
            uasort($above, static fn (array $a, array $b): int => [$a['top'], $a['left']] <=> [$b['top'], $b['left']]);

            // "그림 1"로 시작하는 조각부터 그림 윗변까지 줄 간격이 벌어지지 않고 이어져야 설명이다.
            $taken = [];
            $previous = null;
            foreach ($above as $key => $fragment) {
                if ($previous !== null && $fragment['top'] - $previous['top'] > $previous['height'] * self::SIDE_FIGURE_LABEL_LINE_GAP) {
                    $taken = [];
                    $previous = null;
                }
                if ($previous === null && preg_match(self::SIDE_FIGURE_CAPTION_START, $fragment['text']) !== 1) {
                    continue;
                }
                $taken[$key] = $fragment;
                $previous = $fragment;
            }
            if ($taken === []) {
                continue;
            }

            $from = min(array_column($taken, 'top'));
            $to = max(array_map(static fn (array $fragment): int => $fragment['top'] + $fragment['height'], $taken));
            $has_text_beside = array_filter($fragments, static fn (array $fragment): bool => trim($fragment['text']) !== ''
                && $fragment['right'] < $left
                && $fragment['top'] < $to && $from < $fragment['top'] + $fragment['height']) !== [];
            if (! $has_text_beside) {
                continue;
            }

            $rows = array_map($this->join_fragment_texts(...), ($this->group_rows)(array_values($taken)));
            $block['html'] = $this->add_caption($block['html'], htmlspecialchars(implode(' ', $rows), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $fragments = array_diff_key($fragments, $taken);
            // 본문은 설명까지 피해 흐른다. 설명 바로 윗줄도 여백 때문에 일찍 줄을 바꾸므로 한 줄 높이만큼 더 올려 둔다.
            $block['wrap_top'] = $from - ($to - $from) / count($rows);
        }
        unset($block);

        return [$blocks, array_values($fragments)];
    }

    /**
     * 그림 오른쪽, 그림 높이 안에 본문보다 작은 글씨로 가지런히 놓인 줄들은 그 그림의 설명이다.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function on_right(array $blocks, array $fragments, int $width, int $height): array
    {
        $lengths = [];
        foreach ($fragments as $fragment) {
            $lengths[$fragment['size']] = ($lengths[$fragment['size']] ?? 0) + mb_strlen(trim($fragment['text']));
        }
        if ($lengths === []) {
            return [$blocks, $fragments];
        }
        $body_size = array_search(max($lengths), $lengths, true);

        foreach ($blocks as &$block) {
            if (str_contains($block['html'], '<figcaption>')) {
                continue;
            }
            [$top, $right, $bottom] = [$block['bounds'][1] * $height, $block['bounds'][2] * $width, $block['bounds'][3] * $height];

            $beside = array_filter($fragments, static fn (array $fragment): bool => trim($fragment['text']) !== ''
                && $fragment['left'] >= $right - self::FIGURE_EDGE_TOLERANCE
                && $fragment['top'] >= $top
                && $bottom + self::FIGURE_EDGE_TOLERANCE >= $fragment['top'] + $fragment['height']);
            uasort($beside, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);

            // 그림 곁에서 시작하고, 모두 작은 글씨이며, 같은 왼쪽에서 줄 간격이 고르게 이어질 때만 설명이다.
            $previous = null;
            $is_caption = $beside !== [];
            foreach ($beside as $fragment) {
                $is_caption = $is_caption && $fragment['size'] < $body_size && ($previous === null
                    ? $fragment['left'] - $right <= $fragment['height'] * self::RIGHT_FIGURE_CAPTION_MAX_GAP
                    : abs($fragment['left'] - $previous['left']) <= self::FIGURE_EDGE_TOLERANCE
                        && $fragment['top'] - $previous['top'] <= $previous['height'] * self::SIDE_FIGURE_LABEL_LINE_GAP);
                $previous = $fragment;
            }
            if (! $is_caption) {
                continue;
            }

            // 줄 끝 공백이 남는 문서는 공백 없이 끝난 줄이 낱말 중간에서 바뀐 것이다.
            $texts = array_column($beside, 'text');
            $keeps_space = array_filter($texts, static fn (string $text): bool => preg_match('/\s$/u', $text) === 1) !== [];
            $text = trim(preg_replace('/\s+/u', ' ', implode($keeps_space ? '' : ' ', $texts)) ?? '');
            // 빈 글은 설명이 아니고, "그림 3." 꼴은 글꼴까지 살리는 attach_paragraphs에 맡긴다.
            if ($text === '' || preg_match(self::CAPTION_START, $text) === 1) {
                continue;
            }
            $block['html'] = $this->add_caption($block['html'], htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $fragments = array_diff_key($fragments, $beside);
        }
        unset($block);

        return [$blocks, array_values($fragments)];
    }

    /**
     * 그림에는 figcaption, 표에는 caption을 넣는다. 아래쪽 설명이 이미 있는 그림이면 새 설명을 그 윗줄에 더한다.
     *
     * @param  string  $caption  설명의 HTML
     */
    private function add_caption(string $block, string $caption): string
    {
        if (str_contains($block, '<figcaption>')) {
            return str_replace('<figcaption>', "<figcaption>{$caption}<br>", $block);
        }
        if (str_starts_with($block, '<figure>')) {
            return str_replace('</figure>', "<figcaption>{$caption}</figcaption></figure>", $block);
        }

        return preg_replace_callback('#^<table[^>]*>#u', static fn (array $open): string => "{$open[0]}<caption>{$caption}</caption>", $block, 1) ?? $block;
    }

    /**
     * 한 줄의 조각들을 잇는다. 조각 사이가 실제로 떨어져 있을 때만 띄어 쓴다.
     *
     * @param  array<int, array<string, mixed>>  $row  왼쪽부터 정렬된 조각
     */
    private function join_fragment_texts(array $row): string
    {
        $text = '';
        $previous = null;
        foreach ($row as $fragment) {
            if ($previous !== null && $fragment['left'] - $previous['right'] > $fragment['height'] * 0.25) {
                $text .= ' ';
            }
            $text .= $fragment['text'];
            $previous = $fragment;
        }

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * 그림이나 표 바로 아래의 출처·주석 줄에 설명 class를 붙인다. 줄의 위치와 내용은 바꾸지 않는다.
     * 표의 caption에 넣으면 화면에서 표 위로 올라갈 수 있어 문단으로 둔다.
     *
     * @param  array<int, string>  $html  블록별 HTML
     * @return array<int, string>
     */
    public function mark_notes(array $html): array
    {
        $follows_figure = false;
        foreach ($html as $index => $block) {
            if (str_starts_with($block, '<figure') || str_starts_with($block, '<table')) {
                $follows_figure = true;

                continue;
            }

            $text = preg_match('#^<p(?: style="text-align: right;")?>#', $block) === 1 ? trim(html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_HTML5)) : '';
            $follows_figure = $follows_figure
                && mb_strlen($text) <= self::CAPTION_NOTE_MAX_LENGTH
                && preg_match(self::CAPTION_NOTE_PATTERN, $text) === 1;
            if ($follows_figure) {
                $html[$index] = '<p class="c-caption"'.substr($block, strlen('<p'));
            }
        }

        return $html;
    }

    /**
     * "<…>"처럼 홑화살괄호로 시작하는 짧은 제목이나 "TABLE 5", "Table A-1", "Table IV" 꼴의 영어 제목인지 본다.
     * 괄호 뒤에 글이 이어질 수 있으므로, 문장으로 끝난 것은 제외한다.
     */
    private static function is_marked_title(string $text): bool
    {
        if (preg_match(self::ENGLISH_TITLE, $text) === 1) {
            return true;
        }

        return preg_match('#^(?:&lt;.+?&gt;|〈.+?〉)#u', $text) === 1
            && preg_match('#(?:[.?!]|다|요)["”’)]?$#u', $text) !== 1;
    }

    /**
     * 그림이나 표 바로 앞이나 뒤에 붙은 "그림 1.", "[그림3]", "<표2. …>" 꼴의 한 문단을 설명으로 묶는다. 그림은 figcaption, 표는 caption이 된다.
     * 뒤쪽 문단을 먼저 보고, 없으면 앞쪽을 본다. 번호나 닫는 괄호가 없는 "그림으로 보면…" 같은 문장은 설명으로 보지 않는다.
     *
     * @param  array<int, string>  $html  블록별 HTML
     * @return array<int, string>
     */
    public function attach_paragraphs(array $html): array
    {
        $is_figure = static fn (?string $block): bool => $block !== null
            && ((str_starts_with($block, '<figure>') && ! str_contains($block, '<figcaption>')) || (str_starts_with($block, '<table') && ! str_contains($block, '<caption>')));
        $caption_of = static function (?string $block): ?string {
            if ($block === null || ! preg_match('#^<p>(.*)</p>$#su', $block, $match) || preg_match('#<(?!/?(?:strong|sup|a|em|u|span)\b)#u', $match[1])) {
                return null;
            }

            $text = trim(strip_tags($match[1]));
            if (preg_match(self::NAMED_TITLE, $text) !== 1 && ! self::is_marked_title($text)) {
                return null;
            }

            $is_numbered = preg_match(self::NUMBERED_TITLE, $text) === 1;

            return mb_strlen($text) <= ($is_numbered ? self::NUMBERED_CAPTION_MAX_LENGTH : self::CAPTION_MAX_LENGTH) ? trim($match[1]) : null;
        };
        $is_complete = static fn (string $caption): bool => preg_match('#[.)\]」”’!?]$#u', trim(strip_tags($caption))) === 1;

        $result = [];
        $skip = [];
        foreach ($html as $index => $block) {
            if (isset($skip[$index])) {
                continue;
            }

            if (! $is_figure($block)) {
                $result[] = $block;

                continue;
            }

            $caption = $caption_of($html[$index + 1] ?? null);
            // 괄호 제목과 "TABLE 5" 꼴은 대개 표 위에 놓인다. 표 뒤의 것이나, 뒤에 표·그림이 이어지는 것은 그쪽의 제목이다.
            if ($caption !== null && preg_match(self::NAMED_TITLE, trim(strip_tags($caption))) !== 1
                && (str_starts_with($block, '<table') || $is_figure($html[$index + 2] ?? null))) {
                $caption = null;
            }
            if ($caption !== null) {
                $skip[$index + 1] = true;
                // 캡션이 두 줄이라 문단이 둘로 나뉜 경우, 끝맺음이 없으면 다음 짧은 문단을 이어 붙인다.
                $rest = $html[$index + 2] ?? null;
                if (preg_match(self::NAMED_TITLE, trim(strip_tags($caption))) === 1 && ! $is_complete($caption) && mb_strlen(strip_tags($caption)) >= self::CAPTION_WRAP_MIN_LENGTH && $rest !== null && preg_match('#^<p>([^<]*)</p>$#u', $rest, $tail) && mb_strlen($tail[1]) <= self::CAPTION_MAX_LENGTH) {
                    $caption .= $tail[1];
                    $skip[$index + 2] = true;
                }
            } elseif (($previous = array_key_last($result)) !== null && ($caption = $caption_of($result[$previous])) !== null) {
                array_pop($result);
            }

            if ($caption === null) {
                $result[] = $block;
            } else {
                $result[] = $this->add_caption($block, $caption);
            }
        }

        return $result;
    }
}
