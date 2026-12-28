<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * 본문을 읽기 전에, 화면에 보이지 않거나 본문이 아닌 글자를 pdftohtml XML에서 지운다.
 * 앞 단계의 결과가 다음 단계의 근거가 되므로 순서를 바꾸면 안 된다.
 */
class PdfTextCleaner
{
    /** 겹친 사본인지 비교할 줄의 최소 글자 수. 짧은 줄은 우연히 같을 수 있다 */
    public const HIDDEN_LAYER_LINE_LENGTH = 15;

    /** 이 크기 이상인 연한 색 글자는 워터마크로 본다 */
    private const WATERMARK_MIN_SIZE = 60;

    /** 그림이 있는 쪽의 본문 줄 가운데 이 비율 이상이 실제로 그려져 있어야 좌표를 믿고 그려지지 않은 숫자를 지운다 */
    private const LABEL_DRAWN_RATIO = 0.6;

    /** 줄 안에 그려진 글리프가 글자 수의 이 비율에도 못 미치면 그려지지 않은 글자로 본다 */
    private const UNDRAWN_GLYPH_RATIO = 0.2;

    /** 본문 줄과 겹쳤는지 따로 확인할 짧은 조각(눈금, 범례)의 최대 길이 */
    private const OVERLAID_FRAGMENT_MAX_LENGTH = 12;

    /** 글자마다 띄어진 조각으로 보려면 필요한 넓은 낱말 구분(공백 3칸 이상) 수 */
    private const LETTER_SPACING_MIN_WORD_GAPS = 3;

    /** 글자마다 띄어진 조각으로 보려면 필요한 한 글자 토막의 비율 */
    private const LETTER_SPACING_SINGLE_RATIO = 0.45;

    /** 띄어쓰기를 글리프로 그리는지 판단할 때 살펴볼 본문 줄 수 */
    private const SPACE_SAMPLE_LINES = 30;

    /** 자기 몫의 글리프가 하나도 없으면 지울 글의 최소 길이 */
    private const UNOWNED_MIN_LENGTH = 4;

    /** 날짜 눈금 행으로 볼 최대 길이 */
    private const DATE_TICKS_MAX_LENGTH = 80;

    /** 좌표를 믿을 수 있는지 판단하는 본문 줄의 최소 글자 수와 최소 개수 */
    private const LABEL_RELIABLE_LINE_LENGTH = 8;

    private const LABEL_RELIABLE_MIN_LINES = 3;

    /** 한 쪽 전체가 조금 어긋나게 두 벌 그려진 경우, 긴 줄 중 이 비율 이상이 바로 옆에 같은 복사본을 가진다 */
    private const SHIFTED_COPY_SHARE = 0.6;

    private const SHIFTED_COPY_MIN_LINES = 5;

    /** 복사본은 원본 바로 옆에 어긋나 있다. 이보다 멀리 반복되는 줄(표 머리글 등)은 복사본으로 보지 않는다 */
    private const SHIFTED_COPY_MAX_SHIFT_X = 60;

    private const SHIFTED_COPY_MAX_SHIFT_Y = 40;

    /** 책등 세로쓰기 조각 하나에 들어가는 최대 글자 수(공백 제외) */
    private const SPINE_PIECE_MAX_LENGTH = 3;

    /** 같은 세로 줄로 보는 가로 위치 차이(px) */
    private const SPINE_LEFT_TOLERANCE = 2;

    /** 이어지는 조각 사이 간격의 상한. 앞 조각의 높이×글자 수에 곱한다 */
    private const SPINE_GAP_RATIO = 1.6;

    /** 세로쓰기로 보는 최소 조각 수 */
    private const SPINE_MIN_PIECES = 4;

    /**
     * 문서를 그 자리에서 고친다.
     */
    public function clean(DOMDocument $document, PdfPageHints $hints): void
    {
        $this->remove_off_page_text($document);
        // 안 보이는 글은 사본을 가려내는 근거가 되지 않도록 먼저 지운다.
        $this->remove_invisible_text($document, $hints->invisible_text);
        // 글리프로 보이는 글자를 가리는 문서(visible_glyphs)는 먼저 그려진 쪽이 보일 수도 있어 그 방식에 맡긴다.
        if ($hints->visible_glyphs === []) {
            $this->remove_shifted_page_copies($document);
        }
        $this->remove_watermarks($document);
        $this->remove_covered_text($document, $hints->covered_glyphs);
        $this->remove_hidden_layer_text($document, $hints->visible_glyphs);
        $this->remove_undrawn_labels($document, $hints->label_glyphs);
        $this->remove_vertical_spine_text($document, $hints->figures);
        $this->collapse_letter_spacing($document);
    }

