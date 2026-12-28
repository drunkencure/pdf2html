<?php

namespace Drunkencure\Pdf2Html;

/**
 * 본문에서 각주·미주·출처 줄을 찾아 떼어 낸다.
 */
class PdfNoteExtractor
{
    /** 본문 글자 크기 대비 이 비율 이하면 각주 글씨로 본다 */
    public const FOOTNOTE_SIZE_RATIO = 0.9;

    /** 문서의 출처를 밝히는 번호 없는 각주 */
    public const SOURCE_NOTE_PATTERN = '/^\s*(?:출처|번역|원문)\s*[:：]/u';

    public const ENDNOTE_HEADING_PATTERN = '/^[\[<〈]?\s*(후주|미주)\s*[\]>〉]?$/u';

    private const ENDNOTE_MARKER_PATTERN = '/^(\d{1,3}|[ivxl]{1,6}|\*+)(?:\s*[).）]|(?=\s))/u';

    /** 한 쪽에 참조 없는 별표 줄이 이만큼 많으면 각주가 아니라 목록으로 본다 */
    private const ASTERISK_LIST_SIZE = 5;

    private const FOOTNOTE_MARKER_PATTERN = '/^(?!\d{1,4}\s*\|)(?:\d{1,3}\s*[).）]?(?=\s|\p{L})|[*†‡]+|주\s*\d+)/u';

    private const FULLWIDTH_MARKER_PATTERN = '/^\d{1,3}\s*）/u';

    public function __construct(private PdfLineJoiner $line_joiner) {}

    /**
     * "후주" 제목 아래의 줄은 모두 문서 전체의 주석이므로 본문과 각주를 처리하기 전에 떼어 낸다.
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @return array{0: array<int, array<string, mixed>>, 1: string, 2: array<int, array{html: string, label: string, linked: bool}>}
     */
    public function extract_endnotes(array $pages, bool $keeps_trailing_space): array
    {
        $original_pages = $pages;
        $title = '';
        $heading_size = 0;
        $section = [];

        foreach ($pages as &$page) {
            foreach ($page['regions'] as &$region) {
                foreach ($region['flows'] as &$flow) {
                    $start = $title === '' ? null : 0;
                    foreach ($flow as $index => $line) {
                        if ($start === null && preg_match(self::ENDNOTE_HEADING_PATTERN, $line['text'], $matches) === 1) {
                            $title = $matches[1];
                            $heading_size = $line['size'];
                            $start = $index;
                        }
                    }

                    if ($start === null) {
                        continue;
                    }

                    $removed = array_splice($flow, $start);
                    if ($removed !== [] && preg_match(self::ENDNOTE_HEADING_PATTERN, $removed[0]['text']) === 1) {
                        array_shift($removed);
                    }

                    // 배경 글씨처럼 제목보다 훨씬 큰 글자는 주석이 아니다.
                    $removed = array_values(array_filter($removed, static fn (array $line): bool => $line['size'] <= $heading_size));
                    if ($removed !== []) {
                        $section[] = $removed;
                    }
                }
                unset($flow);
            }
            unset($region);
        }
        unset($page);

        if ($section === [] || preg_match(self::ENDNOTE_MARKER_PATTERN, $section[0][0]['text']) !== 1) {
            return [$original_pages, '', []];
        }

        $notes = [];
        $previous = null;
        foreach ($section as $lines) {
            // 쪽마다 좌우 여백이 다를 수 있어 번호의 기준 위치는 묶음별로 구한다.
            $marker_left = min(array_column($lines, 'left'));

            foreach ($lines as $line) {
                $starts_note = $line['left'] <= $marker_left + $line['size'] * 0.5
                    && preg_match(self::ENDNOTE_MARKER_PATTERN, $line['text'], $matches) === 1;

                if ($starts_note) {
                    $notes[] = ['html' => $line['html'], 'label' => $matches[1], 'linked' => false];
                } else {
                    $last = array_key_last($notes);
                    $notes[$last]['html'] = $this->line_joiner->join($notes[$last]['html'], $line['html'], $previous, $line, $keeps_trailing_space);
                }
                $previous = $line;
            }
        }

        return [$pages, $title, $notes];
    }

