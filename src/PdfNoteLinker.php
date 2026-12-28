<?php

namespace Drunkencure\Pdf2Html;

/**
 * 본문의 각주 번호와 떼어 낸 각주를 서로 잇는 링크를 만들고, 각주 목록을 HTML로 쓴다.
 */
class PdfNoteLinker
{
    /**
     * @param  array<int, array<int, array<string, mixed>>>  $flows
     * @return array<int, string>
     */
    public function reference_labels(array $flows): array
    {
        $html = implode('', array_column(array_merge([], ...$flows), 'html'));
        preg_match_all('#<sup>(?:<strong>)?(\d+|[*†‡]+)#u', $html, $matches);

        return $matches[1];
    }

    /**
     * 본문에서 번호가 같은 위첨자를 찾아 각주와 서로 링크한다. 못 찾으면 그대로 둔다.
     * 별표는 위첨자가 아닌 본문 크기로 적는 문서가 있어, 위첨자가 없으면 본문의 별표도 찾는다.
     *
     * @param  array{html: string, label: string, linked: bool}  $footnote
     * @param  array<int, array{type: string, flows: array<int, array<int, array<string, mixed>>>}>  $regions
     */
    public function link_footnote(array &$footnote, int $number, array &$regions, string $type): void
    {
        if ($footnote['label'] === '') {
            return;
        }

        foreach ([false, true] as $allows_plain_asterisk) {
            if ($allows_plain_asterisk && ! str_starts_with($footnote['label'], '*')) {
                return;
            }

            foreach ($regions as &$region) {
                if ($region['type'] === 'table' && $type === 'body') {
                    $cell = ['html' => $region['html']];
                    if ($this->link_reference($footnote, $number, $cell, $allows_plain_asterisk)) {
                        $region['html'] = $cell['html'];

                        return;
                    }
                }

                if ($region['type'] !== $type) {
                    continue;
                }

                foreach ($region['flows'] as &$flow) {
                    foreach ($flow as &$line) {
                        if ($this->link_reference($footnote, $number, $line, $allows_plain_asterisk)) {
                            return;
                        }
                    }
                    unset($line);
                }
                unset($flow);
            }
            unset($region);
        }
    }

    /**
     * 후주 번호는 문서 순서대로 이어지므로 직전에 연결한 위치 뒤에서 같은 번호의 위첨자를 찾는다.
     *
     * @param  array{html: string, label: string, linked: bool}  $note
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array{0: int, 1: int, 2: int}  $cursor
     */
    public function link_endnote(array &$note, int $number, array &$blocks, array &$cursor): void
    {
        foreach ($blocks as $block_index => $block) {
            if ($block['type'] === 'table') {
                $position = [$block_index, 0, 0];
                $cell = ['html' => $block['html']];

                if ($position >= $cursor && $this->link_reference($note, $number, $cell)) {
                    $blocks[$block_index]['html'] = $cell['html'];
                    $cursor = $position;

                    return;
                }

                continue;
            }

            foreach ($block['flows'] as $flow_index => $flow) {
                foreach (array_keys($flow) as $line_index) {
                    $position = [$block_index, $flow_index, $line_index];
                    if ($position < $cursor) {
                        continue;
                    }

                    if ($this->link_reference($note, $number, $blocks[$block_index]['flows'][$flow_index][$line_index])) {
                        $cursor = $position;

                        return;
                    }
                }
            }
        }
    }

    /**
     * @param  array{html: string, label: string, linked: bool}  $footnote
     * @param  array<string, mixed>  $line
     */
    private function link_reference(array &$footnote, int $number, array &$line, bool $allows_plain_asterisk = false): bool
    {
        $label = preg_quote($footnote['label'], '#');
        $anchor = "<sup><a id=\"pdf-fnref-{$number}\" href=\"#pdf-fn-{$number}\">";

        if ($allows_plain_asterisk) {
            $linked_html = $this->link_plain_asterisk($line['html'], $footnote['label'], $anchor);
        } else {
            $linked_html = preg_replace(
                "#<sup>((?:<strong>)?){$label}([)）]?(?:</strong>)?)</sup>#u",
                "{$anchor}\${1}{$footnote['label']}\${2}</a></sup>",
                $line['html'],
                1,
                $count
            );
            $linked_html = $count === 1 ? $linked_html : null;
        }

        if ($linked_html === null) {
            return false;
        }

        $line['html'] = $linked_html;
        $footnote['html'] = preg_replace("#<[^>]*>(*SKIP)(*F)|{$label}#u", "<a href=\"#pdf-fnref-{$number}\">{$footnote['label']}</a>", $footnote['html'], 1);
        $footnote['linked'] = true;

        return true;
    }