    /**
     * 펼침면을 한 쪽씩 자른 PDF에는 옆 쪽의 글이 화면 밖에 남아 있어 본문과 섞인다.
     * 일부라도 화면에 걸친 글자는 남긴다.
     */
    public function remove_off_page_text(DOMDocument $document): void
    {
        foreach ($document->getElementsByTagName('page') as $page) {
            $width = (int) $page->getAttribute('width');
            $height = (int) $page->getAttribute('height');

            foreach (iterator_to_array($page->getElementsByTagName('text')) as $node) {
                $left = (int) $node->getAttribute('left');
                $top = (int) $node->getAttribute('top');

                if ($left + (int) $node->getAttribute('width') <= 0 || $left >= $width
                    || $top + (int) $node->getAttribute('height') <= 0 || $top >= $height) {
                    $node->parentNode->removeChild($node);
                }
            }
        }
    }

    /**
     * 쪽을 그려 봐도 그 자리에 없는 글을 지운다.
     *
     * @param  array<int, array<string, true>>  $invisible_text
     */
    private function remove_invisible_text(DOMDocument $document, array $invisible_text): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('page')) as $page_index => $page) {
            if (! isset($invisible_text[$page_index])) {
                continue;
            }

            foreach (iterator_to_array($page->getElementsByTagName('text')) as $node) {
                if (isset($invisible_text[$page_index][PdfInvisibleText::key($node->getAttribute('top'), $node->getAttribute('left'), $node->getAttribute('width'))])) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }
    }

    /**
     * 목차처럼 짧은 쪽이 조금 어긋나게 두 벌 그려진 경우 먼저 그려진 복사본을 지운다. 나중에 그려진 쪽이 위에 놓여 화면에 보이는 것이다.
     * 둘 다 그려져 있어 글리프로는 가릴 수 없다.
     * 긴 줄 대부분이 바로 옆에 같은 복사본을 가진 쪽에서만 적용해, 반복되는 표 머리글이나 정상 본문을 지우지 않는다.
     */
    private function remove_shifted_page_copies(DOMDocument $document): void
    {
        foreach ($document->getElementsByTagName('page') as $page) {
            $texts = [];
            foreach ($page->getElementsByTagName('text') as $node) {
                $texts[] = [$node, trim($node->textContent), (int) $node->getAttribute('top'), (int) $node->getAttribute('left')];
            }

            $is_copy = [];
            $long_lines = [];
            foreach ($texts as $index => [, $text, $top, $left]) {
                foreach (array_slice($texts, $index + 1, null, true) as $later => [, $later_text, $later_top, $later_left]) {
                    if ($text !== '' && $text === $later_text
                        && abs($top - $later_top) <= self::SHIFTED_COPY_MAX_SHIFT_Y && abs($left - $later_left) <= self::SHIFTED_COPY_MAX_SHIFT_X) {
                        $is_copy[$index] = true;
                        break;
                    }
                }

                if (mb_strlen($text) >= self::HIDDEN_LAYER_LINE_LENGTH && preg_match('/\p{L}/u', $text) === 1) {
                    $long_lines[$text] = ($long_lines[$text] ?? false) || ($is_copy[$index] ?? false);
                }
            }

            $copied = count(array_filter($long_lines));
            if ($copied < self::SHIFTED_COPY_MIN_LINES || $copied < count($long_lines) * self::SHIFTED_COPY_SHARE) {
                continue;
            }

            foreach (array_keys($is_copy) as $index) {
                $texts[$index][0]->parentNode->removeChild($texts[$index][0]);
            }
        }
    }

    /**
     * 연한 색의 아주 큰 글자는 쪽에 겹쳐 찍은 워터마크다. 본문 줄과 겹쳐 있어 남기면 줄 순서가 뒤섞인다.
     * 흰색은 진한 바탕 위의 제목일 수 있으므로 남긴다.
     */
    private function remove_watermarks(DOMDocument $document): void
    {
        $watermark_fonts = [];
        foreach ($document->getElementsByTagName('fontspec') as $font) {
            if ((int) $font->getAttribute('size') < self::WATERMARK_MIN_SIZE
                || preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $font->getAttribute('color'), $matches) !== 1) {
                continue;
            }

            $darkest = min(array_map('hexdec', array_slice($matches, 1)));
            if ($darkest >= 0xB0 && $darkest <= 0xF8) {
                $watermark_fonts[$font->getAttribute('id')] = true;
            }
        }

        foreach (iterator_to_array($document->getElementsByTagName('text')) as $node) {
            if (isset($watermark_fonts[$node->getAttribute('font')])) {
                $node->parentNode->removeChild($node);
            }
        }
    }

    /**
     * 가려진 글리프 위치에서 시작하고, 보이는 글리프 위치에서는 시작하지 않는 조각을 지운다.
     *
     * @param  array<int, array{covered: array<int, array{0: float, 1: float}>, visible: array<int, array{0: float, 1: float}>}>  $covered_glyphs
     */
    private function remove_covered_text(DOMDocument $document, array $covered_glyphs): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('page')) as $page_index => $page) {
            if (! isset($covered_glyphs[$page_index])) {
                continue;
            }

            $width = (int) $page->getAttribute('width');
            $height = (int) $page->getAttribute('height');

            // 재단 여백이 있는 PDF는 두 도구의 쪽 크기가 달라 위치를 맞출 수 없으므로 그대로 둔다.
            if ($height === 0 || abs($width / $height - $covered_glyphs[$page_index]['aspect']) > 0.005) {
                continue;
            }

            foreach (iterator_to_array($page->getElementsByTagName('text')) as $node) {
                $left = (int) $node->getAttribute('left');
                $top = (int) $node->getAttribute('top');
                $line_height = (int) $node->getAttribute('height');
                $starts_here = static fn (array $glyph): bool => abs($glyph[0] * $width - $left) <= 2.5
                    && $top + $line_height * 0.5 <= $glyph[1] * $height
                    && $top + $line_height * 1.05 >= $glyph[1] * $height;

                if (array_filter($covered_glyphs[$page_index]['covered'], $starts_here) !== []
                    && array_filter($covered_glyphs[$page_index]['visible'], $starts_here) === []) {
                    $node->parentNode->removeChild($node);
                }
            }
        }
    }

    /**
     * 시작 위치에 글리프가 있고 글자 수만큼 그려진 줄만 남긴다.
     * 어긋난 복사본이 같은 글리프 위치에 걸치면, 글리프가 가장 많이 맞고 기준선에 가까운 하나만 남긴다.
     *
     * @param  array<int, array<int, array{0: float, 1: float}>>  $visible_glyphs
     */
    private function remove_hidden_layer_text(DOMDocument $document, array $visible_glyphs): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('page')) as $page_index => $page) {
            if (! isset($visible_glyphs[$page_index])) {
                continue;
            }

            $width = (int) $page->getAttribute('width');
            $height = (int) $page->getAttribute('height');
            $glyphs = array_map(
                static fn (array $glyph): array => [$glyph[0] * $width, $glyph[1] * $height],
                $visible_glyphs[$page_index]
            );
            $kept = [];

            foreach (iterator_to_array($page->getElementsByTagName('text')) as $node) {
                $text = preg_replace('/\s+/u', '', $node->textContent) ?? '';
                if ($text === '') {
                    continue;
                }

                $left = (int) $node->getAttribute('left');
                $right = $left + (int) $node->getAttribute('width');
                $top = (int) $node->getAttribute('top');
                $line_height = (int) $node->getAttribute('height');
                $count = 0;
                $distance = null;
                $baseline = 0;

                foreach ($glyphs as [$x, $y]) {
                    if ($x < $left - 2 || $x >= $right + 1 || $y < $top + $line_height * 0.5 || $y > $top + $line_height * 1.05) {
                        continue;
                    }

                    $count++;
                    $offset = abs($y - $top - $line_height * 0.73);
                    if (abs($x - $left) <= 2.5 && ($distance === null || $offset < $distance)) {
                        $distance = $offset;
                        $baseline = (int) round($y);
                    }
                }

                if ($distance === null || $count < mb_strlen($text) * 0.8) {
                    $node->parentNode->removeChild($node);

                    continue;
                }

                $candidate = ['node' => $node, 'score' => [$count, -$distance]];
                $key = "{$left}:{$baseline}";

                if (! isset($kept[$key])) {
                    $kept[$key] = $candidate;

                    continue;
                }

                $wins = $candidate['score'] > $kept[$key]['score'];
                $loser = $wins ? $kept[$key]['node'] : $node;
                $loser->parentNode->removeChild($loser);
                $kept[$key] = $wins ? $candidate : $kept[$key];
            }
        }
    }

    /**
     * 그림이 있는 쪽(겹친 사본이 있는 문서는 모든 쪽)에서 실제로 그려지지 않은 눈금과 범례 글자를 지운다.
     * 일부 PDF는 다른 쪽 그래프의 눈금이 잘린 채 들어 있고, pdftohtml은 돌려 쓴 글자를 엉뚱한 위치에 사본으로 한 번 더 내보낸다.
     * 그 쪽의 본문 줄이 대부분 그려져 있어 좌표를 믿을 수 있을 때만 지운다. 숫자 눈금은 시작 위치에 글리프가 없으면, 그 밖의 글자는 줄 안에도 글리프가 거의 없을 때 지운다.
     *
     * @param  array<int, array<int, array{0: float, 1: float}>>  $label_glyphs
     */
    private function remove_undrawn_labels(DOMDocument $document, array $label_glyphs): void
    {
        foreach (iterator_to_array($document->getElementsByTagName('page')) as $page_index => $page) {
            if (! isset($label_glyphs[$page_index])) {
                continue;
            }

            $width = (int) $page->getAttribute('width');
            $height = (int) $page->getAttribute('height');
            $glyphs = array_map(static fn (array $glyph): array => [$glyph[0] * $width, $glyph[1] * $height], $label_glyphs[$page_index]);

            $undrawn = [];
            $overlaid = [];
            $line_nodes = [];
            $line_drawn = [];
            $nodes = iterator_to_array($page->getElementsByTagName('text'));
            $owned = $this->owned_glyph_counts($glyphs, $nodes);
            foreach ($nodes as $node) {
                $text = trim($node->textContent);
                $is_label = preg_match('/^[\d\s.,%\-~()]{1,12}$/u', $text) === 1 || $this->is_date_ticks($text);
                $is_horizontal = (int) $node->getAttribute('width') > 0;
                $is_line = ! $is_label && mb_strlen($text) >= self::LABEL_RELIABLE_LINE_LENGTH && $is_horizontal;
                if ($text === '' || (! $is_label && ! $is_horizontal)) {
                    continue;
                }

                $has_glyph = $this->has_glyph_at_start($glyphs, $node);
                if ($is_line) {
                    $line_drawn[] = [(int) $node->getAttribute('height'), $has_glyph];
                    $line_nodes[] = $node;
                }

                // 숫자 눈금은 시작 위치에 글리프가 없으면 지운다. 글자는 줄 안에도 글리프가 거의 없을 때만 지운다.
                // 시작 위치에 다른 글의 글리프가 우연히 걸려 있어도, 자기 몫의 글리프가 하나도 없는 글은 그려지지 않은 것이다.
                // 따옴표처럼 따로 떨어진 짧은 조각은 겹친 본문 줄에 글리프를 빼앗기므로 글리프 소유를 따지지 않는다.
                $drawn = mb_strlen($text) >= self::UNOWNED_MIN_LENGTH ? $owned[$node] : $this->glyphs_in_extent($glyphs, $node);
                $owned_ratio = $drawn / max(1, mb_strlen(preg_replace('/\s+/u', '', $text) ?? ''));
                $is_unowned = ! $is_label && $owned[$node] === 0 && mb_strlen($text) >= self::UNOWNED_MIN_LENGTH;
                if ((! $has_glyph && ($is_label || $owned_ratio < self::UNDRAWN_GLYPH_RATIO)) || $is_unowned) {
                    $undrawn[] = $node;
                } elseif ($is_label || mb_strlen($text) <= self::OVERLAID_FRAGMENT_MAX_LENGTH) {
                    // 숫자 눈금이나 범례 단어처럼 짧은 조각은 겹친 본문 줄의 글리프 때문에 그려진 것처럼 보일 수 있어 따로 본다.
                    $overlaid[] = $node;
                }
            }

            // 시작 위치에 우연히 본문 글리프가 있어 그려진 것으로 보이는 짧은 조각은, 겹친 본문 줄에 글리프가 줄 글자만큼뿐이면 그려질 자리가 없는 것이다.
            $spaces_drawn = $this->draws_spaces($glyphs, $line_nodes);
            // 그려지지 않은 줄은 그려진 조각의 자리를 차지할 수 없다.
            $drawn_lines = array_values(array_filter($line_nodes, static fn (DOMElement $line): bool => ! in_array($line, $undrawn, true)));
            foreach ($overlaid as $node) {
                if ($this->is_squeezed_into_line($glyphs, $node, $drawn_lines, $spaces_drawn)) {
                    $undrawn[] = $node;
                }
            }

            // 좌표를 믿을 수 있는지는 본문 크기의 줄로만 본다. 그려지지 않은 큰 제목이 많으면 그 자체로 비율이 떨어지기 때문이다.
            $body_height = $line_drawn === [] ? 0 : array_search(max($counts = array_count_values(array_column($line_drawn, 0))), $counts, true);
            $body_lines = array_filter($line_drawn, static fn (array $line): bool => $line[0] === $body_height);
            $lines = count($body_lines);
            $drawn_lines = count(array_filter($body_lines, static fn (array $line): bool => $line[1]));
            if ($lines >= self::LABEL_RELIABLE_MIN_LINES && $drawn_lines >= $lines * self::LABEL_DRAWN_RATIO) {
                foreach ($undrawn as $node) {
                    $node->parentNode?->removeChild($node);
                }
            }
        }
    }

    /**
     * "2012년 9월 2013년 1월"처럼 날짜만 이어진 그래프 눈금 행인지 본다.
     */
    private function is_date_ticks(string $text): bool
    {
        return preg_match('/^(?:\s*\d{1,4}\s*(?:년|월|분기|Q)\s*)+$/u', $text) === 1 && mb_strlen($text) <= self::DATE_TICKS_MAX_LENGTH;
    }

    /**
     * 띄어쓰기도 글리프로 그리는 PDF인지 본다. 그려진 본문 줄마다 글리프 수가 공백을 넣은 글자 수와 뺀 글자 수 중 어디에 가까운지 보고 다수결로 정한다.
     *
     * @param  array<int, array{0: float, 1: float}>  $glyphs
     * @param  array<int, DOMElement>  $line_nodes
     */
    private function draws_spaces(array $glyphs, array $line_nodes): bool
    {
        $votes = 0;
        foreach (array_slice($line_nodes, 0, self::SPACE_SAMPLE_LINES) as $line) {
            $drawn = $this->glyphs_on_line($glyphs, $line);
            $with_spaces = $this->glyph_length($line->textContent, true);
            $without_spaces = $this->glyph_length($line->textContent, false);
            // 그려지지 않은 줄이나 공백이 없는 줄은 판단 근거가 되지 않는다.
            if ($drawn === 0 || $with_spaces === $without_spaces) {
                continue;
            }

            $votes += abs($drawn - $with_spaces) < abs($drawn - $without_spaces) ? 1 : -1;
        }

        return $votes > 0;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $glyphs
     */
    private function glyphs_on_line(array $glyphs, DOMElement $line): int
    {
        $left = (int) $line->getAttribute('left');
        $right = $left + (int) $line->getAttribute('width');
        $top = (int) $line->getAttribute('top');
        $height = (int) $line->getAttribute('height');

        return count(array_filter($glyphs, static fn (array $glyph): bool => $glyph[0] >= $left - 2 && $glyph[0] <= $right + 1 && $glyph[1] >= $top + $height * 0.5 && $glyph[1] <= $top + $height * 1.05));
    }

    private function glyph_length(string $text, bool $spaces_drawn): int
    {
        return mb_strlen($spaces_drawn ? $text : (preg_replace('/\s+/u', '', $text) ?? ''));
    }

    /**
     * 짧은 조각이 본문 줄 안에 겹쳐 있고, 그 줄의 글리프가 줄 글자와 조각을 함께 그릴 만큼 있지 않은지 본다.
     *
     * @param  array<int, array{0: float, 1: float}>  $glyphs  쪽 좌표로 나타낸 글리프 위치
     * @param  array<int, DOMElement>  $line_nodes
     */
    private function is_squeezed_into_line(array $glyphs, DOMElement $node, array $line_nodes, bool $spaces_drawn): bool
    {
        $left = (int) $node->getAttribute('left');
        $right = $left + (int) $node->getAttribute('width');
        $top = (int) $node->getAttribute('top');

        foreach ($line_nodes as $line) {
            if ($line === $node) {
                continue;
            }

            $line_left = (int) $line->getAttribute('left');
            $line_right = $line_left + (int) $line->getAttribute('width');
            $line_top = (int) $line->getAttribute('top');
            $line_height = (int) $line->getAttribute('height');
            // 줄 끝에 맞붙은 따옴표 같은 조각은 줄 안에 끼어든 것이 아니다. 줄 범위 안쪽에 완전히 들어온 조각만 본다.
            if ($left <= $line_left || $right >= $line_right || abs($top - $line_top) > $line_height * 0.6) {
                continue;
            }

            // 조각이 실제로 그려졌다면 줄의 글자 수보다 조각의 글자 수만큼 글리프가 더 있어야 한다.
            return $this->glyphs_on_line($glyphs, $line) < $this->glyph_length($line->textContent, $spaces_drawn) + $this->glyph_length($node->textContent, false);
        }

        return false;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $glyphs
     */
    private function glyphs_in_extent(array $glyphs, DOMElement $node): int
    {
        $left = (int) $node->getAttribute('left');
        $right = $left + (int) $node->getAttribute('width');
        $top = (int) $node->getAttribute('top');
        $height = (int) $node->getAttribute('height');

        return count(array_filter($glyphs, static fn (array $glyph): bool => $glyph[0] >= $left - 2 && $glyph[0] <= $right + 1 && $glyph[1] >= $top + $height * 0.5 && $glyph[1] <= $top + $height * 1.05));
    }

    /**
     * 글리프마다 그 위치를 덮는 글 가운데 가장 작은 글자의 것으로 보고, 글마다 차지한 글리프 수를 센다.
     * 큰 제목과 작은 캡션이 겹쳐 있을 때 캡션의 글리프가 그려지지 않은 제목의 것으로 세어지지 않게 한다.
     *
     * @param  array<int, array{0: float, 1: float}>  $glyphs
     * @param  array<int, DOMElement>  $nodes
     * @return \SplObjectStorage<DOMElement, int>
     */
    private function owned_glyph_counts(array $glyphs, array $nodes): \SplObjectStorage
    {
        $owned = new \SplObjectStorage;
        $boxes = [];
        foreach ($nodes as $node) {
            $owned[$node] = 0;
            $left = (int) $node->getAttribute('left');
            $top = (int) $node->getAttribute('top');
            $height = (int) $node->getAttribute('height');
            $boxes[] = [$node, $left - 2, $left + (int) $node->getAttribute('width') + 1, $top + $height * 0.5, $top + $height * 1.05, $height];
        }

        foreach ($glyphs as [$x, $y]) {
            $owner = null;
            foreach ($boxes as [$node, $left, $right, $top, $bottom, $height]) {
                if ($x >= $left && $x <= $right && $y >= $top && $y <= $bottom && ($owner === null || $height < $owner[1])) {
                    $owner = [$node, $height];
                }
            }
            if ($owner !== null) {
                $owned[$owner[0]] = $owned[$owner[0]] + 1;
            }
        }

        return $owned;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $glyphs  쪽 좌표로 나타낸 글리프 위치
     */
    private function has_glyph_at_start(array $glyphs, DOMElement $node): bool
    {
        $left = (int) $node->getAttribute('left');
        $top = (int) $node->getAttribute('top');
        $line_height = (int) $node->getAttribute('height');

        foreach ($glyphs as [$x, $y]) {
            if (abs($x - $left) <= 2.5 && $y >= $top + $line_height * 0.5 && $y <= $top + $line_height * 1.05) {
                return true;
            }
        }

        return false;
    }

    /**
     * 책등처럼 한두 글자씩 위에서 아래로 쌓아 쓴 세로쓰기 글을 지운다.
     * pdftohtml은 세로쓰기 조각을 폭 0으로 내보내는데, 이를 가로줄로 읽으면 같은 높이의 다른 줄에 글자가 끼어든다.
     * 책등 글은 표지 제목을 되풀이한 장식이라 지워도 잃는 글이 없다.
     * 그래프의 돌려 쓴 눈금은 옆으로 늘어서거나 한 조각에 여러 글자가 들어 있어 해당하지 않고, 그림 영역 안의 글자는 그림에 맡긴다.
     *
     * @param  array<int, array<int, array{box: array<int, float>}>>  $figures
     */
    private function remove_vertical_spine_text(DOMDocument $document, array $figures): void
    {
        foreach ($document->getElementsByTagName('page') as $page_index => $page) {
            $width = (float) $page->getAttribute('width');
            $height = (float) $page->getAttribute('height');
            $columns = [];

            foreach ($page->getElementsByTagName('text') as $node) {
                $text = preg_replace('/\s+/u', '', $node->textContent);
                if ($node->getAttribute('width') !== '0' || $text === '' || mb_strlen($text) > self::SPINE_PIECE_MAX_LENGTH) {
                    continue;
                }

                $left = (int) $node->getAttribute('left');
                $top = (int) $node->getAttribute('top');
                $in_figure = false;
                foreach ($figures[$page_index] ?? [] as $figure) {
                    [$figure_left, $figure_top, $figure_right, $figure_bottom] = $figure['box'];
                    if ($left >= $figure_left * $width && $left <= $figure_right * $width && $top >= $figure_top * $height && $top <= $figure_bottom * $height) {
                        $in_figure = true;
                        break;
                    }
                }

                if (! $in_figure) {
                    $column = $left;
                    foreach (array_keys($columns) as $key) {
                        if (abs($key - $left) <= self::SPINE_LEFT_TOLERANCE) {
                            $column = $key;
                            break;
                        }
                    }
                    $columns[$column][] = ['node' => $node, 'top' => $top, 'height' => (int) $node->getAttribute('height'), 'length' => mb_strlen($text)];
                }
            }

            foreach ($columns as $pieces) {
                usort($pieces, static fn (array $a, array $b): int => $a['top'] <=> $b['top']);

                $chain = [];
                foreach ($pieces as $piece) {
                    $previous = end($chain);
                    if ($previous !== false && max(1, $previous['height']) * $previous['length'] * self::SPINE_GAP_RATIO < $piece['top'] - $previous['top']) {
                        $this->remove_spine_chain($chain);
                        $chain = [];
                    }
                    $chain[] = $piece;
                }
                $this->remove_spine_chain($chain);
            }
        }
    }

    /**
     * @param  array<int, array{node: DOMElement}>  $chain
     */
    private function remove_spine_chain(array $chain): void
    {
        if (count($chain) < self::SPINE_MIN_PIECES) {
            return;
        }

        foreach ($chain as $piece) {
            $piece['node']->parentNode->removeChild($piece['node']);
        }
    }

    /**
     * 양쪽 맞춤으로 글자 간격이 벌어진 줄은 "축 제 에 서   선 보 일"처럼 글자마다 공백이 들어온다.
     * 낱말 사이는 3칸 이상으로 남아 있으므로, 한 칸 공백은 지우고 여러 칸 공백은 한 칸으로 줄인다.
     */
    private function collapse_letter_spacing(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        foreach ($document->getElementsByTagName('text') as $node) {
            $text = trim($node->textContent);
            if (preg_match_all('/\S {3,}(?=\S)/u', $text) < self::LETTER_SPACING_MIN_WORD_GAPS) {
                continue;
            }

            $tokens = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $single = array_filter($tokens, static fn (string $token): bool => mb_strlen($token) === 1);
            if (count($single) < count($tokens) * self::LETTER_SPACING_SINGLE_RATIO) {
                continue;
            }

            foreach ($xpath->query('.//text()', $node) as $child) {
                $child->nodeValue = preg_replace(['/(?<=\S) (?=\S)/u', '/ {2,}/'], ['', ' '], $child->nodeValue);
            }
        }
    }
}
