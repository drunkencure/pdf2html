<?php

namespace Drunkencure\Pdf2Html;

/**
 * 글 조각을 높이로 묶어 줄로 만든다. 본문과 표의 칸이 함께 쓴다.
 */
class PdfLineBuilder
{
    /** 따로 떨어진 별표 조각을 표시하는 보이지 않는 문자 */
    public const STAR_MARK = "\u{2063}";

    /** 보통 글자보다 이 배수 이상 높고 글자 수가 적은 조각은 여러 줄에 걸친 큰 번호로 본다 */
    private const TALL_MARKER_RATIO = 2.0;

    private const TALL_MARKER_MAX_LENGTH = 3;

    /** 공백만 든 조각이 있던 자리를 띄어쓰기로 볼 때 필요한 최소 간격(글자 크기 대비) */
    private const SPACE_FRAGMENT_MIN_GAP_RATIO = 0.1;

    /** 주변 글자 크기 대비 이 비율 이하인 짧은 번호는 위첨자로 본다 */
    private const SUPERSCRIPT_SIZE_RATIO = 0.8;

    /** 위쪽이 낮게 놓인 작은 번호를 위첨자로 보려면 아래 끝이 떠 있어야 하는 높이(글줄 높이 대비) */
    private const SUPERSCRIPT_RAISE_RATIO = 0.2;

    private const SUPERSCRIPT_PATTERN = '/^(?:\d{1,3}[)）]?|[ivx]{1,5}|\[\d{1,3}\]|[*†‡]+\)?)$/u';

    /**
     * 세로 위치가 겹치는 조각을 같은 행으로 묶는다.
     *
     * @param  array<int, array<string, mixed>>  $fragments
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function group_rows(array $fragments): array
    {
        usort($fragments, static fn (array $a, array $b): int => [$a['top'], $a['left']] <=> [$b['top'], $b['left']]);

        $rows = [];
        $bounds = null;
        foreach ($fragments as $fragment) {
            $top = $fragment['top'];
            $bottom = $top + $fragment['height'];

            if ($bounds !== null) {
                $overlap = min($bottom, $bounds[1]) - max($top, $bounds[0]);
                if ($overlap >= min($fragment['height'], $bounds[1] - $bounds[0]) * 0.5) {
                    // 두 줄에 걸친 큰 번호("6.")의 높이를 줄 높이로 삼으면 아랫줄까지 한 줄로 묶여 글이 섞인다.
                    // 그런 줄은 뒤이어 오는 보통 글자의 높이를 줄 높이로 삼는다.
                    $follows_tall_marker = $bounds[1] - $bounds[0] >= $fragment['height'] * self::TALL_MARKER_RATIO
                        && array_filter(end($rows), static fn (array $item): bool => mb_strlen(trim($item['text'])) > self::TALL_MARKER_MAX_LENGTH) === [];
                    $rows[array_key_last($rows)][] = $fragment;
                    $bounds = $follows_tall_marker ? [$top, $bottom] : [min($top, $bounds[0]), max($bottom, $bounds[1])];

                    continue;
                }
            }

            $rows[] = [$fragment];
            $bounds = [$top, $bottom];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $row
     * @return array{top: int, left: int, right: int, size: int, text: string, html: string, tabular: bool, trailing_space: bool}
     */
    public static function build_line(array $row): array
    {
        usort($row, static fn (array $a, array $b): int => $a['left'] <=> $b['left']);

        // 줄의 기준은 가장 넓은 조각이다. 글자 수로 고르면 "다." 뒤의 위첨자 "127"처럼 짧은 본문보다 긴 위첨자가 기준이 된다.
        $main = $row[0];
        foreach ($row as $fragment) {
            if ($fragment['right'] - $fragment['left'] > $main['right'] - $main['left'] && trim($fragment['text']) !== '') {
                $main = $fragment;
            }
        }
        $size = $main['size'];

        // 띄어쓰기로 들여 쓴 줄은 조각이 띄어쓰기부터 시작하므로, 실제 글자가 시작하는 위치를 줄의 시작으로 본다.
        $first = $row[0];
        $length = mb_strlen($first['text']);
        $leading = $length - mb_strlen(ltrim($first['text']));
        $left = $leading > 0 && $leading < $length
            ? (int) round($first['left'] + ($first['right'] - $first['left']) * $leading / $length)
            : $first['left'];

        $runs = [];
        $tabular = false;
        $previous = null;
        foreach ($row as $fragment) {
            // 영문 조판은 각주 번호의 위쪽이 글줄보다 낮게 놓이기도 해서, 아래 끝이 글줄 바닥에서 떠 있어도 위첨자로 본다.
            // 낮게 놓인 번호는 본문 크기의 글자 바로 뒤에 붙은 것만 본다. 떨어져 있는 작은 숫자는 그래프 눈금이나 표의 값이다.
            $follows_text = $previous !== null
                && $fragment['size'] <= $previous['size'] * self::SUPERSCRIPT_SIZE_RATIO
                && abs($fragment['left'] - $previous['right']) <= $size * 0.3;
            $is_raised = $fragment['top'] <= $main['top'] + 1
                || ($follows_text && $fragment['top'] + $fragment['height'] <= $main['top'] + $main['height'] * (1 - self::SUPERSCRIPT_RAISE_RATIO));
            $is_superscript = $fragment['size'] <= $size * self::SUPERSCRIPT_SIZE_RATIO
                && $is_raised
                && preg_match(self::SUPERSCRIPT_PATTERN, trim($fragment['text'])) === 1;

            if ($previous !== null) {
                $gap = $fragment['left'] - $previous['right'];
                $tabular = $tabular || $gap > $size * 3;
                // 공백만 든 조각이 따로 있던 자리는 간격이 좁아도 띄어 쓴 것이다. 겹치거나 맞붙은 조각에 딸린 공백은 다른 글자의 것일 수 있어 간격을 조금은 요구한다.
                $has_space_fragment = $previous['space_after'] && $gap > $size * self::SPACE_FRAGMENT_MIN_GAP_RATIO;
                if (($gap > $size * 0.3 || $has_space_fragment) && ! $is_superscript) {
                    $runs[] = ['text' => ' ', 'bold' => false, 'sup' => false];
                }
            }

            // 줄 맨 앞에서는 작은 별표만 표시해, 같은 크기의 글머리표와 구분한다.
            $is_small = $fragment['size'] <= $size * self::SUPERSCRIPT_SIZE_RATIO;
            if (preg_match('/^\s*\*+\s*$/', $fragment['text']) === 1
                && ($previous === null ? $is_small : ! $is_superscript)) {
                $runs[] = ['text' => self::STAR_MARK, 'bold' => false, 'sup' => false];
            }

            foreach ($fragment['runs'] as $run) {
                $runs[] = [...$run, 'sup' => $is_superscript && $previous !== null];
            }
            $previous = $fragment;
        }

        return [
            'top' => $main['top'],
            'left' => $left,
            'right' => max(array_column($row, 'right')),
            'size' => $size,
            'text' => self::normalize_spaces(str_replace(self::STAR_MARK, '', implode('', array_column($runs, 'text')))),
            'html' => self::render_runs($runs),
            'tabular' => $tabular,
            'trailing_space' => $previous['space_after'] || preg_match('/[\s\x{00A0}]$/u', $previous['text']) === 1,
            'beside_figure' => in_array(true, array_column($row, 'beside_figure'), true),
            'obstacle_left' => $row[array_key_last($row)]['obstacle_left'] ?? null,
        ];
    }