    private function link_plain_asterisk(string $html, string $label, string $anchor): ?string
    {
        // 위첨자나 링크 안의 별표는 건너뛴다.
        $pattern = '#(<sup>.*?</sup>(*SKIP)(*F))|(?<![*＊])('.PdfLineBuilder::STAR_MARK.'?)'.preg_quote($label, '#').'(?![*＊])#u';
        if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        foreach ($matches[0] as $index => [$match, $offset]) {
            $is_separate_fragment = ($matches[2][$index][0] ?? '') !== '';

            // 줄 맨 앞의 별표는 따로 작게 쓴 것이 아니면 글머리표다.
            if (! $is_separate_fragment && trim(strip_tags(substr($html, 0, $offset))) === '') {
                continue;
            }

            if (! $is_separate_fragment && $this->is_masked_name($html, $offset, strlen($match))) {
                continue;
            }

            $head = substr($html, 0, $offset);
            // 따로 떨어진 별표는 앞말에 붙인다.
            $head = $is_separate_fragment ? rtrim($head) : $head;

            return $head."{$anchor}{$label}</a></sup>".substr($html, $offset + strlen($match));
        }

        return null;
    }

    /**
     * "홍*동", "가나*"처럼 한두 글자 뒤에 붙은 별표는 이름을 가린 것이다.
     */
    private function is_masked_name(string $html, int $offset, int $length): bool
    {
        if (preg_match('/(?<!\p{Hangul})(\p{Hangul}{1,2})$/u', substr($html, 0, $offset)) !== 1) {
            return false;
        }

        return preg_match('/^(?:\p{Hangul}|[\s·,)\]]|$)/u', substr($html, $offset + $length)) === 1;
    }

    /**
     * 서로 링크된 각주의 표시(*, †, i, 3 등)를 본문에 나오는 순서의 숫자로 바꾼다. 괄호 같은 둘레의 글자는 남긴다.
     * 짝을 찾지 못한 각주는 본문의 표시와 어긋나지 않도록 그대로 둔다. 링크의 id는 바꾸지 않는다.
     */
    public function renumber_note_links(string $html): string
    {
        preg_match_all('#<a id="pdf-fnref-(\d+)"#', $html, $matches);
        $order = array_flip($matches[1]);

        return (string) preg_replace_callback(
            '#(<a (?:id="pdf-fnref-(\d+)" href="\#pdf-fn-\d+"|href="\#pdf-fnref-(\d+)")>)(.*?)(</a>)#su',
            static function (array $link) use ($order): string {
                $number = $link[2] !== '' ? $link[2] : $link[3];
                $label = preg_replace('#<[^>]*>(*SKIP)(*F)|\d+|[*†‡]+|[ivxl]+#u', (string) ($order[$number] + 1), $link[4], 1);

                return $link[1].$label.$link[5];
            },
            $html
        );
    }

    /**
     * @param  array<int, array{html: string, label: string, linked: bool}>  $notes
     * @param  array<int, int>  $numbers
     * @return array<int, string>
     */
    public function render_notes(array $notes, array $numbers): array
    {
        return array_map(static function (int $number) use ($notes): string {
            $id = $notes[$number]['linked'] ? " id=\"pdf-fn-{$number}\"" : '';

            return "<p{$id}>{$notes[$number]['html']}</p>";
        }, $numbers);
    }

    /**
     * 장마다 번호를 1부터 다시 매기는 문서는 각주 목록에 같은 번호가 반복되므로, 번호가 다시 시작하는 묶음마다 그 장의 제목을 넣는다.
     * 묶음의 제목은 첫 각주를 참조한 자리 바로 앞의 큰 제목이다. 번호가 한 번도 다시 시작하지 않으면 그대로 둔다.
     *
     * @param  array<int, string>  $rendered  각주마다의 HTML
     * @param  array<int, array{html: string, label: string, linked: bool}>  $notes
     * @param  array<int, int>  $numbers
     * @param  array<int, string>  $body  각주 목록 앞의 블록별 HTML
     * @return array<int, string>
     */
    public function group_notes_by_chapter(array $rendered, array $notes, array $numbers, array $body): array
    {
        $groups = [];
        $previous = null;
        foreach (array_values($numbers) as $index => $number) {
            $label = preg_match('/^\d+$/D', $notes[$number]['label']) === 1 ? (int) $notes[$number]['label'] : null;
            if ($groups === [] || ($label !== null && $previous !== null && $label <= $previous)) {
                $groups[] = [];
            }
            $groups[array_key_last($groups)][$index] = $number;
            $previous = $label ?? $previous;
        }

        if (count($groups) < 2) {
            return $rendered;
        }

        $text = implode("\n", $body);
        preg_match_all('#<h2[^>]*>(.*?)</h2>#su', $text, $headings, PREG_OFFSET_CAPTURE);
        $result = [];
        $last_title = null;
        foreach ($groups as $group) {
            $title = null;
            foreach ($group as $number) {
                $position = strpos($text, "id=\"pdf-fnref-{$number}\"");
                if ($position === false) {
                    continue;
                }

                foreach ($headings[1] as [$heading, $offset]) {
                    // 제목에 달린 각주 번호는 빼고, "후주" 같은 주석 제목은 장 제목이 아니다.
                    $plain = trim(strip_tags(preg_replace('#<sup>.*?</sup>#su', '', $heading) ?? $heading));
                    if ($offset < $position && preg_match(PdfNoteExtractor::ENDNOTE_HEADING_PATTERN, $plain) !== 1) {
                        $title = $plain;
                    }
                }
                break;
            }

            if ($title !== null && $title !== $last_title) {
                $result[] = "<p><strong>{$title}</strong></p>";
                $last_title = $title;
            }
            array_push($result, ...array_values(array_intersect_key($rendered, $group)));
        }

        return $result;
    }
}