    /**
     * 흐름 끝에 이어지는 작은 글씨 중, 각주 번호로 시작하는 줄부터를 각주로 분리한다.
     * 앞 페이지에 각주가 있었다면 번호 없이 시작하는 부분은 그 각주의 연속일 수 있다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array{page: int, line: array<string, mixed>, marker_left: int}|null  $continued
     * @param  array<int, string>  $reference_labels  이 페이지의 위첨자 번호
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    public function split_footnotes(array $lines, float $min_top, int $body_size, ?array $continued, array $reference_labels, bool $keeps_trailing_space): array
    {
        $start = $this->trailing_start($lines, $min_top, $body_size * self::FOOTNOTE_SIZE_RATIO);
        // 들여 쓴 번호는 각주 내용의 일부일 수 있지만, 본문에 같은 위첨자가 있으면 새 각주다.
        $is_marker = fn (array $line, ?int $marker_left): bool => preg_match(self::FOOTNOTE_MARKER_PATTERN, $line['text']) === 1
            && ($marker_left === null
                || $line['left'] <= $marker_left + $line['size'] * 0.5
                || in_array($this->footnote_label($line['text']), $reference_labels, true));

        $start = $this->widen_to_slightly_small_notes($lines, $start, $min_top, $body_size, $continued, $reference_labels, $is_marker);

        $start = $this->skip_small_quotation($lines, $start, $body_size, $reference_labels, $is_marker);

        if ($start === count($lines)) {
            return [$lines, []];
        }

        // 이어지는 각주는 글자 크기가 같고, 본문과 간격이 떨어져 있어야 한다. 쪽 아래의 그림 제목은 각주가 아니다.
        $is_continuation = $continued !== null
            && preg_match(PdfCaptionDetector::CAPTION_START, $lines[$start]['text']) !== 1
            && abs($lines[$start]['size'] - $continued['line']['size']) <= 1
            && ($start === 0 || $lines[$start]['top'] - $lines[$start - 1]['top'] > $body_size * 2.3)
            && ! $is_marker($lines[$start], $continued['marker_left']);

        $marker_left = $is_continuation ? $continued['marker_left'] : null;

        if (! $is_continuation) {
            while ($start < count($lines) && ! $is_marker($lines[$start], null)) {
                $start++;
            }
        }

        $notes = [];
        $first_text = $is_continuation ? '' : ($lines[$start]['text'] ?? '');
        $uses_fullwidth_paren = preg_match(self::FULLWIDTH_MARKER_PATTERN, $first_text) === 1;

        foreach (array_slice($lines, $start) as $line) {
            // "1）" 형식의 각주에서는 "1시"처럼 괄호 없는 숫자로 시작하는 줄은 내용의 일부다.
            $starts_note = $is_marker($line, $marker_left)
                && (! $uses_fullwidth_paren || preg_match(self::FULLWIDTH_MARKER_PATTERN, $line['text']) === 1);

            if ($starts_note || $notes === []) {
                $marker_left = $starts_note ? $line['left'] : $marker_left;
                $notes[] = [
                    'html' => $line['html'],
                    'continuation' => ! $starts_note,
                    'first' => $line,
                    'line' => $line,
                    'marker_left' => $marker_left,
                ];

                continue;
            }

            $last = array_key_last($notes);
            $notes[$last]['html'] = $this->line_joiner->join($notes[$last]['html'], $line['html'], $notes[$last]['line'], $line, $keeps_trailing_space);
            $notes[$last]['line'] = $line;
        }

        // 각주는 본문보다 작다. 윗줄까지 같은 크기이고 가리키는 위첨자도 없으면, 작은 글씨 본문에 있는 번호 목록이다.
        $is_small_list = ! $is_continuation && $notes !== [] && $start > 0
            && $lines[$start - 1]['size'] === $lines[$start]['size']
            // "1)" 모양은 위첨자를 못 찾아도 각주로 쓰는 일이 많다.
            && preg_match('/^\s*\d{1,3}\s*[)）]/u', $notes[0]['first']['text']) !== 1
            && array_intersect(array_map(fn (array $note): string => $this->footnote_label($note['first']['text']), $notes), $reference_labels) === [];

        if ($is_small_list || $this->is_asterisk_list($notes, $reference_labels, $lines, $start)) {
            return [$lines, []];
        }

        return [array_slice($lines, 0, $start), $notes];
    }

    /**
     * 각주 구분선 아래에서 번호 있는 각주보다 앞에 있는 작은 글씨를 떼어 낸다.
     * 앞 쪽의 각주가 이어지는 경우가 있어, 그때는 출처로 시작하는 줄만 떼어 낸다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    public function split_unnumbered_notes(array $lines, float $rule_top, int $body_size, bool $may_continue): array
    {
        $start = count($lines);
        while ($start > 0 && $lines[$start - 1]['top'] > $rule_top && $lines[$start - 1]['size'] < $body_size) {
            $start--;
        }

        // 각주는 구분선 바로 밑에서 시작한다. 멀리 떨어진 글 위의 선은 띠나 장식의 테두리다.
        if ($start === count($lines) || $lines[$start]['top'] - $rule_top > $body_size * 3 || ($may_continue && preg_match(self::SOURCE_NOTE_PATTERN, $lines[$start]['text']) !== 1)) {
            return [$lines, []];
        }

        return [array_slice($lines, 0, $start), array_slice($lines, $start)];
    }

    /**
     * 번호 없는 각주의 줄을 글 단위로 잇는다. 출처나 번역 표시로 시작하는 줄은 새 글이다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array{text: string, html: string}>
     */
    public function join_unnumbered_notes(array $lines, bool $keeps_trailing_space): array
    {
        $entries = [];
        $previous = null;
        foreach ($lines as $line) {
            if ($previous === null || preg_match(self::SOURCE_NOTE_PATTERN, $line['text']) === 1) {
                $entries[] = ['text' => $line['text'], 'html' => $line['html']];
            } else {
                $last = array_key_last($entries);
                $entries[$last]['html'] = $this->line_joiner->join($entries[$last]['html'], $line['html'], $previous, $line, $keeps_trailing_space);
            }
            $previous = $line;
        }

        return $entries;
    }