    /**
     * @param  array<int, array{text: string, bold: bool, sup: bool}>  $runs
     */
    private static function render_runs(array $runs): string
    {
        $html = '';
        foreach ($runs as $run) {
            $text = htmlspecialchars($run['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            // 태그가 겹칠 때 공백이 중복되지 않도록 앞뒤 공백은 태그 밖에 둔다.
            if (preg_match('/^(\s*)(.*?\S)(\s*)$/us', $text, $matches) === 1) {
                [, $leading, $content, $trailing] = $matches;
                // 위첨자에는 서식을 입히지 않는다. 각주 번호를 찾는 규칙이 태그 모양에 기댄다.
                if (! $run['sup']) {
                    $content = ($run['italic'] ?? false) ? "<em>{$content}</em>" : $content;
                    $content = ($run['underline'] ?? false) ? "<u>{$content}</u>" : $content;
                    $style = implode('; ', array_filter([
                        isset($run['family']) ? "font-family: {$run['family']}" : null,
                        isset($run['color']) ? "color: {$run['color']}" : null,
                        isset($run['background']) ? "background-color: {$run['background']}" : null,
                    ]));
                    $content = $style === '' ? $content : "<span style=\"{$style}\">{$content}</span>";
                }
                $content = $run['bold'] ? "<strong>{$content}</strong>" : $content;
                $content = $run['sup'] ? "<sup>{$content}</sup>" : $content;
                $text = $leading.$content.$trailing;
            }
            $html .= $text;
        }

        return self::normalize_spaces(PdfTextStyler::merge_tags($html));
    }

    private static function normalize_spaces(string $text): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }
}
