<?php

use Drunkencure\Pdf2Html\PdfVectorFigureExtractor;

/** 쪽 크기 500x1000인 cairo식 SVG. 글리프 정의는 defs에 두고 화면에는 use로 놓는다. */
function vector_svg(string $body): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 500 1000">'
        .'<defs><g id="glyph-0-1"><path d="M 0 0 L 5 0 L 5 -7 L 0 -7 Z"/></g></defs>'.$body.'</svg>';
}

function vector_bar(float $left, float $top, float $width, float $height, string $fill = 'rgb(0%, 0%, 0%)'): string
{
    $right = $left + $width;
    $bottom = $top + $height;

    return "<path fill=\"{$fill}\" d=\"M {$left} {$top} L {$right} {$top} L {$right} {$bottom} L {$left} {$bottom} Z\"/>";
}

function vector_glyph(float $x, float $y): string
{
    return "<g fill=\"rgb(0%, 0%, 0%)\"><use xlink:href=\"#glyph-0-1\" x=\"{$x}\" y=\"{$y}\"/></g>";
}

/** 높이가 제각각인 막대 여섯 개. x 100~212, y 300~400 */
function vector_bars(): string
{
    $bars = '';
    foreach ([40, 70, 55, 90, 30, 100] as $index => $height) {
        $bars .= vector_bar(100 + $index * 20, 400 - $height, 12, $height);
    }

    return $bars;
}

test('막대가 여러 개인 그래프의 영역을 페이지 비율로 반환한다', function () {
    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars()));

    expect($figures)->toHaveCount(1)
        ->and($figures[0]['box'])->toBe([0.2, 0.3, 0.424, 0.4])
        ->and($figures[0]['width'])->toBe(500.0)
        ->and($figures[0]['height'])->toBe(1000.0);
});

test('꺾은선이 있는 그래프를 찾는다', function () {
    $points = '';
    foreach (range(0, 11) as $i) {
        $points .= ' L '.(100 + $i * 20).' '.(400 - (($i * 37) % 90));
    }
    $axis = '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 400 L 340 400"/><path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 300 L 100 400"/>';
    $svg = vector_svg($axis.'<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 400'.$points.'"/>');

    expect((new PdfVectorFigureExtractor)->extract($svg))->toHaveCount(1);
});

test('곡선으로 그린 원 그래프를 찾는다', function () {
    $slice = static fn (int $i): string => '<path fill="rgb(50%, 50%, 50%)" d="M 200 400 L '.(200 + $i).' 300 C 260 300 300 340 300 400 C 300 460 260 500 200 500 Z"/>';
    $svg = vector_svg($slice(0).$slice(1).$slice(2).$slice(3));

    expect((new PdfVectorFigureExtractor)->extract($svg))->toHaveCount(1);
});

test('선 하나나 사각형 하나뿐인 장식은 그래프로 보지 않는다', function () {
    $svg = vector_svg('<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 50 100 L 450 100"/>'.vector_bar(50, 200, 400, 120, 'rgb(90%, 90%, 90%)'));

    expect((new PdfVectorFigureExtractor)->extract($svg))->toBe([]);
});

test('흰색 칠은 그래프의 막대로 세지 않는다', function () {
    $white = '';
    foreach (range(0, 5) as $i) {
        $white .= vector_bar(100 + $i * 20, 300, 12, 100, 'rgb(100%, 100%, 100%)');
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($white)))->toBe([]);
});

test('쪽 전체를 덮는 배경은 무시한다', function () {
    $svg = vector_svg(vector_bar(0, 0, 500, 1000, 'rgb(95%, 95%, 95%)').vector_bars());

    $figures = (new PdfVectorFigureExtractor)->extract($svg);

    expect($figures)->toHaveCount(1)->and($figures[0]['box'][0])->toBe(0.2);
});