    /** 항목 제목이 "출처"이므로 글 맨 앞의 "출처:"는 뺀다. 표시만 있는 글은 그대로 둔다. */
    public function strip_source_label(string $html): string
    {
        $stripped = preg_replace('#^((?:\s|<[^>]*>)*)출처((?:\s|<[^>]*>)*)[:：]\s*#u', '$1$2', $html) ?? $html;
        $stripped = trim(preg_replace('#<(strong|em|span|u)\b[^>]*>\s*</\1>#u', '', $stripped) ?? $stripped);

        return trim(strip_tags($stripped)) === '' ? $html : $stripped;
    }

    public function footnote_label(string $text): string
    {
        return preg_match('/^(?:주\s*)?(\d+|[*†‡]+)/u', $text, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * 참고 문헌처럼 별표를 글머리표로 쓴 목록은 본문에 그대로 둔다.
     *
     * @param  array<int, array<string, mixed>>  $notes
     * @param  array<int, string>  $reference_labels
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function is_asterisk_list(array $notes, array $reference_labels, array $lines, int $start): bool
    {
        if (in_array('*', $reference_labels, true)) {
            return false;
        }

        foreach ($notes as $note) {
            if ($this->footnote_label($note['first']['text']) !== '*') {
                return false;
            }
        }

        $item_count = count($notes);
        foreach (array_slice($lines, 0, $start) as $line) {
            if (str_starts_with($line['text'], '*')) {
                $item_count++;
            } elseif (str_contains($line['text'], '*')) {
                // 문장 속에 별표가 있으면 각주를 가리키는 표시일 수 있다.
                return false;
            }
        }

        return $item_count >= self::ASTERISK_LIST_SIZE;
    }

    /**
     * 흐름 끝에서부터 지정한 크기 이하의 글씨가 이어지는 첫 위치를 찾는다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function trailing_start(array $lines, float $min_top, float $max_size): int
    {
        $start = count($lines);
        while ($start > 0
            && $lines[$start - 1]['size'] <= $max_size
            && $lines[$start - 1]['top'] > $min_top) {
            $start--;
        }

        return $start;
    }

    /**
     * 각주 글씨가 본문보다 조금만 작은 문서도 있다. 인용문 등을 각주로 오해하지 않도록
     * 같은 번호의 위첨자가 있거나, 그런 각주가 다음 페이지로 이어질 때만 범위를 넓힌다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>|null  $continued
     * @param  array<int, string>  $reference_labels
     */
    private function widen_to_slightly_small_notes(array $lines, int $start, float $min_top, int $body_size, ?array $continued, array $reference_labels, callable $is_marker): int
    {
        $max_strict_size = $body_size * self::FOOTNOTE_SIZE_RATIO;
        $wide_start = $this->trailing_start($lines, $min_top, $body_size - 1);
        if ($wide_start >= $start) {
            return $start;
        }

        $continues_slightly_small_note = $continued !== null
            && $continued['line']['size'] > $max_strict_size
            && $lines[$wide_start]['size'] === $continued['line']['size']
            && ($wide_start === 0 || $lines[$wide_start]['top'] - $lines[$wide_start - 1]['top'] > $body_size * 2.3);
        if ($continues_slightly_small_note) {
            return $wide_start;
        }

        for ($i = $wide_start; $i < count($lines); $i++) {
            // 각주 중간의 주소처럼 글자가 조금 큰 줄에서 끊기면, 그 앞의 각주는 크기가 작아도 함께 넓혀야 한다.
            if (($lines[$i]['size'] > $max_strict_size || $i < $start)
                && $is_marker($lines[$i], null)
                // 본문의 위첨자는 전각 숫자("１９")이고 각주는 반각인 문서가 있다.
                && in_array(mb_convert_kana($this->footnote_label($lines[$i]['text']), 'n'), array_map(fn (string $label): string => mb_convert_kana($label, 'n'), $reference_labels), true)) {
                return $i;
            }
        }

        return $start;
    }

    /**
     * 본문보다 작은 인용문이나 번호 목록이 각주 바로 위에 있으면 함께 각주로 잡힌다.
     * 아래쪽이 더 작은 글씨로 뚝 떨어져 있고 이 쪽의 위첨자 번호로 시작하면 거기부터가 각주다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, string>  $reference_labels
     */
    private function skip_small_quotation(array $lines, int $start, int $body_size, array $reference_labels, callable $is_marker): int
    {
        for ($i = count($lines) - 1; $i > $start; $i--) {
            if ($lines[$i - 1]['size'] - $lines[$i]['size'] >= 2
                && $lines[$i]['top'] - $lines[$i - 1]['top'] > $body_size * 2.3
                && $is_marker($lines[$i], null)
                && in_array($this->footnote_label($lines[$i]['text']), $reference_labels, true)) {
                return $i;
            }
        }

        return $start;
    }
}
