<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;

/**
 * 글자는 추출되지만 화면에는 없는 글(잘려 나간 끼움 PDF, 바탕에 묻힌 흰 글씨)을 찾는다.
 * 글리프가 없거나 흰색인 글을 후보로 고르고, 쪽을 그린 이미지에서 그 자리가 비었는지 확인한다.
 */
class PdfInvisibleText
{
    /** 쪽을 그리는 해상도. 낮으면 쉼표 같은 작은 글자가 바탕에 묻힌다. */
    public const DPI = 150;

    /** 한 줄 이상이 빠진 쪽에서만 지운다. 기호 하나는 각주 표시처럼 판단에 쓰일 수 있다. */
    private const MIN_LINE_LENGTH = 8;

    /** 흰 글씨로 볼 색 성분의 최솟값 */
    private const WHITE_LEVEL = 0xF0;

    /** 줄의 시작 위치에 글리프가 있다고 볼 가로 오차(XML 좌표) */
    private const START_TOLERANCE = 2.5;

    /**
     * 줄 시작 위치에 글리프가 있는 글의 최소 비율. 이보다 낮은 쪽은 글 위치를 믿을 수 없다.
     * 글꼴을 담지 않은 PDF나 스캔본의 OCR 글은 상자가 실제 글자와 어긋나 빈자리처럼 보인다.
     */
    private const MIN_ANCHORED_RATIO = 0.3;

    /** 한 가지 색으로 볼 밝기 차이 */
    private const BLANK_CONTRAST = 24;

    private readonly DOMDocument $document;

    /** @var array<string, true> 흰 글꼴의 ID */
    private array $white_fonts = [];

    public function __construct(string $xml)
    {
        $this->document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $this->document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($this->document->getElementsByTagName('fontspec') as $font) {
            if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $font->getAttribute('color'), $color) === 1
                && min(hexdec($color[1]), hexdec($color[2]), hexdec($color[3])) >= self::WHITE_LEVEL) {
                $this->white_fonts[$font->getAttribute('id')] = true;
            }
        }
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $glyphs  쪽 비율로 나타낸 글리프 위치
     * @return array<int, array<string, mixed>> 상자(box)는 쪽 비율
     */
    public function candidates(int $page_index, array $glyphs): array
    {
        $page = $this->document->getElementsByTagName('page')->item($page_index);
        $width = (float) $page?->getAttribute('width');
        $height = (float) $page?->getAttribute('height');
        if ($width <= 0 || $height <= 0) {
            return [];
        }

        $candidates = [];
        [$total, $anchored_count] = [0, 0];
        foreach ($page->getElementsByTagName('text') as $node) {
            $length = mb_strlen(preg_replace('/\s+/u', '', $node->textContent) ?? '');
            [$left, $top] = [(float) $node->getAttribute('left'), (float) $node->getAttribute('top')];
            [$node_width, $node_height] = [(float) $node->getAttribute('width'), (float) $node->getAttribute('height')];
            [$x, $y] = [$left + $node_width / 2, $top + $node_height / 2];
            if ($length === 0 || $node_width <= 0 || $x < 0 || $x > $width || $y < 0 || $y > $height) {
                continue;
            }

            [$band_top, $band_bottom] = [($top + $node_height * 0.5) / $height, ($top + $node_height * 1.05) / $height];
            $check = isset($this->white_fonts[$node->getAttribute('font')])
                || ! $this->has_glyph($glyphs, ($left - 2) / $width, ($left + $node_width + 1) / $width, $band_top, $band_bottom);
            $anchored = $this->has_glyph($glyphs, ($left - self::START_TOLERANCE) / $width, ($left + self::START_TOLERANCE) / $width, $band_top, $band_bottom);
            $total++;
            $anchored_count += (int) $anchored;
            if (! $check && $anchored) {
                continue;
            }

            $candidates[] = [
                'key' => self::key($node->getAttribute('top'), $node->getAttribute('left'), $node->getAttribute('width')),
                'box' => [($left - 1) / $width, ($top + 1) / $height, ($left + $node_width + 2) / $width, ($top + $node_height) / $height],
                'length' => $length,
                'font' => $node->getAttribute('font'),
                'check' => $check,
                'anchored' => $anchored,
            ];
        }

        if ($anchored_count < $total * self::MIN_ANCHORED_RATIO) {
            return [];
        }

        return max([0, ...array_column(array_filter($candidates, static fn (array $candidate): bool => $candidate['check']), 'length')]) >= self::MIN_LINE_LENGTH ? $candidates : [];
    }

    /**
     * @param  string  $pgm  pdftoppm -gray로 그린 쪽 이미지
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<string, true> 화면에 없는 글의 위치
     */
    public function confirm(string $pgm, array $candidates): array
    {
        if (preg_match('/^P5\s+(\d+)\s+(\d+)\s+255\s/', $pgm, $header) !== 1) {
            return [];
        }
        [$start, $width, $height] = [strlen($header[0]), (int) $header[1], (int) $header[2]];

        $blank = [];
        $line_fonts = [];
        foreach ($candidates as $candidate) {
            if (! $candidate['check']) {
                continue;
            }
            [$left, $top, $right, $bottom] = $candidate['box'];
            [$left, $right] = [max(0, (int) ($left * $width)), min($width, (int) ($right * $width) + 1)];
            [$top, $bottom] = [max(0, (int) ($top * $height)), min($height, (int) ($bottom * $height) + 1)];
            if ($right <= $left || $bottom <= $top) {
                continue;
            }

            [$darkest, $lightest] = [255, 0];
            for ($row = $top; $row < $bottom; $row++) {
                $levels = count_chars(substr($pgm, $start + $row * $width + $left, $right - $left), 3);
                if ($levels !== '') {
                    $darkest = min($darkest, ord($levels[0]));
                    $lightest = max($lightest, ord($levels[-1]));
                }
            }

            if ($lightest - $darkest <= self::BLANK_CONTRAST) {
                $blank[$candidate['key']] = true;
                if ($candidate['length'] >= self::MIN_LINE_LENGTH) {
                    $line_fonts[$candidate['font']] = true;
                }
            }
        }

        if ($line_fonts === []) {
            return [];
        }

        // 보이는 글에 겹친 줄은 그 자리가 비어 있지 않다. 빈자리에서 확인된 줄과 같은 글꼴이고 시작 위치에 글리프가 없으면 함께 지운다.
        foreach ($candidates as $candidate) {
            if (! $candidate['anchored'] && isset($line_fonts[$candidate['font']])) {
                $blank[$candidate['key']] = true;
            }
        }

        return $blank;
    }

    /** 글 조각을 가리키는 XML 좌표 */
    public static function key(string $top, string $left, string $width): string
    {
        return "{$top},{$left},{$width}";
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $glyphs
     */
    private function has_glyph(array $glyphs, float $left, float $right, float $top, float $bottom): bool
    {
        foreach ($glyphs as [$x, $y]) {
            if ($x >= $left && $x <= $right && $y >= $top && $y <= $bottom) {
                return true;
            }
        }

        return false;
    }
}