test('그래프 가까이의 짧은 축 글자는 영역에 포함하고 본문 줄과 먼 글자는 넣지 않는다', function () {
    // 막대 아래 8pt와 왼쪽 20pt의 눈금 글자는 포함, 긴 본문 줄(글리프 20개)과 80pt 아래 글자는 제외
    $body = implode('', array_map(static fn (int $i): string => vector_glyph(100 + $i * 5, 418), range(0, 19)));
    $svg = vector_svg(vector_bars().vector_glyph(100, 408).vector_glyph(80, 350).vector_glyph(100, 480).$body);

    $figures = (new PdfVectorFigureExtractor)->extract($svg);

    expect($figures[0]['box'][3])->toBe(0.41)
        ->and($figures[0]['box'][0])->toBe(0.16);
});

test('가로선과 세로선만 격자로 모인 영역은 그래프로 보지 않는다', function () {
    $grid = '';
    foreach (range(0, 6) as $i) {
        $grid .= '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 50 '.(300 + $i * 20).' L 450 '.(300 + $i * 20).'"/>';
        $grid .= '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M '.(50 + $i * 60).' 300 L '.(50 + $i * 60).' 420"/>';
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($grid)))->toBe([]);
});

test('높이가 모두 같은 표의 음영 칸은 막대 그래프로 보지 않는다', function () {
    $cells = '';
    foreach (range(0, 7) as $i) {
        $cells .= vector_bar(50 + $i * 50, 300, 48, 20, 'rgb(85%, 85%, 85%)');
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($cells)))->toBe([]);
});

test('얇은 면으로 그린 표의 괘선은 막대로 세지 않는다', function () {
    $rules = '';
    foreach ([380, 300, 340, 200, 400, 150] as $i => $length) {
        $rules .= vector_bar(50, 300 + $i * 20, $length, 0.5);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($rules)))->toBe([]);
});

test('글자 윤곽을 도형으로 그린 굵은 글은 곡선이 많아도 그래프로 보지 않는다', function () {
    $glyph = static fn (int $i): string => '<path fill="rgb(0%, 0%, 0%)" d="M '.(50 + $i * 9).' 300 C '.(54 + $i * 9).' 296 '.(58 + $i * 9).' 300 '.(58 + $i * 9).' 306 C '.(54 + $i * 9).' 310 '.(50 + $i * 9).' 306 '.(50 + $i * 9).' 300 Z"/>';
    $text = implode('', array_map($glyph, range(0, 30)));

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($text)))->toBe([]);
});

test('왼쪽 끝이 같고 길이가 다른 가로 막대도 찾는다', function () {
    $bars = '';
    foreach ([40, 90, 60, 100, 30, 80] as $i => $length) {
        $bars .= vector_bar(100, 300 + $i * 16, $length, 10);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($bars)))->toHaveCount(1);
});

test('여러 갈래의 선을 한 경로로 그린 표 격자나 둥근 박스는 꺾은선으로 보지 않는다', function () {
    $grid = 'M 50 300 L 450 300 M 50 320 L 450 320 M 50 340 L 450 340 M 50 360 L 450 360 M 50 300 L 50 360 M 150 300 L 150 360 M 250 300 L 250 360 M 350 300 L 350 360';
    $rounded = 'M 60 500 L 440 500 C 450 500 450 500 450 510 L 450 590 C 450 600 450 600 440 600 L 60 600 C 50 600 50 600 50 590 L 50 510 C 50 500 50 500 60 500 Z';
    $svg = vector_svg('<path fill="none" stroke="rgb(0%, 0%, 0%)" d="'.$grid.'"/><path fill="none" stroke="rgb(0%, 0%, 0%)" d="'.$rounded.'"/>');

    expect((new PdfVectorFigureExtractor)->extract($svg))->toBe([]);
});

