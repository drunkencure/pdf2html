<?php

namespace Drunkencure\Pdf2Html;

/**
 * 옛 pdftohtml이 버린 글자 크기의 소수점을 되살린다.
 *
 * Poppler 22.06부터는 크기를 반올림하지만 그 전에는 소수점을 버려서, 15.6인 본문과 15.2인 꼬리말이 똑같이 15가 된다.
 * 그러면 본문보다 작은 글씨로 가려내는 꼬리말과 각주를 놓친다. 두 배로 확대한 결과의 크기를 반으로 나눠 올리면 반올림한 크기가 된다.
 */
class PdfFontSizeRestorer
{
    private const ROUNDING_VERSION = '22.06';

    private const FONT_PATTERN = '/<fontspec id="(\d+)" size="(\d+)"([^>]*)>/';

    private const TEXT_PATTERN = '/(<text [^>]*font=")(\d+)(">)(.*?)(<\/text>)/s';

    /**
     * @param  string  $xml  pdftohtml -xml의 출력
     */
    public static function is_needed(string $xml): bool
    {
        return preg_match('/<pdf2xml producer="poppler" version="([\d.]+)"/', $xml, $match) === 1
            && version_compare($match[1], self::ROUNDING_VERSION, '<');
    }

    /**
     * @param  string  $xml  pdftohtml -xml의 출력
     * @param  string  $doubled  같은 PDF를 두 배로 확대한 출력
     */
    public static function restore(string $xml, string $doubled): string
    {
        $sizes = self::font_sizes($xml);
        $restored = self::restored_sizes($xml, $doubled, $sizes);
        $common = self::common_sizes($xml, $restored);

        // 원래는 크기가 달랐던 글이 한 글꼴로 묶여 있으므로, 글꼴마다 실제로 쓴 크기만큼 나눈다.
        $used = [];
        $position = 0;
        preg_match_all(self::TEXT_PATTERN, $xml, $texts);
        foreach ($texts[2] as $font) {
            $size = $restored[$position++] ?? $common[$font] ?? $sizes[$font] ?? null;
            if ($size !== null) {
                $used[$font][$size] = true;
            }
        }

        $ids = [];
        $by_style = [];
        $next_id = $sizes === [] ? 0 : max(array_keys($sizes)) + 1;
        $result = preg_replace_callback(self::FONT_PATTERN, static function (array $match) use ($used, &$ids, &$by_style, &$next_id): string {
            [$source, $font, $size, $rest] = $match;
            $specs = [];
            foreach (array_keys($used[$font] ?? [(int) $size => true]) as $index => $used_size) {
                $style = $used_size.$rest;
                if (! isset($by_style[$style])) {
                    $by_style[$style] = $index === 0 ? (int) $font : $next_id++;
                    $specs[] = "<fontspec id=\"{$by_style[$style]}\" size=\"{$used_size}\"{$rest}>";
                }
                $ids[$font][$used_size] = $by_style[$style];
            }

            return implode("\n\t", $specs);
        }, $xml) ?? $xml;

        $position = 0;

        return preg_replace_callback(self::TEXT_PATTERN, static function (array $match) use ($restored, $common, $sizes, $ids, &$position): string {
            $font = $match[2];
            $size = $restored[$position++] ?? $common[$font] ?? $sizes[$font] ?? null;

            return $match[1].($ids[$font][$size] ?? $font).$match[3].$match[4].$match[5];
        }, $result) ?? $xml;
    }

    /**
     * @return array<int, int> 글꼴 번호별 크기
     */
    private static function font_sizes(string $xml): array
    {
        preg_match_all(self::FONT_PATTERN, $xml, $fonts);

        return array_map(intval(...), array_combine($fonts[1], $fonts[2]));
    }

    /**
     * 같은 쪽에서 내용이 같은 글끼리 차례로 짝지어 크기를 구한다. 확대하면 드물게 글이 다르게 나뉘므로 순서만으로 짝짓지 않는다.
     *
     * @param  array<int, int>  $sizes
     * @return array<int, int> 문서에서 몇 번째 글인지별 크기. 짝을 찾지 못한 글은 빠진다.
     */
    private static function restored_sizes(string $xml, string $doubled, array $sizes): array
    {
        $doubled_sizes = self::font_sizes($doubled);
        $candidates = [];
        foreach (self::texts_by_page($doubled) as [$key, $font]) {
            $candidates[$key][] = $doubled_sizes[$font] ?? 0;
        }

        $restored = [];
        $taken = [];
        foreach (self::texts_by_page($xml) as $position => [$key, $font]) {
            $size = $candidates[$key][$taken[$key] ?? 0] ?? null;
            $taken[$key] = ($taken[$key] ?? 0) + 1;
            if ($size !== null && intdiv($size, 2) === ($sizes[$font] ?? null)) {
                $restored[$position] = intdiv($size + 1, 2);
            }
        }

        return $restored;
    }

    /**
     * @return array<int, array{0: string, 1: int}> 쪽 번호와 내용을 이은 열쇠, 글꼴 번호
     */
    private static function texts_by_page(string $xml): array
    {
        $texts = [];
        foreach (explode('<page ', $xml) as $page_index => $page) {
            preg_match_all(self::TEXT_PATTERN, $page, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $texts[] = [$page_index.':'.preg_replace('/<[^>]*>|\s+/u', '', $match[4]), (int) $match[2]];
            }
        }

        return $texts;
    }

    /**
     * @param  array<int, int>  $restored
     * @return array<int, int> 글꼴 번호별로 가장 많이 쓴 크기
     */
    private static function common_sizes(string $xml, array $restored): array
    {
        preg_match_all(self::TEXT_PATTERN, $xml, $texts);
        $counts = [];
        foreach ($restored as $position => $size) {
            $font = $texts[2][$position];
            $counts[$font][$size] = ($counts[$font][$size] ?? 0) + 1;
        }

        return array_map(static fn (array $sizes): int => array_search(max($sizes), $sizes, true), $counts);
    }
}
