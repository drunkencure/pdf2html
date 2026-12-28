<?php

namespace Drunkencure\Pdf2Html;

/**
 * 표의 칸에 글자를 넣어 HTML로 만들고, 쪽을 넘어 이어지는 표를 하나로 잇는다.
 */
class PdfTableRenderer
{
    /** 쪽을 넘는 표는 앞 쪽의 이 높이 아래에서 끝나고 다음 쪽의 이 높이 위에서 시작한다. */
    private const CONTINUED_TABLE_MIN_BOTTOM = 0.6;

    private const CONTINUED_TABLE_MAX_TOP = 0.2;

    private const CONTINUED_TABLE_TOLERANCE = 0.03;

    /** 표로 보려면 글자가 든 칸이 이 개수 이상이고 전체 칸의 이 비율 이상이어야 한다 */
    private const MIN_TABLE_TEXT_CELLS = 3;

    private const MIN_TABLE_FILLED_RATIO = 0.4;

    /**
     * 칸마다 안에 있는 글자를 넣어 표를 만든다. 글자가 거의 없는 격자는 표가 아니라 그래프의 눈금선 등이다.
     *
     * @param  array<string, mixed>  $table
     * @param  array<int, array<string, mixed>>  $fragments
     */
    public function render(array $table, array $fragments, int $width, int $height): ?string
    {
        $by_cell = array_fill(0, count($table['cells']), []);

        foreach ($fragments as $fragment) {
            $x = ($fragment['left'] + $fragment['right']) / 2;
            $y = $fragment['top'] + $fragment['height'] / 2;
            $nearest = 0;
            $nearest_distance = INF;

            foreach ($table['cells'] as $index => $cell) {
                [$left, $top, $right, $bottom] = [$cell['box'][0] * $width, $cell['box'][1] * $height, $cell['box'][2] * $width, $cell['box'][3] * $height];
                $distance = max($left - $x, 0, $x - $right) + max($top - $y, 0, $y - $bottom);

                if ($distance < $nearest_distance) {
                    [$nearest, $nearest_distance] = [$index, $distance];
                }
            }

            $by_cell[$nearest][] = $fragment;
        }

        $cell_html = [];
        $filled = 0;
        foreach ($table['cells'] as $index => $cell) {
            $cell_html[$index] = $this->render_cell($by_cell[$index], $cell['box'][2] * $width);
            $filled += $cell_html[$index] === '' ? 0 : 1;
        }

        if ($filled < self::MIN_TABLE_TEXT_CELLS || $filled < count($table['cells']) * self::MIN_TABLE_FILLED_RATIO) {
            return null;
        }

        $is_header = $this->is_header_row($table['cells'], $cell_html);
        // 머리글 행의 칸이 아래 행까지 이어지면 행 묶음을 나눌 수 없어 본문 묶음에 둔다.
        $has_head = $is_header && count(array_filter($table['cells'], static fn (array $cell): bool => $cell['row'] === 0 && $cell['rowspan'] > 1)) === 0;
        $rows = [];
        foreach ($table['cells'] as $index => $cell) {
            $tag = $is_header && $cell['row'] === 0 ? 'th' : 'td';
            $attributes = ($cell['rowspan'] > 1 ? " rowspan=\"{$cell['rowspan']}\"" : '').($cell['colspan'] > 1 ? " colspan=\"{$cell['colspan']}\"" : '');
            // 머리글 칸은 이미 굵게 표시되므로 바깥쪽 굵은 태그는 벗긴다.
            $content = $tag === 'th' ? preg_replace('#^<strong>(.*)</strong>$#us', '$1', $cell_html[$index]) : $cell_html[$index];
            $rows[$cell['row']][] = "<{$tag}{$attributes}>{$content}</{$tag}>";
        }

        ksort($rows);

        $row_html = array_map(static fn (array $row): string => '<tr>'.implode('', $row).'</tr>', $rows);
        $head = $has_head ? '<thead>'.array_shift($row_html).'</thead>' : '';

        return '<table>'.$head.'<tbody>'.implode('', $row_html).'</tbody></table>';
    }