test('쪽 전체에 퍼진 도형 모음은 그래프로 보지 않는다', function () {
    $bars = '';
    foreach ([300, 700, 500, 900, 200, 800] as $index => $height) {
        $bars .= vector_bar(20 + $index * 80, 950 - $height, 40, $height);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($bars)))->toBe([]);
});

test('짧은 선분으로 끊어 그린 꺾은선도 비스듬한 선이 충분하면 그래프로 본다', function () {
    $segments = '';
    foreach (range(0, 9) as $i) {
        $segments .= '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M '.(100 + $i * 20).' '.(400 - ($i % 3) * 30).' L '.(120 + $i * 20).' '.(370 + (($i + 1) % 4) * 10).'"/>';
    }
    $axes = '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 420 L 320 420"/><path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 330 L 100 420"/>';

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($axes.$segments)))->toHaveCount(1);
});

test('같은 색 막대를 한 경로에 하위 경로로 묶어 그린 막대 그래프도 찾는다', function () {
    $series = static function (string $fill, array $heights, int $offset): string {
        $d = '';
        foreach ($heights as $i => $height) {
            $left = 100 + $i * 60 + $offset;
            $d .= "M {$left} 400 L ".($left + 20).' 400 L '.($left + 20).' '.(400 - $height)." L {$left} ".(400 - $height).' Z ';
        }

        return "<path fill=\"{$fill}\" d=\"{$d}\"/>";
    };
    $svg = vector_svg($series('rgb(30%, 30%, 30%)', [40, 80, 60], 0).$series('rgb(60%, 60%, 60%)', [90, 30, 70], 22));

    expect((new PdfVectorFigureExtractor)->extract($svg))->toHaveCount(1);
});

test('래스터 그림과 겹치는 도형 그래프는 한 영역으로 합치고 겹치지 않는 그림은 그대로 둔다', function () {
    $extractor = new PdfVectorFigureExtractor;
    $vector = [['box' => [0.2, 0.3, 0.5, 0.45], 'width' => 500.0, 'height' => 1000.0]];
    $raster = [
        ['box' => [0.4, 0.2, 0.6, 0.35], 'width' => 500.0, 'height' => 1000.0],
        ['box' => [0.1, 0.8, 0.5, 0.9], 'width' => 500.0, 'height' => 1000.0],
    ];

    $combined = $extractor->combine($raster, $vector);

    expect($combined)->toHaveCount(2)
        ->and($combined[0]['box'])->toBe([0.2, 0.2, 0.6, 0.45])
        ->and($combined[1]['box'])->toBe([0.1, 0.8, 0.5, 0.9]);
});

test('선분이 여섯 개뿐인 짧은 꺾은선 그래프도 비스듬한 선이 이어지면 찾는다', function () {
    $line = 'M 100 400 L 140 360 L 180 380 L 220 330 L 260 350 L 300 310 L 340 320';
    $axes = '<path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 420 L 340 420"/><path fill="none" stroke="rgb(0%, 0%, 0%)" d="M 100 300 L 100 420"/>';

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($axes.'<path fill="none" stroke="rgb(0%, 0%, 0%)" d="'.$line.'"/>')))->toHaveCount(1);
});

test('가로세로 직선만 이은 열린 테두리는 선분이 여러 개여도 꺾은선으로 보지 않는다', function () {
    $border = 'M 50 300 L 450 300 L 450 380 L 50 380 L 50 300 L 450 300';

    expect((new PdfVectorFigureExtractor)->extract(vector_svg('<path fill="none" stroke="rgb(0%, 0%, 0%)" d="'.$border.'"/>')))->toBe([]);
});

test('막대 경로 끝에 붙은 점만 있는 이동 명령은 무시하고 막대를 센다', function () {
    $d = '';
    foreach ([40, 80, 60, 90, 30, 70] as $i => $height) {
        $left = 100 + $i * 30;
        $d .= "M {$left} 400 L ".($left + 20).' 400 L '.($left + 20).' '.(400 - $height)." L {$left} ".(400 - $height).' Z ';
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg('<path fill="rgb(30%, 30%, 30%)" d="'.$d.'M 100 360"/>')))->toHaveCount(1);
});

