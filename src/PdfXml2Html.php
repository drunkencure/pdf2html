<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;
use DOMNode;
use RuntimeException;

/**
 * `pdftohtml -xml` 결과의 좌표와 글자 크기를 이용해 읽기 좋은 HTML을 만든다.
 *
 * PDF에는 문단, 머리말, 각주 같은 정보가 없으므로 모두 규칙으로 추정한다.
 * 처리 순서: 행 구성(단 구분) → 머리말·꼬리말 제거 → 각주 분리 → 문단 병합
 */
class PdfXml2Html
{
    /** 그림 때문에 끊긴 문장이 이어지는 첫 줄에 잠시 붙여 두는 표시(사용자 정의 영역 문자) */
    private const CONTINUATION_MARK = "\u{E000}";

    /** 앞뒤 줄 간격보다 이만큼 넓어야 문단 나눔으로 본다 */
    /** 내어쓰기로 볼 들여쓰기 폭의 상한(글자 크기 배수). 이보다 깊으면 가운데 맞춘 제목 줄일 수 있다 */
    private const HANGING_INDENT_MAX = 3.0;

    /** 그림·표 위에서 제목으로 보고 건너뛰는 최대 줄 수 */
    private const TITLE_LINES_MAX = 2;

    /** 줄 끝과 오른쪽 표·그림 사이가 이 글자 수 안이면 그 때문에 줄을 바꾼 것으로 본다 */
    private const OBSTACLE_GAP_MAX = 2.5;

    /** 대괄호 꼬리표로 시작한 문단에 허용하는 내어쓰기 */
    private const LABEL_HANGING_INDENT_MAX = 5.0;

    private const BRACKET_LABEL_PATTERN = '/^\[[^\]\d][^\]]{0,8}\]/u';

    /** 크기가 섞인 줄을 이어 볼 때 허용하는 줄 간격(문서 줄 간격 배수) */
    private const MIXED_SIZE_PITCH_RATIO = 1.3;

    private const LOCAL_PITCH_RATIO = 1.2;

    /** 두 문장 이상이 든 제목으로 남길 수 있는 최대 글자 수 */
    private const SENTENCES_HEADING_MAX_LENGTH = 60;

    /** 잇따른 문장형 제목으로 세는 최소 글자 수 */
    private const SENTENCE_HEADING_MIN_LENGTH = 25;

    /** 문장형 제목이 이만큼 잇따르면 본문으로 본다 */
    private const SENTENCE_HEADING_MIN_RUN = 3;

    /** 3단 판단에서 빼는 위아래 영역의 비율 */
    private const THREE_COLUMN_EDGE_RATIO = 0.07;

    /** 3단의 단 사이 최소 간격과 단마다의 최소 줄 수 */
    private const THREE_COLUMN_MIN_GUTTER = 8;

    private const THREE_COLUMN_MIN_ROWS = 12;

    /** 글자 크기 대비 줄 간격이 이보다 넓으면 새 항목이고, 이런 간격이 이 비율 이상인 단만 간격으로 나눈다 */
    private const ENTRY_GAP_RATIO = 1.5;

    private const ENTRY_SPACED_SHARE = 0.2;

    /** 벌어진 줄이 이보다 많으면 줄 간격이 원래 넓은 글이라 항목 구분으로 보지 않는다 */
    private const ENTRY_SPACED_MAX_SHARE = 0.9;

    /** 좁은 단으로 보려면 오른쪽 끝이 나란해야 하는 이웃 줄 수 */
    private const LOCAL_COLUMN_MIN_ALIGNED = 2;

    /** 여백 칸을 찾을 때 필요한 최소 글 조각 수, 여백 칸의 최소 줄 수, 본문과 여백 칸 사이 빈 띠의 최소 폭 */
    private const MARGIN_MIN_FRAGMENTS = 20;

    private const MARGIN_MIN_ROWS = 3;

    private const MARGIN_GUTTER = 10;

    /** 여백 칸의 평소 줄 간격보다 이만큼 넓게 떨어지면 다른 메모로 나눈다 */
    private const MARGIN_NOTE_GAP_RATIO = 1.25;

    /** 워드 메모처럼 번호를 달고 시작하는 여백 글의 첫머리 */
    private const MARGIN_NOTE_START = '/^\s*(?:메모|주석|댓글|Comment(?:ed)?)\s*(?:\[|\d)/u';

    /** 본문 글자 크기 대비 이 비율 이상이면 큰 제목(h2), 중제목(h3)으로 본다 */
    private const TITLE_SIZE_RATIO = 1.4;

    private const SUBTITLE_SIZE_RATIO = 1.15;

    /** 큰 글씨라도 이보다 길면 제목이 아닌 문단으로 본다 */
    private const MAX_HEADING_LENGTH = 120;

    /** 줄 끝 공백을 믿을 수 있는 문서인지 판단하는 최소 비율 */
    private const TRAILING_SPACE_RATIO = 0.15;

    private const BOLD_FONT_PATTERN = '/bold|black|heavy|demi|[-_](?:bd|eb|sb)(?![a-z])/i';

    private const SERIF_FONT_PATTERN = '/Mj|(?i:myeongjo|myungjo|batang)|명조|바탕/u';

    private const GOTHIC_FONT_PATTERN = '/GO(?![a-z])|(?i:gothic|gulim|dotum)|고딕|돋움/u';

    /** 단 폭에서 왼쪽이 이 비율 이상 비어 있어야 오른쪽 정렬로 본다 */
    private const RIGHT_ALIGNED_INDENT_RATIO = 0.45;

    private const MAX_RIGHT_ALIGNED_LENGTH = 60;

    /** 한 쪽에 같은 긴 줄이 이만큼 겹치면 화면에서 잘린 복사본이 있다고 본다 */
    private const HIDDEN_LAYER_DUPLICATES = 10;

    private const MAX_ALT_LENGTH = 300;

    /** 모든 색 성분이 이 이하이면 검정 계열, 이 이상이면 흰색 계열 글자다 */
    private const DARK_TEXT_LEVEL = 0x40;

    private const WHITE_TEXT_LEVEL = 0xE0;

    /**
     * 글꼴 이름으로 고딕과 명조를 가린다. "sans serif"가 있어 고딕을 먼저 본다.
     * (?-i:...) 안은 한글 글꼴의 약자와 짧은 제품명이라 다른 낱말에 섞이지 않게 대소문자를 구별한다.
     * YD…GO는 윤고딕, Jg는 중고딕, gtr은 고딕, kan은 견고딕이다.
     */
    private const SANS_FONT_NAMES = '/sans|gothic|godic|gulim|dotum|malgun|arial|helvetica|verdana|tahoma|calibri|roboto|nanumbarun|nanumsquare|pretendard'
        .'|segoe|myriad|futura|gotham|univers|montserrat|grotesk|trebuchet|bahnschrift|meiryo|aptos|paperlogy|s-coredream|freesentation'
        .'|simhei|zenhei|jhenghei|yahei|sdgtneo|sdgyeokdong|koreangd|ydvcstre|haansomang|haanyhead'
        .'|(?-i:YD[A-Z]{0,3}GO|KozGo|RixGo|SandJg|H2gtr|H2hdr|HYkan|HYwul|DIN(?![A-Z])|DINPro|Din(?:med|reg|lig|bol)|Lato|Inter(?![a-z])|SUIT)'
        .'|고딕|굴림|돋움/iu';

    /** Mj는 명조, Sm·Tm·Km은 신명조·태명조·견명조다 */
    private const SERIF_FONT_NAMES = '/serif|myeongjo|myungjo|batang|gungsuh|times|mincho|georgia|garamond|cambria|palatino|antiqua|minion|simsun|songti'
        .'|constantia|didot|baskerville|bodoni|kepler|mingliu|adobesong|kozmin|hci-poppy'
        .'|(?-i:Mj|H2mj|HYmj|Sand(?:Sm|Tm|Km))'
        .'|명조|바탕|궁서/iu';

    /** 본문에 가장 많이 쓴 글꼴 계열. 결과 전체에 한 번 적고, 다른 계열의 글자만 따로 표시한다 */
    private ?string $body_font_family = null;

    private const LIST_MARKER_PATTERN = '/^(?:[•▪■□◆◇○●◦▶▷※❍]|[-–—─·]\s|[①-⑳㉠-㉻]|\*|\d{1,3}(?:-\d{1,3})*[.)]\s|[가나다라마바사아자차카타파하][.)]\s|\(\d{1,3}\)|\([가-하]\)|\[\d{1,3}\]|제\s*\d+\s*[편장절관조](?:\s|\(|의))/u';

    private PdfLineJoiner $line_joiner;

    private PdfNoteExtractor $note_extractor;

    private PdfNoteLinker $note_linker;

    /**
     * @param  HangulBoundaryJudge|null  $boundary_judge  줄 경계의 한글 낱말이 이어지는지 판단한다. 없으면 줄 끝 공백과 조사 목록만 본다
     * @param  bool  $renumber_footnotes  각주와 후주의 표시를 본문에 나오는 순서의 숫자로 바꾼다
     */
    public function __construct(?HangulBoundaryJudge $boundary_judge = null, private bool $renumber_footnotes = false)
    {
        $this->line_joiner = new PdfLineJoiner($boundary_judge);
        $this->note_extractor = new PdfNoteExtractor($this->line_joiner);
        $this->note_linker = new PdfNoteLinker;
    }