    /**
     * 첫 줄의 글자가 모두 굵으면 머리글 줄로 본다.
     *
     * @param  array<int, array<string, mixed>>  $cells
     * @param  array<int, string>  $cell_html
     */
    private function is_header_row(array $cells, array $cell_html): bool
    {
        $texts = [];
        foreach ($cells as $index => $cell) {
            if ($cell['row'] === 0 && $cell_html[$index] !== '') {
                $texts[] = $cell_html[$index];
            }
        }

        return $texts !== [] && count(array_filter($texts, static fn (string $html): bool => preg_match('#^<strong>.*</strong>$#us', $html) === 1)) === count($texts);
    }

    /**
     * @param  array<int, array<string, mixed>>  $fragments
     */
    private function render_cell(array $fragments, float $cell_right): string
    {
        if ($fragments === []) {
            return '';
        }

        $html = '';
        $previous = null;
        foreach (PdfLineBuilder::group_rows($fragments) as $row) {
            $line = PdfLineBuilder::build_line($row);

            if ($previous !== null) {
                // 앞줄이 칸 오른쪽 끝까지 이어졌으면 같은 문장이고, 짧게 끝났으면 다른 항목이다.
                $html .= $cell_right - $previous['right'] > $previous['size'] * 2.5 ? '<br>' : ' ';
            }

            $html .= $line['html'];
            $previous = $line;
        }

        $html = PdfTextStyler::merge_tags($html);

        return trim(str_replace(PdfLineBuilder::STAR_MARK, '', $html));
    }

    /**
     * 표의 너비에 대한 각 열의 시작 위치. 쪽을 넘어 이어지는 표인지 비교할 때 쓴다.
     *
     * @return array<int, float>
     */
    public function column_positions(array $table): array
    {
        $width = max($table['box'][2] - $table['box'][0], 0.0001);
        $lefts = [];
        foreach ($table['cells'] as $cell) {
            $lefts[$cell['col']] = ($cell['box'][0] - $table['box'][0]) / $width;
        }
        ksort($lefts);

        return array_values($lefts);
    }

    /**
     * 앞 쪽 아래에서 끝난 표와 다음 쪽 위에서 시작하는 표의 열 배치가 같으면 한 표가 쪽을 넘은 것이다.
     */
    public function continues(array $previous, array $next): bool
    {
        if ($previous['type'] !== 'table' || $next['type'] !== 'table'
            || $previous['box'][3] < self::CONTINUED_TABLE_MIN_BOTTOM || $next['box'][1] > self::CONTINUED_TABLE_MAX_TOP
            || count($previous['columns']) !== count($next['columns'])) {
            return false;
        }

        $width_difference = ($previous['box'][2] - $previous['box'][0]) - ($next['box'][2] - $next['box'][0]);
        if (abs($width_difference) > self::CONTINUED_TABLE_TOLERANCE) {
            return false;
        }

        foreach ($previous['columns'] as $index => $position) {
            if (abs($position - $next['columns'][$index]) > self::CONTINUED_TABLE_TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /**
     * 이어지는 표의 행을 앞 표의 본문에 붙인다. 머리글로 읽힌 첫 행은 본문 행으로 되돌리고, 되풀이된 머리글이면 뺀다.
     */
    public function append(string $table, string $next): string
    {
        preg_match_all('#<tr>.*?</tr>#us', $next, $rows);
        $rows = $rows[0];

        if (str_contains($next, '<thead>')) {
            $head = preg_match('#<thead>(.*?)</thead>#us', $table, $match) === 1 ? $match[1] : '';
            if (strip_tags($head) === strip_tags($rows[0])) {
                array_shift($rows);
            } else {
                // 머리글 칸에서 벗긴 굵은 태그는 나머지 칸이 모두 굵을 때 되살린다.
                $others = implode('', array_slice($rows, 1));
                $is_bold = preg_match('#<td[^>]*>(?!<strong>|</td>)#u', $others) !== 1 && str_contains($others, '<strong>');
                $rows[0] = preg_replace_callback(
                    '#<th([^>]*)>(.*?)</th>#us',
                    static fn (array $cell): string => "<td{$cell[1]}>".($is_bold && $cell[2] !== '' ? "<strong>{$cell[2]}</strong>" : $cell[2]).'</td>',
                    $rows[0]
                );
            }
        }

        return substr($table, 0, -strlen('</tbody></table>')).implode('', $rows).'</tbody></table>';
    }
}