test('글꼴 자체를 돌려 그린 세로 축 제목도 변환 행렬이 없어도 영역에 포함한다', function () {
    $title = '<g fill="rgb(0%, 0%, 0%)">';
    foreach ([380, 372, 364, 356] as $y) {
        $title .= "<use xlink:href=\"#glyph-0-1\" x=\"78\" y=\"{$y}\"/>";
    }
    $title .= '</g>';

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$title));

    expect($figures[0]['box'][0])->toBeLessThan(0.17);
});

test('돌려 쓴 글자 영역은 바로 아래의 캡션 줄까지 내려가지 않는다', function () {
    $dates = '<g fill="rgb(0%, 0%, 0%)"><use xlink:href="#glyph-0-1" x="120" y="412"/><use xlink:href="#glyph-0-1" x="124" y="408"/></g>';

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$dates));

    expect($figures[0]['box'][3])->toBeLessThan(0.416);
});

test('그래프 곁의 범례(색 네모와 오른쪽 글)를 영역에 포함한다', function () {
    $legend = vector_bar(240, 320, 20, 8, 'rgb(20%, 20%, 20%)').vector_bar(240, 334, 20, 8, 'rgb(60%, 60%, 60%)');
    foreach ([328, 342] as $y) {
        foreach ([0, 7, 14] as $step) {
            $legend .= vector_glyph(266 + $step, $y);
        }
    }

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$legend));

    expect($figures[0]['box'][2])->toBeGreaterThan(0.56);
});

test('색 네모가 하나뿐이면 범례로 보지 않는다', function () {
    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().vector_bar(240, 320, 20, 8).vector_glyph(266, 328)));

    expect($figures[0]['box'][2])->toBeLessThan(0.45);
});

test('그래프 바로 아래 캡션의 첫머리 짧은 덩어리는 눈금으로 보지 않는다', function () {
    // 막대 아래 y 412(그래프 끝 400)에 "짧은 덩어리 + 큰 틈 + 긴 문장"이 한 줄로 이어진다.
    $caption = vector_glyph(210, 412).vector_glyph(217, 412);
    foreach (range(0, 19) as $i) {
        $caption .= vector_glyph(250 + $i * 8, 412);
    }

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$caption));

    expect($figures[0]['box'][3])->toBe(0.4);
});

test('캡션 문장 중간의 세로로 어긋난 윗첨자도 눈금으로 보지 않는다', function () {
    $caption = vector_glyph(300, 412);
    foreach (range(0, 19) as $i) {
        $caption .= vector_glyph(100 + $i * 8, 408);
    }

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$caption));

    expect($figures[0]['box'][3])->toBe(0.4);
});

test('아래로 읽히는 세로 글자는 마지막 글자까지 아래쪽 영역에 포함한다', function () {
    $labels = '<g fill="rgb(0%, 0%, 0%)">';
    foreach ([408, 416, 424] as $y) {
        $labels .= "<use xlink:href=\"#glyph-0-1\" x=\"110\" y=\"{$y}\"/>";
    }
    $labels .= '</g>';

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$labels));

    expect($figures[0]['box'][3])->toBeGreaterThanOrEqual(0.432);
});

test('영역 바로 아래에 붙은 촘촘한 눈금 행은 길어도 영역에 포함하고 떨어진 캡션은 넣지 않는다', function () {
    $ticks = '';
    foreach (range(0, 27) as $i) {
        $ticks .= vector_glyph(100 + $i * 4, 406);
    }
    $caption = '';
    foreach (range(0, 29) as $i) {
        $caption .= vector_glyph(100 + $i * 4, 430);
    }

    $with_ticks = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$ticks));
    $with_caption = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$caption));

    expect($with_ticks[0]['box'][3])->toBeGreaterThanOrEqual(0.408)
        ->and($with_caption[0]['box'][3])->toBe(0.4);
});