    /**
     * @param  PdfPageHints  $hints  페이지를 SVG로 그려 찾은 박스·표·그림·글리프 정보. 없으면 XML만으로 변환한다
     */
    public function convert(string $xml, PdfPageHints $hints = new PdfPageHints): string
    {
        $pages = $this->parse_pages($xml, $hints);
        $body_size = $this->detect_body_size($pages);
        $pages = (new PdfHeaderFooterRemover)->remove($pages, $body_size);
        $keeps_trailing_space = $this->keeps_trailing_space($pages);
        if (! $keeps_trailing_space) {
            $this->line_joiner->prime($pages);
        }
        [$pages, $endnote_title, $endnotes] = $this->note_extractor->extract_endnotes($pages, $keeps_trailing_space);

        // 각주는 번호별로 한곳에 모으고, 본문과 박스는 자기 각주의 번호만 가진다.
        $notes = [];
        $body_note_numbers = [];
        $blocks = [];
        $last_notes = ['body' => null, 'box' => null];
        $sources = [];
        $plain_notes = [];

        foreach ($pages as $page_index => $page) {
            $reference_labels = [
                'body' => $this->note_linker->reference_labels($this->flows_of($page['regions'], 'body')),
                'box' => $this->note_linker->reference_labels($this->flows_of($page['regions'], 'box')),
            ];
            $regions = [];
            $page_note_numbers = ['body' => [], 'box' => []];

            foreach ($page['regions'] as $region) {
                $type = $region['type'];
                // 박스 안의 각주는 박스 중간부터 시작할 수 있다.
                $min_top = $region['box'] === null
                    ? $page['height'] * 0.5
                    : $page['height'] * ($region['box'][1] + ($region['box'][3] - $region['box'][1]) * 0.25);
                $flows = [];
                $numbers = [];

                foreach ($region['flows'] as $flow) {
                    $last_note = $last_notes[$type];
                    $continued = $last_note !== null && $last_note['page'] === $page_index - 1 ? $last_note : null;
                    [$body_lines, $flow_notes] = $this->note_extractor->split_footnotes($flow, $min_top, $body_size, $continued, $reference_labels[$type], $keeps_trailing_space);
                    $rule = $region['box'] === null ? ($hints->footnote_rules[$page_index] ?? null) : null;
                    if ($rule !== null) {
                        [$body_lines, $unnumbered] = $this->note_extractor->split_unnumbered_notes($body_lines, $rule * $page['height'], $body_size, $continued !== null);
                        foreach ($this->note_extractor->join_unnumbered_notes($unnumbered, $keeps_trailing_space) as $entry) {
                            if (preg_match(PdfNoteExtractor::SOURCE_NOTE_PATTERN, $entry['text']) === 1) {
                                $sources[] = $this->note_extractor->strip_source_label($entry['html']);
                            } else {
                                $plain_notes[] = $entry['html'];
                            }
                        }
                    }

                    if ($body_lines !== []) {
                        $flows[] = $body_lines;
                    }

                    foreach ($flow_notes as $note) {
                        if ($note['continuation']) {
                            $number = $last_note['number'];
                            $notes[$number]['html'] = $this->line_joiner->join($notes[$number]['html'], $note['html'], $last_note['line'], $note['first'], $keeps_trailing_space);
                        } else {
                            $number = count($notes) + 1;
                            $notes[$number] = [
                                'html' => $note['html'],
                                'label' => $this->note_extractor->footnote_label($note['first']['text']),
                                'linked' => false,
                            ];
                            $numbers[] = $number;
                            $page_note_numbers[$type][] = $number;
                        }
                        $last_notes[$type] = ['number' => $number, 'page' => $page_index, 'line' => $note['line'], 'marker_left' => $note['marker_left']];
                    }
                }

                $regions[] = ['type' => $type, 'flows' => $flows, 'numbers' => $numbers, 'html' => $region['html'] ?? '', 'margin' => $region['margin'] ?? false,
                    'columns' => $region['columns'] ?? [], 'box' => $region['box']];
            }

            // 각주 번호는 페이지마다, 박스마다 다시 시작할 수 있으므로 같은 페이지의 같은 영역에서 짝을 찾는다.
            foreach ($page_note_numbers as $type => $numbers) {
                foreach ($numbers as $number) {
                    $this->note_linker->link_footnote($notes[$number], $number, $regions, $type);
                }
            }

            foreach ($regions as $region) {
                if ($region['type'] === 'body') {
                    array_push($body_note_numbers, ...$region['numbers']);
                }

                if (in_array($region['type'], ['table', 'figure'], true)) {
                    $last = array_key_last($blocks);
                    if ($last !== null && $blocks[$last]['page'] === $page_index - 1 && (new PdfTableRenderer)->continues($blocks[$last], $region)) {
                        $blocks[$last]['html'] = (new PdfTableRenderer)->append($blocks[$last]['html'], $region['html']);
                        $blocks[$last]['box'] = $region['box'];
                        $blocks[$last]['page'] = $page_index;

                        continue;
                    }

                    $blocks[] = [...$region, 'numbers' => [], 'page' => $page_index];

                    continue;
                }

                if ($region['flows'] === [] && ($region['type'] === 'body' || $region['numbers'] === [])) {
                    continue;
                }

                // 앞 페이지의 박스 뒤에 다른 본문 없이 박스가 나오면 같은 박스가 이어지는 것이다.
                $last = array_key_last($blocks);
                if ($region['type'] === 'box' && ! $region['margin'] && $last !== null
                    && $blocks[$last]['type'] === 'box' && ! $blocks[$last]['margin'] && $blocks[$last]['page'] === $page_index - 1) {
                    array_push($blocks[$last]['flows'], ...$region['flows']);
                    array_push($blocks[$last]['numbers'], ...$region['numbers']);
                    $blocks[$last]['page'] = $page_index;
                } else {
                    $blocks[] = [...$region, 'page' => $page_index];
                }
            }
        }

        $endnote_numbers = [];
        $cursor = [0, 0, 0];
        foreach ($endnotes as $endnote) {
            $number = count($notes) + 1;
            $notes[$number] = $endnote;
            $endnote_numbers[] = $number;
            $this->note_linker->link_endnote($notes[$number], $number, $blocks, $cursor);
        }

        $sections = ['각주' => $body_note_numbers];
        if ($endnote_numbers !== []) {
            $sections[$endnote_title] = $endnote_numbers;
        }

        $html = $this->render($blocks, $notes, $sections, $body_size, $keeps_trailing_space, $sources, $plain_notes);
        if ($this->renumber_footnotes) {
            $html = $this->note_linker->renumber_note_links($html);
        }

        return $this->body_font_family === null || $html === ''
            ? $html
            : "<div style=\"font-family: {$this->body_font_family}\">\n{$html}\n</div>";
    }

    /**
     * @param  array<int, array{type: string, flows: array<int, mixed>}>  $regions
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function flows_of(array $regions, string $type): array
    {
        $matched = array_filter($regions, static fn (array $region): bool => $region['type'] === $type);
        $flows = array_merge([], ...array_column($matched, 'flows'));

        // 표 칸 안의 위첨자도 본문의 참조다. 표 전체를 한 줄로 보고 번호를 센다.
        if ($type === 'body') {
            foreach ($regions as $region) {
                if ($region['type'] === 'table') {
                    $flows[] = [['html' => $region['html']]];
                }
            }
        }

        return $flows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<int, array{html: string, label: string, linked: bool}>  $notes
     * @param  array<string, array<int, int>>  $sections  문서 끝에 모을 주석 제목과 번호
     */
    private function render(array $blocks, array $notes, array $sections, int $body_size, bool $keeps_trailing_space, array $sources = [], array $plain_notes = []): string
    {
        $line_pitch = $this->detect_line_pitch(array_merge([], ...array_column($blocks, 'flows')));
        $html = [];
        $body_flows = [];
        $held = [];
        $open = null;
        $open_text = '';
        $open_right = 0;
        $open_is_weak = null;
        $flush_body = function () use (&$html, &$body_flows, &$held, &$open, $body_size, $line_pitch, $keeps_trailing_space): void {
            // 문장 중간에 끼어든 그림과 표는 이어진 문장이 끝나는 문단 뒤에 놓는다.
            // 이어질 줄이 새 문단으로 시작했다면 문장이 이어진 것이 아니므로 그림을 원래대로 그 문단 앞에 둔다.
            $mark = '/'.self::CONTINUATION_MARK.'(\d+)'.self::CONTINUATION_MARK.'/u';
            // 붙잡아 둔 것은 그림·표 HTML이거나, 그림과 함께 둘 제목 줄의 흐름이다.
            $release = function (array $items) use (&$html, $body_size, $line_pitch, $keeps_trailing_space): void {
                foreach ($items as $item) {
                    array_push($html, ...(is_string($item) ? [$item] : $this->build_paragraphs([$item], $body_size, $line_pitch, $keeps_trailing_space)));
                }
            };
            foreach ($this->build_paragraphs($body_flows, $body_size, $line_pitch, $keeps_trailing_space) as $paragraph) {
                preg_match_all($mark, $paragraph, $marks);
                $starts_with_mark = preg_match('/^<[^>]+>(?:<strong>)?'.self::CONTINUATION_MARK.'/u', $paragraph) === 1;
                if ($starts_with_mark) {
                    $release($held[(int) $marks[1][0]]);
                    unset($held[(int) $marks[1][0]]);
                }
                $html[] = preg_replace($mark, '', $paragraph) ?? $paragraph;
                foreach ($marks[1] as $id) {
                    if (isset($held[(int) $id])) {
                        $release($held[(int) $id]);
                        unset($held[(int) $id]);
                    }
                }
            }
            foreach ($held as $items) {
                $release($items);
            }
            $body_flows = [];
            $held = [];
            $open = null;
        };

        foreach ($blocks as $position => $block) {
            if ($block['type'] === 'body') {
                foreach ($block['flows'] as $flow) {
                    if ($open === null) {
                        $body_flows[] = $flow;

                        continue;
                    }

                    // 그림 제목이나 범례처럼 문장의 뒷부분이 아닌 줄은 그림과 함께 둔다.
                    $start = $this->continuation_start($flow, $body_size, $open_right);
                    $leading = array_slice($flow, 0, $start ?? count($flow));
                    // 떼어 낸 짧은 줄만으로 폭을 재면 모두 꽉 찬 줄로 보여 서로 붙으므로, 원래 흐름의 오른쪽 끝을 넘긴다.
                    if ($leading !== []) {
                        $leading[0]['flow_right'] = max(array_column($flow, 'right'));
                    }
                    if ($leading !== []) {
                        $held[$open][] = $leading;
                    }
                    if ($start === null) {
                        continue;
                    }

                    $flow = array_slice($flow, $start);
                    // 짧은 줄에서 끊긴 경우는 앞말에 붙는 말로 시작해 문장의 뒷부분임이 분명할 때만 잇는다. 아니면 그림을 제자리에 둔다.
                    if ($open_is_weak !== null) {
                        if ($open_is_weak === 'weak' && ! $this->line_joiner->continues_word($open_text, $flow[0]['text'] ?? '')) {
                            // 잇지 않기로 했으니 붙잡아 둔 순서 그대로 되돌린다. 제목 줄은 다시 본문 흐름에 넣어 정렬 정보를 살린다.
                            $items = $held[$open];
                            unset($held[$open]);
                            $flush_body();
                            foreach ($items as $item) {
                                if (is_string($item)) {
                                    $flush_body();
                                    $html[] = $item;
                                } else {
                                    $body_flows[] = $item;
                                }
                            }
                            $body_flows[] = $flow;

                            continue;
                        }
                        $flow[0]['joins_previous'] = true;
                    }
                    $flow[0]['html'] = self::CONTINUATION_MARK.$open.self::CONTINUATION_MARK.$flow[0]['html'];
                    $body_flows[] = $flow;
                    $open = null;
                }

                continue;
            }

            if (in_array($block['type'], ['table', 'figure'], true)) {
                $block_html = [$block['html']];
            } else {
                $block_html = ['<div class="c-framed-box">', ...$this->build_paragraphs($block['flows'], $body_size, $line_pitch, $keeps_trailing_space)];
                if ($block['numbers'] !== []) {
                    array_push($block_html, '<hr>', ...$this->note_linker->render_notes($notes, $block['numbers']));
                }
                $block_html[] = '</div>';
            }

            // 앞 문장이 끝나지 않았으면 그림·표·박스를 잠시 두고, 다음 본문의 첫 줄에 표시를 달아 문장을 잇는다.
            // 그림·표 위의 제목 줄은 그림에 딸린 것이므로, 그 위에서 문장이 끊겼는지 본다.
            $titles = [];
            // 닫는 괄호 뒤는 다음 본문이 인용 조사로 시작하는 것을 확인한 때만 끊긴 문장으로 본다.
            // 떼어 낸 제목 줄을 잃지 않도록, 끊긴 문장인지는 떼어 내기 전에 확정한다.
            $sentence_cut = function (array $flows) use ($body_size, $blocks, $position): ?string {
                $cut = $this->sentence_cut($flows, $body_size);

                return $cut === 'closed' && ! $this->is_followed_by_quote_particle($blocks, $position) ? null : $cut;
            };
            $cut = $open === null ? $sentence_cut($body_flows) : null;
            if ($open === null && $cut === null && in_array($block['type'], ['table', 'figure'], true)) {
                [$kept, $peeled] = $this->peel_titles($body_flows);
                $cut = $peeled === [] ? null : $sentence_cut($kept);
                if ($cut !== null) {
                    [$body_flows, $titles] = [$kept, $peeled];
                }
            }
            if ($open !== null || $cut !== null) {
                if ($open === null) {
                    $open = count($held) === 0 ? 0 : max(array_keys($held)) + 1;
                    $open_right = max(array_column(end($body_flows), 'right'));
                    $last_flow = end($body_flows);
                    $open_text = (string) (end($last_flow)['text'] ?? '');
                    $open_is_weak = $cut === 'full' ? null : $cut;
                    $held[$open] = $titles;
                }
                array_push($held[$open], ...$block_html);

                continue;
            }

            $flush_body();
            array_push($html, ...$block_html);
        }
        $flush_body();
        $html = $this->caption_detector()->attach_paragraphs($html);
        $html = $this->caption_detector()->mark_notes($html);

        if ($sources !== []) {
            array_push($html, '<hr>', '<p><strong>출처</strong></p>', ...array_map(static fn (string $source): string => "<p>{$source}</p>", $sources));
        }

        foreach ($sections as $title => $numbers) {
            // 번호 없는 각주는 각주 목록의 맨 앞에 둔다.
            $unnumbered = $title === '각주' ? array_map(static fn (string $note): string => "<p>{$note}</p>", $plain_notes) : [];
            if ($numbers === [] && $unnumbered === []) {
                continue;
            }

            $html[] = '<hr>';
            $html[] = "<p><strong>{$title}</strong></p>";
            array_push($html, ...$unnumbered);
            if ($numbers !== []) {
                array_push($html, ...$this->note_linker->group_notes_by_chapter($this->note_linker->render_notes($notes, $numbers), $notes, $numbers, $html));
            }
        }

        $html = str_replace(PdfLineBuilder::STAR_MARK, '', implode("\n", $html));

        // 줄이나 글꼴 조각이 나뉘며 끊긴 굵은 글씨를 합친다.
        $html = PdfTextStyler::merge_tags($html);

        return $this->link_urls($html);
    }

