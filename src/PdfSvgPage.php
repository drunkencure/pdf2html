<?php

namespace Drunkencure\Pdf2Html;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * `pdftocairo -svg` 결과를 추출기들이 읽을 수 있는 모양으로 고친다.
 */
class PdfSvgPage
{
    /**
     * 옛 cairo의 형식은 먼저 새 형식으로 맞춘다.
     * 쪽 전체에 투명 효과가 걸린 PDF는 내용이 모두 defs 안의 묶음에 들어가고, 밖에는 효과를 입힐 사각형만 남는다.
     * 추출기는 defs를 읽지 않으므로 그 사각형 자리에 묶음의 내용을 꺼내 놓는다. 형광펜 같은 주석은 원래 밖에 있으므로 그대로 둔다.
     */
    public static function unwrap(string $svg): string
    {
        $svg = self::modernize($svg);
        if (! str_contains($svg, 'compositing-group-')) {
            return $svg;
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return $svg;
        }

        $xpath = new DOMXPath($document);
        $wrappers = $xpath->query("/*/*[local-name()='g' and @filter and count(*)=1 and *[local-name()='rect']]");
        if ($wrappers->length !== 1) {
            return $svg;
        }
        [$x, $y] = self::translation($wrappers->item(0));

        // 마스크가 가리키는 묶음은 효과의 모양일 뿐 보이는 내용이 아니다.
        $masks = [];
        foreach ($xpath->query("//*[local-name()='mask']//*[local-name()='use']") as $use) {
            $masks[$use->getAttribute('xlink:href')] = true;
        }

        $moved = false;
        foreach (iterator_to_array($xpath->query("//*[local-name()='g' and starts-with(@id, 'compositing-group-') and @transform]")) as $group) {
            [$group_x, $group_y] = self::translation($group);
            // 바깥의 이동과 상쇄되어 쪽 좌표 그대로인 묶음만 꺼낸다.
            if (isset($masks['#'.$group->getAttribute('id')]) || abs($group_x + $x) > 0.01 || abs($group_y + $y) > 0.01) {
                continue;
            }
            while ($group->firstChild !== null) {
                $document->documentElement->insertBefore($group->firstChild, $wrappers->item(0));
            }
            $moved = true;
        }
        if (! $moved) {
            return $svg;
        }
        $wrappers->item(0)->remove();

        return (string) $document->saveXML();
    }

    /**
     * cairo 1.18보다 낮은 버전(Ubuntu 22.04의 Poppler 22.02 등)이 만든 SVG를 새 버전의 형식으로 바꾼다.
     * 옛 버전은 선과 색을 style 속성 하나에 묶고 글자 모양을 symbol에 넣는다. 옛 버전만 svg에 version을 적으므로 그것으로 가려낸다.
     */
    private static function modernize(string $svg): string
    {
        if (preg_match('/<svg\s[^>]*\sversion="/', $svg) !== 1) {
            return $svg;
        }

        $svg = preg_replace_callback('/\sstyle="([^"]*)"/', static function (array $style): string {
            $attributes = '';
            foreach (explode(';', $style[1]) as $declaration) {
                [$name, $value] = array_map(trim(...), explode(':', $declaration, 2)) + ['', ''];
                if ($name !== '' && $value !== '') {
                    $attributes .= " {$name}=\"".preg_replace('/,\s*/', ', ', $value).'"';
                }
            }

            return $attributes;
        }, $svg) ?? $svg;

        return preg_replace(
            ['/<symbol\b[^>]*?\sid="/', '/<\/symbol>/', '/\bglyph(\d+-\d+)/', '/(<svg\s[^>]*?\swidth="[\d.]+)pt("\s+height="[\d.]+)pt"/'],
            ['<g id="', '</g>', 'glyph-$1', '$1$2"'],
            $svg
        ) ?? $svg;
    }

    /**
     * @return array{0: float, 1: float}
     */
    private static function translation(DOMElement $element): array
    {
        return preg_match('/^translate\(\s*(-?[\d.]+)[,\s]+(-?[\d.]+)\s*\)$/', $element->getAttribute('transform'), $match) === 1
            ? [(float) $match[1], (float) $match[2]]
            : [0.0, 0.0];
    }
}