function vector_line(float $x1, float $y1, float $x2, float $y2): string
{
    return "<path fill=\"none\" stroke=\"rgb(0%, 0%, 0%)\" d=\"M {$x1} {$y1} L {$x2} {$y2}\"/>";
}

test('같은 간격의 눈금이 붙은 축 선이 있으면 막대를 선으로만 그린 그래프도 찾는다', function () {
    $svg = vector_line(100, 300, 100, 400).vector_line(100, 400, 260, 400);
    foreach ([300, 325, 350, 375, 400] as $y) {
        $svg .= vector_line(98, $y, 100, $y);
    }
    foreach ([120, 160, 200] as $x) {
        $svg .= vector_line($x, 300, $x, 400);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($svg)))->toHaveCount(1);
});

test('눈금 없이 가로세로 선만 있는 표 모양은 그래프로 보지 않는다', function () {
    $svg = vector_line(100, 300, 100, 400).vector_line(100, 400, 260, 400);
    foreach ([320, 340, 360, 380] as $y) {
        $svg .= vector_line(100, $y, 260, $y);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($svg)))->toBe([]);
});

test('표 선 끝에 남은 0.6pt 끝마디는 눈금으로 세지 않는다', function () {
    $svg = vector_line(100, 400, 260, 400);
    foreach ([100, 130, 160, 190, 220, 260] as $x) {
        $svg .= vector_line($x, 300, $x, 400).vector_line($x, 400, $x, 400.6);
    }

    expect((new PdfVectorFigureExtractor)->extract(vector_svg($svg)))->toBe([]);
});

test('영역이 서로 겹치는 좌우 그래프는 한 그림으로 합친다', function () {
    $right = '';
    foreach ([40, 70, 55, 90, 30, 100] as $index => $height) {
        $right .= vector_bar(212 + $index * 20, 400 - $height, 12, $height);
    }
    // 두 그래프 사이에 걸친 돌려 쓴 축 제목
    $title = '<g fill="rgb(0%, 0%, 0%)"><use xlink:href="#glyph-0-1" x="206" y="380"/><use xlink:href="#glyph-0-1" x="206" y="372"/></g>';

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$right.$title));

    expect($figures)->toHaveCount(1)->and($figures[0]['box'][0])->toBe(0.2);
});

test('SVG가 아니면 빈 배열을 반환한다', function () {
    expect((new PdfVectorFigureExtractor)->extract(''))->toBe([]);
});

test('그래프 바로 위 문단의 마지막 짧은 줄은 라벨로 넣지 않는다', function () {
    // y 270의 긴 본문 줄 아래, 같은 왼쪽에서 시작하는 짧은 줄(y 288)은 문단 끝이다.
    $paragraph = implode('', array_map(static fn (int $i): string => vector_glyph(100 + $i * 8, 270), range(0, 19)));
    $tail = implode('', array_map(static fn (int $i): string => vector_glyph(100 + $i * 8, 288), range(0, 4)));

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$paragraph.$tail));

    expect($figures[0]['box'][1])->toBe(0.3);
});

test('그래프 아래 설명 줄의 오른쪽 끝에 떨어져 놓인 짧은 출처는 눈금으로 보지 않는다', function () {
    // 왼쪽의 긴 제목과 큰 틈을 두고 짧은 글 세 자가 같은 줄에 있다.
    $caption = '';
    foreach (range(0, 13) as $i) {
        $caption .= vector_glyph(60 + $i * 5, 416);
    }
    foreach (range(0, 2) as $i) {
        $caption .= vector_glyph(200 + $i * 5, 416);
    }

    $figures = (new PdfVectorFigureExtractor)->extract(vector_svg(vector_bars().$caption));

    expect($figures[0]['box'][3])->toBe(0.4);
});