    /**
     * 글 속의 http(s) 주소를 링크로 바꾼다. 이미 링크 안에 있는 글은 건드리지 않고,
     * 주소 끝에 붙은 문장 부호와 닫는 괄호(여는 괄호가 없는 것)는 링크에서 뺀다.
     */
    private function link_urls(string $html): string
    {
        $in_link = false;
        $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $index => $part) {
            if (str_starts_with($part, '<')) {
                $in_link = preg_match('#^<a[\s>]#i', $part) === 1 ? true : ($in_link && ! str_starts_with(strtolower($part), '</a'));

                continue;
            }

            if ($in_link || ! str_contains($part, 'http')) {
                continue;
            }

            $parts[$index] = preg_replace_callback('#https?://[\x21\x23-\x3b\x3d\x3f-\x7e]+#', function (array $match): string {
                $url = $match[0];
                $trail = '';
                // 이스케이프된 따옴표·꺾쇠로 끝나는 주소는 그 앞까지만 주소다.
                while (preg_match('/(?:&quot;|&#0?39;|&gt;|&lt;|[.,;:!?\x{2019}\x{201D}\'\]\x{FF09}])$|\)$/u', $url, $end) === 1) {
                    if ($end[0] === ')' && substr_count($url, '(') >= substr_count($url, ')')) {
                        break;
                    }
                    $trail = $end[0].$trail;
                    $url = substr($url, 0, -strlen($end[0]));
                }

                return preg_match('#^https?://[^/.\s]+\.[^\s]#u', $url) === 1
                    ? "<a href=\"{$url}\">{$url}</a>{$trail}"
                    : $match[0];
            }, $part) ?? $part;
        }

        return implode('', $parts);
    }

    /**
     * @return array<int, array{height: int, regions: array<int, array<string, mixed>>}>
     */
    private function parse_pages(string $xml, PdfPageHints $hints): array
    {
        $document = $this->load_document($xml);

        (new PdfTextCleaner)->clean($document, $hints);
        $emphasis_fonts = $this->detect_emphasis_fonts($document);
        $font_sizes = [];
        $pages = [];
        $font_colors = $this->detect_font_colors($document);
        [$font_families, $this->body_font_family] = $this->detect_font_families($document);

        foreach ($document->getElementsByTagName('page') as $page) {
            foreach ($page->getElementsByTagName('fontspec') as $font) {
                $font_sizes[$font->getAttribute('id')] = (int) $font->getAttribute('size');
            }

            $fragments = [];
            foreach ($page->getElementsByTagName('text') as $node) {
                $fragment = $this->parse_fragment($node, $font_sizes, $emphasis_fonts);
                if ($fragment !== null) {
                    $family = $font_families[$node->getAttribute('font')] ?? null;
                    $style = array_filter([
                        'color' => $font_colors[$node->getAttribute('font')] ?? null,
                        'family' => $family === $this->body_font_family ? null : $family,
                    ]);
                    if ($style !== []) {
                        $fragment['runs'] = array_map(static fn (array $run): array => [...$run, ...$style], $fragment['runs']);
                    }
                    $fragments[] = $fragment;

                    continue;
                }

                // 공백만 있는 조각은 버리되, 앞 조각 뒤에 공백이 있었다는 사실은 남긴다.
                $last = array_key_last($fragments);
                if ($last !== null && $node->textContent !== ''
                    && abs((int) $node->getAttribute('top') - $fragments[$last]['top']) < $fragments[$last]['height']) {
                    $fragments[$last]['space_after'] = true;
                }
            }

            $width = (int) $page->getAttribute('width');
            $height = (int) $page->getAttribute('height');
            if (isset($hints->decorations[count($pages)])) {
                $fragments = (new PdfTextStyler)->apply($fragments, $hints->decorations[count($pages)], $hints->tables[count($pages)] ?? [], $width, $height);
            }
            $pages[] = [
                'height' => $height,
                'regions' => $this->build_regions($fragments, $width, $height, $hints->boxes[count($pages)] ?? [], $hints->tables[count($pages)] ?? [], $hints->figures[count($pages)] ?? []),
            ];
        }

        return $pages;
    }

    /**
     * @param  array<string, int>  $font_sizes
     * @param  array<string, true>  $emphasis_fonts
     * @return array<string, mixed>|null
     */
    private function parse_fragment(DOMElement $node, array $font_sizes, array $emphasis_fonts): ?array
    {
        $text = $node->textContent;
        if (trim($text) === '') {
            return null;
        }

        $height = (int) $node->getAttribute('height');

        return [
            'top' => (int) $node->getAttribute('top'),
            'left' => (int) $node->getAttribute('left'),
            'right' => (int) $node->getAttribute('left') + (int) $node->getAttribute('width'),
            'height' => $height,
            'size' => $font_sizes[$node->getAttribute('font')] ?? $height,
            'text' => $text,
            'space_after' => false,
            'runs' => $this->parse_runs($node, isset($emphasis_fonts[$node->getAttribute('font')])),
        ];
    }

    private function load_document(string $xml): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            throw new RuntimeException('PDF 변환 XML을 해석할 수 없습니다.');
        }

        return $document;
    }

    /**
     * 화면에서 잘려 보이지 않는 복사본이 겹친 문서인지 확인한다.
     * 해당하는 문서는 실제로 그려진 글리프 위치를 함께 넘겨야 보이는 글자만 남길 수 있다.
     *
     * @return array<int, int> 겹침이 확인되면 전체 페이지의 순번, 아니면 빈 목록
     */
    public function pages_with_hidden_layers(string $xml): array
    {
        $document = $this->load_document($xml);
        (new PdfTextCleaner)->remove_off_page_text($document);
        $pages = iterator_to_array($document->getElementsByTagName('page'));

        foreach ($pages as $page) {
            $positions = [];
            foreach ($page->getElementsByTagName('text') as $node) {
                $text = trim($node->textContent);
                // 목차의 점선처럼 같은 기호가 반복되는 줄은 제외한다.
                if (mb_strlen($text) >= PdfTextCleaner::HIDDEN_LAYER_LINE_LENGTH && preg_match('/\p{L}/u', $text) === 1) {
                    $positions[$text][$node->getAttribute('top').','.$node->getAttribute('left')] = true;
                }
            }

            if (count(array_filter($positions, static fn (array $found): bool => count($found) > 1)) >= self::HIDDEN_LAYER_DUPLICATES) {
                return array_keys($pages);
            }
        }

        return [];
    }

    /**
     * 가장 많은 글자에 쓰인 색을 기본색으로 보고, 다른 색을 쓰는 글꼴만 고른다.
     * 기본색이 어두우면 검정에 가까운 다른 색은 같은 색으로 본다. 흰색 글자는 바탕이 없으면 보이지 않아 색을 옮기지 않는다.
     *
     * @return array<string, string> 글꼴 ID => #rrggbb
     */
    private function detect_font_colors(DOMDocument $document): array
    {
        $colors = [];
        foreach ($document->getElementsByTagName('fontspec') as $font) {
            if (preg_match('/^#[0-9a-f]{6}$/i', $font->getAttribute('color')) === 1) {
                $colors[$font->getAttribute('id')] = strtolower($font->getAttribute('color'));
            }
        }

        $lengths = [];
        foreach ($document->getElementsByTagName('text') as $node) {
            $color = $colors[$node->getAttribute('font')] ?? null;
            if ($color !== null) {
                $lengths[$color] = ($lengths[$color] ?? 0) + mb_strlen(trim($node->textContent));
            }
        }
        arsort($lengths);
        $body = (string) (array_key_first($lengths) ?? '#000000');
        $channels = static fn (string $color): array => array_map('hexdec', str_split(substr($color, 1), 2));
        $is_dark = static fn (string $color): bool => max($channels($color)) <= self::DARK_TEXT_LEVEL;

        return array_filter($colors, static fn (string $color): bool => $color !== $body
            && ! ($is_dark($body) && $is_dark($color))
            && min($channels($color)) < self::WHITE_TEXT_LEVEL);
    }

    /**
     * 글꼴 이름으로 명조(serif)와 고딕(sans-serif)을 가린다. 이름으로 알 수 없는 글꼴은 목록에 넣지 않는다.
     * 본문 계열은 가장 많은 글자에 쓰인 것이며, 그것이 알 수 없는 글꼴이면 null이다.
     *
     * @return array{0: array<string, string>, 1: string|null} [글꼴 ID => 계열, 본문 계열]
     */
    private function detect_font_families(DOMDocument $document): array
    {
        $families = [];
        foreach ($document->getElementsByTagName('fontspec') as $font) {
            $name = preg_replace('/^[A-Z]{6}\+/', '', $font->getAttribute('family')) ?? '';
            $family = match (true) {
                preg_match(self::SANS_FONT_NAMES, $name) === 1 => 'sans-serif',
                preg_match(self::SERIF_FONT_NAMES, $name) === 1 => 'serif',
                default => null,
            };
            if ($family !== null) {
                $families[$font->getAttribute('id')] = $family;
            }
        }

        $lengths = [];
        foreach ($document->getElementsByTagName('text') as $node) {
            $family = $families[$node->getAttribute('font')] ?? '';
            $lengths[$family] = ($lengths[$family] ?? 0) + mb_strlen(trim($node->textContent));
        }
        arsort($lengths);

        return [$families, ((string) array_key_first($lengths)) ?: null];
    }

    /**
     * PDF에는 굵기 정보가 없는 경우가 많아, 본문 글꼴과 크기가 같은 굵은 계열 글꼴을 강조로 본다.
     *
     * @return array<string, true> 강조 글꼴의 ID 목록
     */
    private function detect_emphasis_fonts(DOMDocument $document): array
    {
        $fonts = [];
        foreach ($document->getElementsByTagName('fontspec') as $font) {
            $fonts[$font->getAttribute('id')] = [
                'size' => (int) $font->getAttribute('size'),
                'family' => preg_replace('/^[A-Z]{6}\+/', '', $font->getAttribute('family')),
                'length' => 0,
            ];
        }

        foreach ($document->getElementsByTagName('text') as $node) {
            if (isset($fonts[$node->getAttribute('font')])) {
                $fonts[$node->getAttribute('font')]['length'] += mb_strlen($node->textContent);
            }
        }

        if ($fonts === []) {
            return [];
        }

        $body = array_reduce($fonts, static fn (?array $best, array $font): array => $best === null || $font['length'] > $best['length'] ? $font : $best);

        $emphasis = array_filter($fonts, static function (array $font) use ($body): bool {
            if (abs($font['size'] - $body['size']) > 1 || $font['family'] === $body['family']) {
                return false;
            }

            $has_bold_name = preg_match(self::BOLD_FONT_PATTERN, $font['family']) === 1
                && preg_match(self::BOLD_FONT_PATTERN, $body['family']) !== 1;

            // 국내 출판물은 명조 본문에서 고딕으로 바꿔 강조하는 경우가 많다.
            $is_gothic_in_serif = preg_match(self::SERIF_FONT_PATTERN, $body['family']) === 1
                && preg_match(self::GOTHIC_FONT_PATTERN, $font['family']) === 1;

            return $has_bold_name || $is_gothic_in_serif;
        });

        return array_fill_keys(array_keys($emphasis), true);
    }

    /**
     * 표와 박스 안팎을 나눠 위에서 아래 순서의 영역을 만든다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $boxes
     * @param  array<int, array<string, mixed>>  $tables
     * @param  array<int, array{box: array<int, float>, src: string, vector?: bool}>  $figures
     * @return array<int, array<string, mixed>>
     */
    private function build_regions(array $fragments, int $width, int $height, array $boxes, array $tables = [], array $figures = []): array
    {
        $blocks = [];
        $table_bounds = [];
        // 도형으로 그린 그래프 영역 안에 통째로 들어 있는 표는 그래프의 눈금선이 표로 읽힌 것이므로 표가 아니라 그림으로 남긴다.
        // 표를 이미지로 넣은 PDF의 그림에는 적용하지 않는다.
        $graph_boxes = array_column(array_filter($figures, static fn (array $figure): bool => $figure['vector'] ?? false), 'box');
        $tables = array_values(array_filter($tables, fn (array $table): bool => ! $this->is_inside_any($table['box'], $graph_boxes)));
        foreach ($tables as $table) {
            // 글자가 모자라 표가 되지 못한 격자는 그대로 두고, 표가 된 영역만 박스에서 뺀다.
            $html = (new PdfTableRenderer)->render($table, $this->fragments_inside($fragments, $table['box'], $width, $height), $width, $height);
            if ($html !== null) {
                $blocks[] = ['kind' => 'table', 'bounds' => $table['box'], 'html' => $html, 'columns' => (new PdfTableRenderer)->column_positions($table)];
                $table_bounds[] = $table['box'];
            }
        }

        $boxes = array_values(array_filter($boxes, fn (array $box): bool => ! $this->overlaps_any($box, $table_bounds)));
        [$figure_blocks, $boxes] = $this->build_figure_blocks($figures, $boxes, $table_bounds, $fragments, $width, $height);
        [$figure_blocks, $fragments] = $this->caption_detector()->attach_beside($figure_blocks, $fragments, $width, $height);
        array_push($blocks, ...$figure_blocks);
        $fragments = $this->mark_beside_figures($fragments, $figure_blocks, $width, $height);
        // 지금까지의 블록은 표와 그림뿐이다. 글은 이것들의 왼쪽에서 줄을 바꿔 흐른다.
        $fragments = $this->mark_obstacles_on_right($fragments, $blocks, $width, $height);

        foreach ($boxes as $box) {
            $blocks[] = ['kind' => 'box', 'bounds' => $box];
        }
        usort($blocks, static fn (array $a, array $b): int => $a['bounds'][1] <=> $b['bounds'][1]);

        // 색인 같은 3단 쪽의 셋째 단은 여백 메모가 아니다.
        [$fragments, $margin_groups] = $this->three_column_gutters($fragments, $width, $height) === null
            ? $this->split_margin_column($fragments, $blocks, $width, $height)
            : [$fragments, []];

        $regions = [];
        foreach ($blocks as $block) {
            [$left, $top, $right, $bottom] = [$block['bounds'][0] * $width, $block['bounds'][1] * $height, $block['bounds'][2] * $width, $block['bounds'][3] * $height];
            $inside = [];
            $above = [];
            $rest = [];
            foreach ($fragments as $fragment) {
                $x = ($fragment['left'] + $fragment['right']) / 2;
                $y = $fragment['top'] + $fragment['height'] / 2;

                $is_inside = $x >= $left && $x <= $right && $y >= $top && $y <= $bottom;
                // 그림 경계에 걸쳐 일부만 들어온 줄은 그림 글자가 아니라 그림 옆 본문이므로 본문에 남긴다.
                $crosses_edge = $block['kind'] === 'figure' && $is_inside
                    && ($fragment['top'] < $top - PdfCaptionDetector::FIGURE_EDGE_TOLERANCE || $bottom + PdfCaptionDetector::FIGURE_EDGE_TOLERANCE < $fragment['top'] + $fragment['height']);

                if ($is_inside && ! $crosses_edge) {
                    $inside[] = $fragment;
                } elseif (($y < $top && ! $this->starts_beside($fragment, $block['kind'], $left, $top))
                    || ($crosses_edge && $y < ($top + $bottom) / 2)) {
                    $above[] = $fragment;
                } else {
                    $rest[] = $fragment;
                }
            }

            if ($inside === [] && $block['kind'] !== 'figure') {
                continue;
            }

            if (in_array($block['kind'], ['table', 'figure'], true)) {
                $block_region = ['type' => $block['kind'], 'box' => $block['bounds'], 'flows' => [], 'html' => $block['html'], 'columns' => $block['columns'] ?? []];
            } else {
                $block_region = ['type' => 'box', 'box' => $block['bounds'], 'flows' => $this->build_flows($inside, $width, $height)];
            }

            if ($above !== []) {
                $regions[] = ['type' => 'body', 'box' => null, 'flows' => $this->build_flows($above, $width, $height)];
            }
            $regions[] = $block_region;
            $fragments = $rest;
        }

        if ($fragments !== []) {
            $regions[] = ['type' => 'body', 'box' => null, 'flows' => $this->build_flows($fragments, $width, $height)];
        }

        // 여백 메모는 본문 줄과 섞이지 않게 쪽 본문 뒤에 메모마다 박스로 둔다.
        foreach ($margin_groups as $group) {
            $box = [
                min(array_column($group, 'left')) / $width,
                min(array_column($group, 'top')) / $height,
                max(array_column($group, 'right')) / $width,
                max(array_map(static fn (array $fragment): int => $fragment['top'] + $fragment['height'], $group)) / $height,
            ];
            $regions[] = ['type' => 'box', 'box' => $box, 'flows' => $this->build_flows($group, $width, $height), 'margin' => true];
        }

        return $regions;
    }

    /**
     * 쪽 오른쪽에 본문과 세로 빈 띠로 떨어진 좁은 글 칸(워드 메모 같은 여백 글)을 떼어 낸다.
     * 그림·표·박스 안의 글자는 판단에서 뺀다. 그래프 오른쪽 축 글자를 여백 칸으로 오인하지 않기 위해서다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<int, array<string, mixed>>>}
     */
    private function split_margin_column(array $fragments, array $blocks, int $width, int $height): array
    {
        $free = array_filter($fragments, static function (array $fragment) use ($blocks, $width, $height): bool {
            $x = ($fragment['left'] + $fragment['right']) / 2 / $width;
            $y = ($fragment['top'] + $fragment['height'] / 2) / $height;
            foreach ($blocks as $block) {
                if ($x >= $block['bounds'][0] && $x <= $block['bounds'][2] && $y >= $block['bounds'][1] && $y <= $block['bounds'][3]) {
                    return false;
                }
            }

            return trim($fragment['text']) !== '';
        });
        if (count($free) < self::MARGIN_MIN_FRAGMENTS) {
            return [$fragments, []];
        }

        // 오른쪽 절반에서 어떤 글자도 걸치지 않는 가장 왼쪽의 빈 띠를 찾는다.
        $spans = array_map(static fn (array $fragment): array => [$fragment['left'], $fragment['right']], $free);
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $gutter = null;
        $reach = $spans[0][1];
        foreach ($spans as [$left, $right]) {
            if ($left - $reach >= self::MARGIN_GUTTER && $reach >= $width * 0.5) {
                $gutter = $left;
                break;
            }
            $reach = max($reach, $right);
        }
        if ($gutter === null) {
            return [$fragments, []];
        }

        $margin = array_filter($free, static fn (array $fragment): bool => $fragment['left'] >= $gutter);
        $body = array_filter($free, static fn (array $fragment): bool => $fragment['right'] < $gutter);
        $margin_rows = count(array_unique(array_column($margin, 'top')));
        $body_rows = count(array_unique(array_column($body, 'top')));
        $margin_width = max(array_column($margin, 'right')) - $gutter;
        if ($margin_rows < self::MARGIN_MIN_ROWS || $body_rows < $margin_rows || $margin_width > $width * 0.3) {
            return [$fragments, []];
        }

        // 여백 칸의 평소 줄 간격보다 크게 떨어진 곳에서 메모를 나눈다.
        usort($margin, static fn (array $a, array $b): int => [$a['top'], $a['left']] <=> [$b['top'], $b['left']]);
        $tops = array_values(array_unique(array_column($margin, 'top')));
        $pitches = [];
        for ($i = 1; $i < count($tops); $i++) {
            if ($tops[$i] - $tops[$i - 1] > 2) {
                $pitches[] = $tops[$i] - $tops[$i - 1];
            }
        }
        $pitch = $pitches === [] ? $margin[0]['height'] * 1.5 : min($pitches);
        $groups = [];
        $last_top = null;
        foreach ($margin as $fragment) {
            $is_new_row = $last_top === null || $fragment['top'] - $last_top > 2;
            $starts_note = $is_new_row && preg_match(self::MARGIN_NOTE_START, $fragment['text']) === 1;
            if ($last_top === null || $starts_note || $pitch * self::MARGIN_NOTE_GAP_RATIO < $fragment['top'] - $last_top) {
                $groups[] = [];
            }
            $groups[array_key_last($groups)][] = $fragment;
            $last_top = $fragment['top'];
        }

        $rest = array_values(array_filter($fragments, static fn (array $fragment): bool => ! in_array($fragment, $margin, true)));

        return [$rest, $groups];
    }

    /**
     * 사각형이 다른 영역들 가운데 하나 안에 거의 통째로 들어 있는지 본다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $containers
     */
    private function is_inside_any(array $box, array $containers): bool
    {
        foreach ($containers as $container) {
            if ($box[0] >= $container[0] - 0.01 && $box[1] >= $container[1] - 0.01 && $box[2] <= $container[2] + 0.01 && $box[3] <= $container[3] + 0.01) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fragments
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bounds
     * @param  bool  $whole_lines  경계 밖으로 걸친 줄은 뺀다(그림용)
     * @return array<int, array<string, mixed>>
     */
    private function fragments_inside(array $fragments, array $bounds, int $width, int $height, bool $whole_lines = false): array
    {
        return array_values(array_filter($fragments, static function (array $fragment) use ($bounds, $width, $height, $whole_lines): bool {
            $x = ($fragment['left'] + $fragment['right']) / 2;
            $y = $fragment['top'] + $fragment['height'] / 2;
            $is_inside = $x >= $bounds[0] * $width && $x <= $bounds[2] * $width && $y >= $bounds[1] * $height && $y <= $bounds[3] * $height;

            return $is_inside && (! $whole_lines
                || ($fragment['top'] >= $bounds[1] * $height - PdfCaptionDetector::FIGURE_EDGE_TOLERANCE && $fragment['top'] + $fragment['height'] <= $bounds[3] * $height + PdfCaptionDetector::FIGURE_EDGE_TOLERANCE));
        }));
    }

    /**
     * 그림 영역을 본문에 끼워 넣을 블록으로 만든다.
     * 표나 박스 안의 그림은 지금처럼 그대로 두어 그 안의 글자를 잃지 않는다.
     * 그림을 둘러싼 테두리선뿐인 박스(그림 밖에 글이 없는 박스)는 버린다.
     *
     * @param  array<int, array{box: array<int, float>, src: string, vector?: bool}>  $figures
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $boxes
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $table_bounds
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array{0: float, 1: float, 2: float, 3: float}>} 그림 블록과 남은 박스
     */
    private function build_figure_blocks(array $figures, array $boxes, array $table_bounds, array $fragments, int $width, int $height): array
    {
        $blocks = [];
        $frames = [];

        foreach ($figures as $figure) {
            if ($this->overlaps_any($figure['box'], $table_bounds)) {
                continue;
            }

            $text_inside = $this->fragments_inside($fragments, $figure['box'], $width, $height, true);
            $overlapping = array_filter($boxes, fn (array $box): bool => $this->overlaps_any($figure['box'], [$box]));
            $holds_other_text = false;
            foreach ($overlapping as $box) {
                $holds_other_text = $holds_other_text || count($this->fragments_inside($fragments, $box, $width, $height)) > count($text_inside);
            }

            if ($holds_other_text) {
                continue;
            }

            $frames = [...$frames, ...array_keys($overlapping)];
            $src = htmlspecialchars($figure['src'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $alt = htmlspecialchars($this->figure_alt($text_inside), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $blocks[] = ['kind' => 'figure', 'bounds' => $figure['box'], 'html' => "<figure><img src=\"{$src}\" alt=\"{$alt}\"></figure>"];
        }

        return [$blocks, array_values(array_diff_key($boxes, array_flip($frames)))];
    }

    /**
     * 그림 안에 있던 글자를 대체 텍스트로 남긴다. 본문에서는 빠지지만 화면 낭독과 HTML에서 쓸 수 있다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     */
    private function figure_alt(array $fragments): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', implode(' ', array_column($fragments, 'text'))) ?? '');

        return $text === '' ? '그림' : mb_substr($text, 0, self::MAX_ALT_LENGTH);
    }

    /**
     * 사각형이 다른 영역들 가운데 하나와 대부분 겹치는지 본다.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $box
     * @param  array<int, array{0: float, 1: float, 2: float, 3: float}>  $areas
     */
    private function overlaps_any(array $box, array $areas): bool
    {
        $box_area = ($box[2] - $box[0]) * ($box[3] - $box[1]);

        foreach ($areas as $area) {
            $overlap = max(0, min($box[2], $area[2]) - max($box[0], $area[0])) * max(0, min($box[3], $area[3]) - max($box[1], $area[1]));

            if ($overlap >= 0.8 * min($box_area, ($area[2] - $area[0]) * ($area[3] - $area[1]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array{text: string, bold: bool}>
     */
    private function parse_runs(DOMNode $node, bool $bold = false, bool $italic = false): array
    {
        $runs = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                array_push($runs, ...$this->parse_runs($child, $bold || $child->tagName === 'b', $italic || $child->tagName === 'i'));
            } else {
                $runs[] = ['text' => $child->textContent, 'bold' => $bold, 'italic' => $italic];
            }
        }

        return $runs;
    }

    /**
     * 읽는 순서대로 묶은 흐름을 만든다. 1단이면 흐름 하나, 2단이면 단마다 나뉜다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function build_flows(array $fragments, int $width, int $height): array
    {
        // 점만 길게 이어진 줄은 판권 쪽의 자르는 선 같은 장식이라 글이 아니다.
        $fragments = array_values(array_filter($fragments, static fn (array $fragment): bool => preg_match('/^\s*(?:[.·…]\s*){10,}$/u', $fragment['text']) !== 1));

        if ($fragments === []) {
            return [];
        }

        $gutters = $this->three_column_gutters($fragments, $width, $height);
        if ($gutters !== null) {
            $columns = [[], [], []];
            foreach ($fragments as $fragment) {
                $center = ($fragment['left'] + $fragment['right']) / 2;
                $columns[($center > $gutters[0] ? 1 : 0) + ($center > $gutters[1] ? 1 : 0)][] = $fragment;
            }

            return array_values(array_map(
                fn (array $column): array => $this->mark_spaced_entries(array_map(PdfLineBuilder::build_line(...), PdfLineBuilder::group_rows($column))),
                array_filter($columns),
            ));
        }

        $middle = $width / 2;
        $side_of = static function (array $fragment) use ($middle, $width): string {
            $tolerance = $width * 0.01;
            if ($fragment['right'] <= $middle + $tolerance) {
                return 'left';
            }

            return $fragment['left'] >= $middle - $tolerance ? 'right' : 'full';
        };

        $rows = PdfLineBuilder::group_rows($fragments);

        if (! $this->is_two_columns($rows, $side_of, $width)) {
            return [array_map(PdfLineBuilder::build_line(...), $rows)];
        }

        usort($fragments, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);

        $flows = [];
        $columns = ['left' => [], 'right' => []];
        $full = [];
        $flush_columns = function () use (&$flows, &$columns): void {
            foreach ($columns as $column) {
                if ($column !== []) {
                    $flows[] = $this->mark_spaced_entries(array_map(PdfLineBuilder::build_line(...), PdfLineBuilder::group_rows($column)));
                }
            }
            $columns = ['left' => [], 'right' => []];
        };
        $flush_full = function () use (&$flows, &$full): void {
            if ($full !== []) {
                $flows[] = array_map(PdfLineBuilder::build_line(...), PdfLineBuilder::group_rows($full));
                $full = [];
            }
        };

        foreach ($fragments as $fragment) {
            $side = $side_of($fragment);
            if ($side === 'full') {
                $flush_columns();
                $full[] = $fragment;
            } else {
                $flush_full();
                $columns[$side][] = $fragment;
            }
        }
        $flush_columns();
        $flush_full();

        return $flows;
    }

    private function caption_detector(): PdfCaptionDetector
    {
        return new PdfCaptionDetector(PdfLineBuilder::group_rows(...));
    }

    /**
     * 색인처럼 항목 사이만 간격을 벌린 단은 줄 길이가 아니라 간격으로 항목을 나눈다.
     * 벌어진 간격이 드문 단(들여쓰기로 문단을 나누는 본문)은 그대로 둔다.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function mark_spaced_entries(array $lines): array
    {
        $is_spaced = [];
        for ($index = 1; $index < count($lines); $index++) {
            $is_spaced[$index] = $lines[$index]['top'] - $lines[$index - 1]['top'] > $lines[$index]['size'] * self::ENTRY_GAP_RATIO;
        }

        $spaced_share = count($is_spaced) === 0 ? 0 : count(array_filter($is_spaced)) / count($is_spaced);
        if ($spaced_share < self::ENTRY_SPACED_SHARE || $spaced_share > self::ENTRY_SPACED_MAX_SHARE) {
            return $lines;
        }

        foreach ($is_spaced as $index => $spaced) {
            $lines[$index][$spaced ? 'starts_entry' : 'joins_previous'] = true;
        }

        return $lines;
    }

    /**
     * 색인처럼 폭과 간격이 고른 3단인지 보고, 단 사이 빈 띠의 가운데 x 좌표 둘을 반환한다.
     * 칸 폭이 제각각인 표를 단으로 읽지 않도록 빈 띠가 정확히 둘이고 세 단의 시작 간격이 같아야 한다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array{0: float, 1: float}|null
     */
    private function three_column_gutters(array $fragments, int $width, int $height): ?array
    {
        // 머리말과 쪽 번호는 단 사이에 걸쳐 놓일 수 있어 뺀다.
        $body = array_filter($fragments, static fn (array $fragment): bool => trim($fragment['text']) !== ''
            && $fragment['top'] > $height * self::THREE_COLUMN_EDGE_RATIO
            && $fragment['top'] < $height * (1 - self::THREE_COLUMN_EDGE_RATIO));
        usort($body, static fn (array $a, array $b): int => $a['left'] <=> $b['left']);

        $columns = [];
        foreach ($body as $fragment) {
            $last = array_key_last($columns);
            if ($last === null || $fragment['left'] - $columns[$last]['right'] >= self::THREE_COLUMN_MIN_GUTTER) {
                $columns[] = ['left' => $fragment['left'], 'right' => $fragment['right'], 'tops' => [$fragment['top'] => true]];

                continue;
            }
            $columns[$last]['right'] = max($columns[$last]['right'], $fragment['right']);
            $columns[$last]['tops'][$fragment['top']] = true;
        }

        if (count($columns) !== 3 || abs(($columns[1]['left'] - $columns[0]['left']) - ($columns[2]['left'] - $columns[1]['left'])) > $width * 0.02) {
            return null;
        }

        foreach ($columns as $column) {
            if (count($column['tops']) < self::THREE_COLUMN_MIN_ROWS || $width * 0.18 > $column['right'] - $column['left']) {
                return null;
            }
        }

        return [($columns[0]['right'] + $columns[1]['left']) / 2, ($columns[1]['right'] + $columns[2]['left']) / 2];
    }

    /**
     * 좌우 양쪽에 폭이 넓은 줄이 충분히 많을 때만 2단으로 본다. 폭이 좁으면 표일 가능성이 높다.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $rows
     */
    private function is_two_columns(array $rows, callable $side_of, int $width): bool
    {
        $widths = ['left' => [], 'right' => []];
        $crossing_rows = 0;

        foreach ($rows as $row) {
            $sides = [];
            foreach ($row as $fragment) {
                $sides[$side_of($fragment)][] = $fragment;
            }

            // 단어마다 조각난 글은 가운데에 걸친 조각이 없어도, 좌우 사이에 단 간격이 없으면 이어지는 한 줄이다.
            $is_continuous = isset($sides['left'], $sides['right'])
                && min(array_column($sides['right'], 'left')) - max(array_column($sides['left'], 'right')) < $sides['left'][0]['size'];

            if (isset($sides['full']) || $is_continuous) {
                $crossing_rows++;

                continue;
            }

            foreach ($sides as $side => $items) {
                $widths[$side][] = max(array_column($items, 'right')) - min(array_column($items, 'left'));
            }
        }

        foreach ($widths as $side_widths) {
            if (count($side_widths) < 5 || $this->median($side_widths) < $width * 0.25) {
                return false;
            }
        }

        return $crossing_rows < min(count($widths['left']), count($widths['right']));
    }

    /**
     * 여백을 제외하고 가장 많은 글자에 쓰인 크기를 본문 크기로 본다.
     *
     * @param  array<int, array{height: int, flows: array<int, array<int, array<string, mixed>>>}>  $pages
     */
    private function detect_body_size(array $pages): int
    {
        $counts = [];
        $margin_counts = [];
        foreach ($pages as $page) {
            foreach (PdfHeaderFooterRemover::lines_of($page) as $line) {
                if (PdfHeaderFooterRemover::is_in_margin($line, $page['height'])) {
                    $margin_counts[$line['size']] = ($margin_counts[$line['size']] ?? 0) + mb_strlen($line['text']);
                } else {
                    $counts[$line['size']] = ($counts[$line['size']] ?? 0) + mb_strlen($line['text']);
                }
            }
        }

        // 글자가 여백에만 있는 문서는 여백의 글자를 기준으로 한다.
        $counts = $counts ?: $margin_counts;
        arsort($counts);

        return (int) (array_key_first($counts) ?? 0);
    }

    /**
     * 한글 줄의 끝에 공백이 남아 있는 문서인지 확인한다.
     * 그런 문서라면 공백 없이 끝난 줄은 단어 중간에서 줄이 바뀐 것이다.
     *
     * @param  array<int, array{height: int, flows: array<int, array<int, array<string, mixed>>>}>  $pages
     */
    private function keeps_trailing_space(array $pages): bool
    {
        $total = 0;
        $with_space = 0;
        foreach ($pages as $page) {
            foreach (PdfHeaderFooterRemover::lines_of($page) as $line) {
                if (preg_match('/\p{Hangul}$/u', $line['text']) === 1) {
                    $total++;
                    $with_space += $line['trailing_space'] ? 1 : 0;
                }
            }
        }

        return $with_space >= 2 && $with_space / $total >= self::TRAILING_SPACE_RATIO;
    }

    /**
     * 흐름에서 잘린 문장의 뒷부분이 시작되는 줄 번호를 찾는다. 앞쪽의 굵은 글씨, 본문과 크기가 다른 줄, 그림·표 제목은 건너뛴다.
     * 건너뛴 줄이 없으면 본문 두 줄 이상이거나, 한 줄이라도 끊긴 문단의 줄 끝까지 차 있어야 이어지는 문장으로 본다. 짧은 한 줄은 제목이나 범례일 때가 많다.
     *
     * @param  array<int, array<string, mixed>>  $flow
     */
    private function continuation_start(array $flow, int $body_size, int $column_right): ?int
    {
        foreach ($flow as $index => $line) {
            $is_body = isset($line['text'], $line['size']) && $line['size'] === $body_size
                && ! str_starts_with(ltrim($line['html']), '<strong>') && preg_match(PdfCaptionDetector::CAPTION_START, $line['text']) !== 1;
            if ($is_body) {
                $fills_line = $line['right'] >= $column_right - $body_size * 1.5;

                return $index > 0 || count($flow) >= 2 || $fills_line ? $index : null;
            }
        }

        return null;
    }

    /**
     * 본문 끝에서 그림·표의 제목으로 보이는 줄(제목 기호로 시작하거나 가운데 맞춘 줄)을 떼어 낸다.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $flows
     * @return array{0: array<int, array<int, array<string, mixed>>>, 1: array<int, array<int, array<string, mixed>>>} [남은 흐름, 떼어 낸 흐름]
     */
    private function peel_titles(array $flows): array
    {
        $titles = [];
        for ($count = 0; $count < self::TITLE_LINES_MAX && $flows !== []; $count++) {
            $flow = array_pop($flows);
            $line = end($flow);
            $above = count($flow) > 1 ? array_slice($flow, 0, -1) : (end($flows) ?: []);
            if ($line === false || ! isset($line['text'], $line['size'])
                || (preg_match(PdfCaptionDetector::CAPTION_START, $line['text']) !== 1 && ! $this->is_centered($line, $above))) {
                $flows[] = $flow;
                break;
            }

            array_pop($flow);
            array_unshift($titles, [$line]);
            if ($flow !== []) {
                $flows[] = $flow;
            }
        }

        return [$flows, $titles];
    }

    /**
     * 줄이 윗줄들의 폭 안에서 양쪽을 비슷하게 비우고 가운데에 놓였는지 본다.
     *
     * @param  array<string, mixed>  $line
     * @param  array<int, array<string, mixed>>  $above
     */
    private function is_centered(array $line, array $above): bool
    {
        if ($above === []) {
            return false;
        }

        $before = $line['left'] - min(array_column($above, 'left'));
        $after = max(array_column($above, 'right')) - $line['right'];

        return min($before, $after) >= $line['size'] * 4 && abs($before - $after) <= $line['size'] * 3;
    }

    /**
     * 그림·표 다음에 처음 나오는 본문 줄이 "이라고"처럼 앞말에 붙는 조사로 시작하는지 본다.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     */
    private function is_followed_by_quote_particle(array $blocks, int $position): bool
    {
        foreach (array_slice($blocks, $position + 1) as $block) {
            if ($block['type'] === 'body' && $block['flows'] !== []) {
                return preg_match(PdfLineJoiner::QUOTE_PARTICLE_PATTERN, $block['flows'][0][0]['text'] ?? '') === 1;
            }
        }

        return false;
    }

    /**
     * 본문 마지막 줄이 문장 끝맺음 없이 끝났는지 본다. 쪽이 바뀌며 문장이 잘렸을 수 있다.
     * 본문 크기 글자로 줄 끝까지 차 있으면 'full', 짧은 줄이면 'weak'(뒤따르는 글이 조사로 시작할 때만 잇는다),
     * 닫는 괄호나 따옴표로 끝났으면 'closed'(뒤따르는 글이 인용 조사로 시작할 때만 끊긴 문장이다)를 돌려준다.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $flows
     */
    private function sentence_cut(array $flows, int $body_size): ?string
    {
        $flow = end($flows);
        if ($flow === false || count($flow) < 2) {
            return null;
        }

        // 제목이나 캡션처럼 한 줄뿐이거나 글자 크기가 본문과 다른 줄은 잘린 문장으로 보지 않는다.
        $last = end($flow);
        if (! isset($last['text'], $last['right'], $last['size']) || $last['size'] !== $body_size) {
            return null;
        }

        if (preg_match('/(?:[.!?。:)」”’"…]|다|요)\s*\d{0,3}\s*$/u', $last['text']) === 1) {
            // 괄호나 따옴표를 닫았을 뿐 문장 부호가 없으면, "(…)\n이라고"처럼 이어질 수 있다.
            return preg_match('/(?<![.!?。:…다요])[)」”’"]\s*$/u', $last['text']) === 1 ? 'closed' : null;
        }

        return max(array_column($flow, 'right')) - $last['right'] <= $last['size'] * 1.5 ? 'full' : 'weak';
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $flows
     * @return array<int, string>
     */
    private function build_paragraphs(array $flows, int $body_size, float $line_pitch, bool $keeps_trailing_space): array
    {
        $paragraphs = [];
        $previous = null;

        foreach ($flows as $flow) {
            if ($flow === []) {
                continue;
            }

            $bounds = [
                'left' => min(array_column($flow, 'left')),
                'right' => $flow[0]['flow_right'] ?? max(array_column($flow, 'right')),
            ];
            $reaches_right = $this->count_full_width_lines($flow, $bounds);

            foreach ($flow as $index => $line) {
                $line = [...$line, 'bounds' => $bounds, 'heading' => $this->heading_tag($line['size'], $body_size), 'local_pitch' => $this->local_pitch($flow, $index)];
                $line['right_aligned'] = $reaches_right >= 2 && $this->is_right_aligned($line)
                    && ! $this->is_in_narrow_block($flow, $index);
                // 그림 옆처럼 좁아진 단에서는 흐름 전체의 오른쪽 끝이 너무 멀어서, 그 자리 단의 오른쪽 끝을 따로 둔다.
                $line['column_right'] = $this->local_right($flow, $index, $bounds['right']);
                // 좁은 단의 마지막 줄은 그림 아래 끝에 살짝 걸쳐 그림 옆으로 표시되지 않을 수 있어, 바로 앞줄이 그림 옆이면 같은 단으로 본다.
                $line['beside_figure'] = ($line['beside_figure'] ?? false) || ($flow[$index - 1]['beside_figure'] ?? false);

                $paragraph_text = $paragraphs === [] ? '' : $paragraphs[array_key_last($paragraphs)]['text'];
                if ($previous === null || $this->starts_paragraph($previous, $line, $index > 0, $line_pitch, $paragraph_text)) {
                    $paragraphs[] = ['tag' => $line['heading'], 'html' => $line['html'], 'text' => $line['text'], 'right_aligned' => $line['right_aligned']];
                } else {
                    $last = array_key_last($paragraphs);
                    $paragraphs[$last]['html'] = $this->line_joiner->join($paragraphs[$last]['html'], $line['html'], $previous, $line, $keeps_trailing_space);
                    $paragraphs[$last]['text'] .= $line['text'];
                }

                $previous = $line;
            }
        }

        $paragraphs = $this->demote_sentence_headings($paragraphs);

        return array_map(function (array $paragraph): string {
            $tag = mb_strlen($paragraph['text']) > self::MAX_HEADING_LENGTH ? 'p' : $paragraph['tag'];

            // 에디터가 정렬을 저장하는 방식과 같도록 인라인 스타일을 쓴다.
            $style = $paragraph['right_aligned'] ? ' style="text-align: right;"' : '';

            return "<{$tag}{$style}>{$paragraph['html']}</{$tag}>";
        }, $paragraphs);
    }

    /**
     * 설명 본문을 기본보다 큰 글씨로 쓴 문서에서는 문장이 제목이 된다.
     * 문장이 둘 이상 든 제목과, 긴 문장형 제목이 셋 이상 잇따른 묶음은 본문으로 되돌린다.
     *
     * @param  array<int, array<string, mixed>>  $paragraphs
     * @return array<int, array<string, mixed>>
     */
    private function demote_sentence_headings(array $paragraphs): array
    {
        $run = [];
        $demoted = [];
        foreach ([...$paragraphs, ['tag' => 'p', 'text' => '']] as $index => $paragraph) {
            $text = trim($paragraph['text']);
            $is_sentence = $paragraph['tag'] !== 'p' && preg_match('/[다요]\.$/u', $text) === 1;
            // 두 문장짜리 짧은 소제목("성과 - 배우다. 교류를 강화하다.")은 남긴다.
            if ($is_sentence && mb_strlen($text) > self::SENTENCES_HEADING_MAX_LENGTH && preg_match('/[다요]\.\s*\p{Hangul}/u', $text) === 1) {
                $demoted[] = $index;
            }

            if ($is_sentence && mb_strlen($text) > self::SENTENCE_HEADING_MIN_LENGTH && ($run === [] || $paragraph['tag'] === $paragraphs[$run[0]]['tag'])) {
                $run[] = $index;

                continue;
            }

            if (count($run) >= self::SENTENCE_HEADING_MIN_RUN) {
                array_push($demoted, ...$run);
            }
            $run = [];
        }

        foreach ($demoted as $index) {
            $paragraphs[$index]['tag'] = 'p';
        }

        return $paragraphs;
    }

    /**
     * 오른쪽 끝의 기준을 믿을 수 있는지 보기 위해, 왼쪽에서 시작해 오른쪽 끝까지 닿는 줄을 센다.
     *
     * @param  array<int, array<string, mixed>>  $flow
     * @param  array{left: int, right: int}  $bounds
     */
    private function count_full_width_lines(array $flow, array $bounds): int
    {
        $middle = ($bounds['left'] + $bounds['right']) / 2;

        return count(array_filter($flow, static fn (array $line): bool => $line['left'] < $middle
            && $line['size'] >= $bounds['right'] - $line['right']));
    }

    /**
     * 오른쪽 정렬한 글은 줄마다 시작 위치가 다르다.
     * 같은 단에 시작과 끝 위치가 같은 줄이 또 있으면 그림 옆에 흐르는 좁은 본문이다.
     *
     * @param  array<int, array<string, mixed>>  $flow
     */
    private function is_in_narrow_block(array $flow, int $index): bool
    {
        $line = $flow[$index];

        foreach ($flow as $other_index => $other) {
            if ($other_index !== $index
                && abs($other['left'] - $line['left']) <= $line['size'] * 0.5
                && abs($other['right'] - $line['right']) <= $line['size']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function is_right_aligned(array $line): bool
    {
        $bounds = $line['bounds'];

        return ! $line['tabular']
            && preg_match('/\p{L}/u', $line['text']) === 1
            && mb_strlen($line['text']) <= self::MAX_RIGHT_ALIGNED_LENGTH
            && $bounds['right'] - $line['right'] <= $line['size'] * 0.8
            && $line['left'] - $bounds['left'] >= ($bounds['right'] - $bounds['left']) * self::RIGHT_ALIGNED_INDENT_RATIO;
    }

    private function heading_tag(int $size, int $body_size): string
    {
        return match (true) {
            $size >= $body_size * self::TITLE_SIZE_RATIO => 'h2',
            $size >= $body_size * self::SUBTITLE_SIZE_RATIO => 'h3',
            default => 'p',
        };
    }

    /**
     * 그림과 높이가 겹치면서 옆(왼쪽이나 오른쪽)에 놓인 글자 조각에 표시를 단다. 그림 때문에 좁아진 단을 알아보는 데 쓴다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @param  array<int, array{bounds: array<int, float>}>  $figure_blocks
     * @return array<int, array<string, mixed>>
     */
    private function mark_beside_figures(array $fragments, array $figure_blocks, int $width, int $height): array
    {
        foreach ($fragments as &$fragment) {
            $fragment['beside_figure'] = false;
            foreach ($figure_blocks as $figure) {
                [$left, $top, $right, $bottom] = [$figure['bounds'][0] * $width, $figure['bounds'][1] * $height, $figure['bounds'][2] * $width, $figure['bounds'][3] * $height];
                $overlaps_height = $fragment['top'] < $bottom && $top < $fragment['top'] + $fragment['height'];
                $is_beside = $fragment['right'] <= $left + $fragment['height'] || $fragment['left'] >= $right - $fragment['height'];
                if ($overlaps_height && $is_beside) {
                    $fragment['beside_figure'] = true;
                    break;
                }
            }
        }
        unset($fragment);

        return $fragments;
    }

    /**
     * 조각이 표·그림의 왼쪽에 놓이면서 아래쪽이 그 윗변보다 내려와 있는지 본다.
     *
     * @param  array<string, mixed>  $fragment
     */
    private function starts_beside(array $fragment, string $kind, float $left, float $top): bool
    {
        return in_array($kind, ['table', 'figure'], true)
            && $fragment['right'] <= $left
            && $top < $fragment['top'] + $fragment['height'];
    }

    /**
     * 조각마다 같은 높이 오른쪽에 놓인 표·그림의 왼쪽 끝을 적어 둔다. 없으면 null이다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @param  array<int, array{bounds: array<int, float>}>  $obstacles
     * @return array<int, array<string, mixed>>
     */
    private function mark_obstacles_on_right(array $fragments, array $obstacles, int $width, int $height): array
    {
        foreach ($fragments as &$fragment) {
            $lefts = [];
            foreach ($obstacles as $obstacle) {
                [$left, $top, , $bottom] = [$obstacle['bounds'][0] * $width, $obstacle['wrap_top'] ?? $obstacle['bounds'][1] * $height, 0, $obstacle['bounds'][3] * $height];
                if ($fragment['top'] < $bottom && $top < $fragment['top'] + $fragment['height'] && $fragment['right'] <= $left + $fragment['height'] * 0.5) {
                    $lefts[] = (int) round($left);
                }
            }
            $fragment['obstacle_left'] = $lefts === [] ? null : min($lefts);
        }
        unset($fragment);

        return $fragments;
    }

    /**
     * 줄 둘레의 단 오른쪽 끝을 구한다.
     * 앞뒤 두 줄 안에서 이 줄과 오른쪽 끝이 글자 하나 폭 안으로 나란한 이웃이 둘 이상이면, 그 자리는 양쪽 맞춤된 좁은 단이다(그림 옆 등).
     * 이웃의 끝이 들쭉날쭉하거나(목록, 시) 흐름 전체의 끝과 같으면 흐름의 오른쪽 끝을 그대로 쓴다.
     *
     * @param  array<int, array<string, mixed>>  $flow
     */
    private function local_right(array $flow, int $index, int|float $flow_right): int|float
    {
        $size = $flow[$index]['size'];
        $rights = [];
        foreach ([$index - 2, $index - 1, $index + 1, $index + 2] as $neighbor) {
            if (isset($flow[$neighbor]) && $flow[$neighbor]['size'] === $size) {
                $rights[] = $flow[$neighbor]['right'];
            }
        }

        // 좁은 단과 넓은 본문의 경계에서는 나란한 묶음이 둘 생길 수 있어, 이 줄의 오른쪽 끝과 맞는 묶음을 고른다.
        $own_right = $flow[$index]['right'];
        $aligned = array_filter($rights, static fn ($other): bool => abs($other - $own_right) <= $size);
        $column_right = count($aligned) >= self::LOCAL_COLUMN_MIN_ALIGNED ? max([$own_right, ...$aligned]) : null;

        return $column_right !== null && $column_right < $flow_right - $size * 1.5 ? $column_right : $flow_right;
    }

    /**
     * 줄 앞뒤의 줄 간격 중 작은 값을 구한다. 같은 크기의 줄 사이만 본다. 비교할 이웃이 없으면 null이다.
     *
     * @param  array<int, array<string, mixed>>  $flow
     */
    private function local_pitch(array $flow, int $index): ?int
    {
        $gaps = [];
        foreach ([[$index - 2, $index - 1], [$index, $index + 1]] as [$upper, $lower]) {
            if (isset($flow[$upper], $flow[$lower]) && $flow[$upper]['size'] === $flow[$lower]['size']) {
                $gaps[] = $flow[$lower]['top'] - $flow[$upper]['top'];
            }
        }

        return $gaps === [] ? null : min($gaps);
    }

    /**
     * 글자 크기 대비 문단 안의 줄 간격을 추정한다.
     * 문단 사이 간격이 섞이지 않도록 중앙값 대신 하위 25% 지점의 값을 쓴다.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $flows
     */
    private function detect_line_pitch(array $flows): float
    {
        $ratios = [];
        foreach ($flows as $flow) {
            for ($i = 1; $i < count($flow); $i++) {
                if ($flow[$i]['size'] === $flow[$i - 1]['size'] && $flow[$i]['size'] > 0) {
                    $ratios[] = ($flow[$i]['top'] - $flow[$i - 1]['top']) / $flow[$i]['size'];
                }
            }
        }

        if ($ratios === []) {
            return 1.7;
        }

        sort($ratios);

        return (float) $ratios[intdiv(count($ratios) - 1, 4)];
    }

    /**
     * @param  array<string, mixed>  $previous
     * @param  array<string, mixed>  $line
     * @param  string  $paragraph_text  지금 쌓고 있는 문단의 글
     */
    private function starts_paragraph(array $previous, array $line, bool $same_flow, float $line_pitch, string $paragraph_text = ''): bool
    {
        if ($line['starts_entry'] ?? false) {
            return true;
        }

        // 쪽 번호가 앞에 오는 목차는 넓게 떨어진 줄마다 번호가 커진다. 윗줄이 길어도 다음 항목에 잇지 않는다.
        if ($same_flow && $line['top'] - $previous['top'] > $line['size'] * self::ENTRY_GAP_RATIO
            && preg_match('/^(\d{1,3})\s/u', $previous['text'], $previous_number) === 1
            && preg_match('/^(\d{1,3})\s/u', $line['text'], $line_number) === 1
            && (int) $line_number[1] > (int) $previous_number[1]) {
            return true;
        }

        // 그림 너머로 이어지는 문장의 뒷부분이라고 이미 판단한 줄이다.
        if ($line['joins_previous'] ?? false) {
            return false;
        }

        $size = $line['size'];

        if ($previous['right_aligned'] || $line['right_aligned']) {
            return true;
        }

        // 같은 흐름에서 다음 줄이 앞줄과 가로로 전혀 겹치지 않고 왼쪽에 있으면 다른 덩어리다(펼침면 표지의 날짜와 가격 등).
        if ($same_flow && $line['right'] < $previous['left'] - $size) {
            return true;
        }

        // 꽉 찬 줄이 한글로 끝나면 단어가 다음 줄로 넘어간 것이다.
        // 그림 옆에서 좁아진 단에서는 그 단의 오른쪽 끝까지 찬 줄이 한글로 끝나고 다음 줄이 같은 단에서 이어질 때만 그렇게 본다.
        // 그림이 없는 곳의 나란한 짧은 줄(두 칸 명단, 시간표, 목차)은 좁은 단이 아니다.
        $ends_hangul = preg_match('/\p{Hangul}\s*$/u', $previous['text']) === 1;
        // 좁은 단에서는 쉼표나 닫는 따옴표로 끝난 꽉 찬 줄도 문장 중간이다.
        $ends_open = preg_match('/(?:[\p{Hangul},]|[\p{Hangul}A-Za-z0-9][’”\'"])\s*$/u', $previous['text']) === 1;
        $breaks_in_column = $ends_open && ($previous['beside_figure'] ?? false)
            && ($previous['column_right'] ?? $previous['bounds']['right']) < $previous['bounds']['right']
            && $size * 0.6 >= $previous['column_right'] - $previous['right']
            && abs($line['left'] - $previous['left']) <= $size * 1.5
            && $size * $line_pitch * 1.2 >= $line['top'] - $previous['top'];
        // 표·그림 바로 왼쪽에서 끝난 줄은 그것을 피해 줄을 바꾼 것이다. 좁은 단의 줄이 한두 개뿐이어도 알 수 있다.
        $obstacle_left = $previous['obstacle_left'] ?? null;
        $wraps_obstacle = $ends_open && $obstacle_left !== null
            && $obstacle_left < $previous['bounds']['right'] - $size * 3
            && $obstacle_left - $previous['right'] <= $size * self::OBSTACLE_GAP_MAX
            && abs($line['left'] - $previous['left']) <= $size * 1.5
            && $size * $line_pitch * 1.2 >= $line['top'] - $previous['top'];
        $breaks_in_column = $breaks_in_column || $wraps_obstacle;
        $breaks_word = $breaks_in_column || ($ends_hangul && $previous['bounds']['right'] - $previous['right'] <= $size * 1.5);

        // 괄호 속 설명처럼 작은 글자가 섞인 줄은 크기가 달라도, 단어가 끊긴 채 평소 줄 간격으로 이어지면 같은 문단이다.
        // 다만 앞줄이 제목 크기이고 다음 줄의 제목 등급이 다르면(제목 아래 필자 줄 등) 꽉 찬 제목 줄이 한글로 끝나도 잇지 않는다.
        $gap = $line['top'] - $previous['top'];
        $leaves_heading = ($previous['heading'] ?? null) !== null && ($line['heading'] ?? null) !== $previous['heading'];
        $continues_mixed_size = abs($size - $previous['size']) > 1 && ! $leaves_heading && $breaks_word && $same_flow
            && $gap >= min($size, $previous['size']) * 0.8 && $gap <= max($size, $previous['size']) * $line_pitch * self::MIXED_SIZE_PITCH_RATIO;

        if ((abs($size - $previous['size']) > 1 && ! $continues_mixed_size) || $line['tabular'] || $previous['tabular']) {
            return true;
        }

        // 그런 줄 다음의 "가.", "다)" 따위는 "있는가.", "아니다)"처럼 잘린 말의 끝이다.
        // 다만 문단이 바로 앞 차례의 기호("나." 앞의 "가.")로 시작했다면 목록이 맞다.
        // 문단 끝 판정(R5)보다 여백이 좁으면 잘린 말로 본다. 줄 끝을 조금 남기고 넘어가는 문서가 있다.
        $ends_cut_word = preg_match('/\p{Hangul}$/u', $previous['text']) === 1
            && ($previous['bounds']['right'] - $previous['right'] <= $size * 3 || $breaks_in_column)
            && preg_match('/^([가-힣])([.)])\s/u', $line['text'], $marker) === 1
            && ! $this->continues_hangul_list($paragraph_text, $marker[1], $marker[2]);

        // 단어가 끊긴 줄 다음 줄 첫머리의 별표는 "자원인*들에"처럼 각주 표시다.
        $starts_with_note_mark = $breaks_word && str_starts_with($line['text'], '*');

        if (! $ends_cut_word && ! $starts_with_note_mark && preg_match(self::LIST_MARKER_PATTERN, $line['text']) === 1) {
            return true;
        }

        // 여러 줄 제목은 줄이 짧거나 줄 간격 비율이 본문과 달라도 하나로 합친다.
        if ($line['heading'] !== 'p') {
            // 본문을 큰 글자로 쓴 문서도 있어, 쪽이 넘어가도 앞줄이 단어 중간에서 끊겼으면 잇는다.
            return $same_flow ? $size * 1.8 < $line['top'] - $previous['top'] : ! $breaks_word;
        }

        // 줄 간격이 넓은 문서도 있으므로 문서의 줄 간격을 기준으로 하되, 상한을 둔다.
        // 안내문처럼 한 부분만 줄 간격을 넓게 쓴 경우가 있어, 앞뒤 줄 간격보다도 뚜렷이 넓을 때만 나눈다.
        if ($same_flow && ! $continues_mixed_size && $size * min($line_pitch * 1.2, 3.0) < $gap && ($line['local_pitch'] === null || $gap > $line['local_pitch'] * self::LOCAL_PITCH_RATIO)) {
            return true;
        }

        $space_left = $breaks_in_column ? 0 : $previous['bounds']['right'] - $previous['right'];
        if ($space_left > $size * 3) {
            return true;
        }
        if ($space_left > $size * 1.5 && preg_match('/[.!?。:]$/u', $previous['text']) === 1) {
            return true;
        }

        // 목차 항목은 "_ 94", "…… 12"처럼 쪽 번호로 끝난다.
        if (preg_match('/(?:_|…|\.{3,}|·{3,})\s*\d{1,4}\s*$/u', $previous['text']) === 1) {
            return true;
        }

        $indent = $line['left'] - $line['bounds']['left'];
        $previous_indent = $previous['left'] - $previous['bounds']['left'];

        // 참고문헌이나 번호 없는 항목처럼 둘째 줄부터 들여 쓴 문단(내어쓰기)은 앞줄이 단어 중간에서 끝난다.
        // "[첨부]"처럼 대괄호 꼬리표로 시작한 문단은 꼬리표 뒤에 맞춰 둘째 줄을 더 깊이 들여 쓴다.
        $hanging_max = preg_match(self::BRACKET_LABEL_PATTERN, $previous['text']) === 1 ? self::LABEL_HANGING_INDENT_MAX : self::HANGING_INDENT_MAX;
        if ($breaks_word && $indent <= $size * $hanging_max) {
            return false;
        }

        // 별표는 한 줄짜리 메모에도 쓰여, 별표 다음의 들여 쓴 줄은 내어쓰기가 아니라 새 문단일 수 있다.
        return $indent > $size * 0.6
            && $previous_indent <= $size * 0.6
            && (preg_match(self::LIST_MARKER_PATTERN, $previous['text']) !== 1 || str_starts_with(ltrim($previous['text']), '*'));
    }

    /**
     * 문단이 한글 목록의 바로 앞 차례 기호로 시작하는지 본다. "나."라면 "가."로 시작한 문단 뒤에 와야 목록이다.
     */
    private function continues_hangul_list(string $paragraph_text, string $letter, string $punctuation): bool
    {
        $order = ['가', '나', '다', '라', '마', '바', '사', '아', '자', '차', '카', '타', '파', '하'];
        $position = array_search($letter, $order, true);
        if ($position === false || $position === 0) {
            return false;
        }

        return str_starts_with(ltrim($paragraph_text), $order[$position - 1].$punctuation);
    }

    /**
     * @param  array<int, int|float>  $values
     */
    private function median(array $values): float
    {
        sort($values);

        return (float) $values[intdiv(count($values) - 1, 2)];
    }
}
