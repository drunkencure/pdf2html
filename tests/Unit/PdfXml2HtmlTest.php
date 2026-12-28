<?php

use Drunkencure\Pdf2Html\HangulBoundaryJudge;
use Drunkencure\Pdf2Html\PdfPageHints;
use Drunkencure\Pdf2Html\PdfTextCleaner;
use Drunkencure\Pdf2Html\PdfXml2Html;
use Symfony\Component\Process\Process;

/**
 * pdftohtml -xml 형식의 문서를 만든다.
 * 줄 형식: [top, left, width, 내용, 폰트 크기(기본 16)]
 *
 * @param  array<int, array<int, array{0:int, 1:int, 2:int, 3:string, 4?:int}>>  $pages
 */
function pdf_xml(array $pages): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml>';
    $declared = [];

    foreach ($pages as $index => $lines) {
        $xml .= sprintf('<page number="%d" top="0" left="0" height="1200" width="900">', $index + 1);

        foreach ($lines as $line) {
            $size = $line[4] ?? 16;
            if (! isset($declared[$size])) {
                $xml .= sprintf('<fontspec id="%d" size="%d" family="F" color="#000000"/>', $size, $size);
                $declared[$size] = true;
            }
            $xml .= sprintf(
                '<text top="%d" left="%d" width="%d" height="%d" font="%d">%s</text>',
                $line[0], $line[1], $line[2], $size + 4, $size, $line[3]
            );
        }

        $xml .= '</page>';
    }

    return $xml.'</pdf2xml>';
}

function pdf_html(array $pages): string
{
    return (new PdfXml2Html)->convert(pdf_xml($pages));
}

test('이어지는 줄은 하나의 문단으로 합친다', function () {
    $html = pdf_html([[
        [200, 100, 700, '첫 번째 줄은 오른쪽 끝까지'],
        [228, 100, 700, '이어지고 두 번째 줄도'],
        [256, 100, 300, '여기서 끝난다.'],
        [284, 100, 700, '새 문단이 시작된다'],
    ]]);

    expect($html)->toBe("<p>첫 번째 줄은 오른쪽 끝까지 이어지고 두 번째 줄도 여기서 끝난다.</p>\n<p>새 문단이 시작된다</p>");
});

test('줄 간격이 넓거나 들여쓰기가 있으면 문단을 나눈다', function () {
    $html = pdf_html([[
        [200, 100, 700, '가가'],
        [228, 100, 700, '나나'],
        [300, 100, 700, '다다.'],
        [328, 132, 668, '라라'],
        [356, 100, 700, '마마'],
    ]]);

    expect($html)->toBe("<p>가가 나나</p>\n<p>다다.</p>\n<p>라라 마마</p>");
});

test('목록 기호로 시작하는 줄은 새 문단이 된다', function () {
    $html = pdf_html([[
        [200, 100, 700, '다음과 같다'],
        [228, 100, 700, '① 첫째 항목'],
        [256, 100, 700, '② 둘째 항목'],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(3);
});

test('영어 단어의 줄 끝 하이픈은 이어 붙인다', function () {
    $html = pdf_html([[
        [200, 100, 700, 'knowledge manage-'],
        [228, 100, 700, 'ment system'],
    ]]);

    expect($html)->toBe('<p>knowledge management system</p>');
});

test('페이지 번호와 반복되는 머리말을 제거하고 페이지에 걸친 문단을 잇는다', function () {
    $page = fn (int $number, string $body) => [
        [40, 100, 300, "사내 규정집 {$number}"],
        [300, 100, 700, $body],
        [1150, 430, 40, "- {$number} -"],
    ];

    $html = pdf_html([$page(1, '앞 페이지에서 시작한 문장이'), $page(2, '다음 페이지로 이어진다')]);

    expect($html)->toBe('<p>앞 페이지에서 시작한 문장이 다음 페이지로 이어진다</p>');
});

test('여백 영역이라도 반복되지 않는 본문은 남긴다', function () {
    $html = pdf_html([[[40, 100, 700, '문서 제목']]]);

    expect($html)->toBe('<p>문서 제목</p>');
});

test('본문 영역의 숫자만 있는 줄은 지우지 않는다', function () {
    $html = pdf_html([[[600, 100, 40, '2026']]]);

    expect($html)->toBe('<p>2026</p>');
});

test('각주는 본문에서 분리해 문서 끝에 모은다', function () {
    $html = pdf_html([
        [
            [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며'],
            [1000, 100, 500, '1) 첫 번째 각주의 내용이', 11],
            [1018, 100, 200, '이어진다.', 11],
        ],
        [
            [300, 100, 700, '다음 페이지의 본문으로 계속 이어진다'],
        ],
    ]);

    expect($html)->toBe(implode("\n", [
        '<p>본문은 충분히 긴 문장으로 작성되어 있으며 다음 페이지의 본문으로 계속 이어진다</p>',
        '<hr>',
        '<p><strong>각주</strong></p>',
        '<p>1) 첫 번째 각주의 내용이 이어진다.</p>',
    ]));
});

test('번호로 시작하지 않는 하단의 작은 글씨는 각주로 보지 않는다', function () {
    $html = pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며'],
        [1000, 100, 500, '작은 설명 글', 11],
    ]]);

    expect($html)->not->toContain('각주')->toContain('작은 설명 글');
});

test('본문의 위첨자 번호는 sup 태그로 표시한다', function () {
    $html = pdf_html([[
        [200, 100, 200, '중요한 용어'],
        [196, 300, 8, '1)', 9],
        [200, 316, 400, '에 대한 설명이다'],
    ]]);

    expect($html)->toBe('<p>중요한 용어<sup>1)</sup> 에 대한 설명이다</p>');
});

test('2단 편집은 왼쪽 단을 먼저 읽는다', function () {
    $lines = [[150, 100, 700, '두 단을 가로지르는 제목', 24]];
    foreach (range(1, 6) as $i) {
        $lines[] = [200 + $i * 28, 80, 350, "왼쪽{$i}"];
        $lines[] = [200 + $i * 28, 480, 350, "오른쪽{$i}"];
    }

    $text = strip_tags(pdf_html([$lines]));

    expect(strpos($text, '제목'))->toBeLessThan(strpos($text, '왼쪽1'))
        ->and(strpos($text, '왼쪽6'))->toBeLessThan(strpos($text, '오른쪽1'));
});

test('간격이 벌어진 표 형태의 행은 합치지 않는다', function () {
    $html = pdf_html([[
        [200, 100, 80, '이름'], [200, 600, 80, '부서'],
        [228, 100, 80, '홍길동'], [228, 600, 80, '총무'],
    ]]);

    expect($html)->toBe("<p>이름 부서</p>\n<p>홍길동 총무</p>");
});

test('특수문자는 이스케이프하고 굵은 글씨는 유지한다', function () {
    $html = pdf_html([[[200, 100, 700, '<b>&lt;script&gt;</b> &amp; 본문']]]);

    expect($html)->toBe('<p><strong>&lt;script&gt;</strong> &amp; 본문</p>');
});

test('텍스트가 없는 문서는 빈 문자열을 반환한다', function () {
    expect(pdf_html([[]]))->toBe('');
});

test('해석할 수 없는 XML은 예외를 던진다', function () {
    (new PdfXml2Html)->convert('');
})->throws(RuntimeException::class);

test('줄 간격이 넓은 문서에서도 문단 안의 줄은 이어 붙인다', function () {
    $html = pdf_html([[
        [200, 100, 700, '가가'],
        [240, 100, 700, '나나'],
        [292, 100, 700, '다다'],
        [332, 100, 700, '라라'],
        [384, 100, 700, '마마'],
        [424, 100, 700, '바바'],
    ]]);

    expect($html)->toBe("<p>가가 나나</p>\n<p>다다 라라</p>\n<p>마마 바바</p>");
});

test('글꼴이 바뀌며 생긴 작은 틈에는 공백을 넣지 않는다', function () {
    $html = pdf_html([[
        [200, 100, 9, '2'],
        [200, 113, 300, '번째 문단입니다'],
    ]]);

    expect($html)->toBe('<p>2번째 문단입니다</p>');
});

test('여백에 걸친 긴 본문 줄은 형태가 반복되어도 지우지 않는다', function () {
    $sentence = fn (int $number) => "{$number}번째 문단입니다. 지식 관리 시스템은 조직의 문서를 모으고 분류하여 필요한 사람이 쉽게 찾도록 돕는";

    $html = pdf_html([[[100, 50, 800, $sentence(1)]], [[100, 50, 800, $sentence(2)]]]);

    expect($html)->toContain('1번째 문단')->toContain('2번째 문단');
});

test('본문보다 큰 글씨는 크기에 따라 제목 태그가 되고 여러 줄 제목은 합친다', function () {
    $html = pdf_html([[
        [150, 100, 500, '큰 제목의 첫 줄과 ', 27],
        [186, 100, 300, '둘째 줄', 27],
        [300, 100, 400, '중제목', 20],
        [350, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 제목보다 글자가 작다', 17],
    ]]);

    expect($html)->toBe(implode("\n", [
        '<h2>큰 제목의 첫 줄과 둘째 줄</h2>',
        '<h3>중제목</h3>',
        '<p>본문은 충분히 긴 문장으로 작성되어 있으며 제목보다 글자가 작다</p>',
    ]));
});

test('줄 끝 공백이 있는 문서는 공백이 없는 한글 줄을 붙여 쓴다', function () {
    $html = pdf_html([[
        [200, 100, 700, '한빛독서회 토'],
        [228, 100, 700, '론모임에서 발표한 '],
        [256, 100, 700, '내용을 정리해서 '],
        [284, 100, 300, '공유한다'],
    ]]);

    expect($html)->toBe('<p>한빛독서회 토론모임에서 발표한 내용을 정리해서 공유한다</p>');
});

test('공백이 별도 조각인 문서에서도 단어 사이 공백을 유지한다', function () {
    $html = pdf_html([[
        [200, 100, 700, '첫째 낱말'], [200, 800, 5, ' '],
        [228, 100, 700, '둘째 낱말'], [228, 800, 5, ' '],
        [256, 100, 300, '셋째 낱말'],
    ]]);

    expect($html)->toBe('<p>첫째 낱말 둘째 낱말 셋째 낱말</p>');
});

test('길어도 본문보다 작은 글씨로 반복되는 꼬리말은 제거한다', function () {
    $page = fn (int $number, string $body) => [
        [300, 100, 700, $body, 17],
        [1150, 100, 700, "한빛독서회 토론모임 참여율 감소 과정과 그 실제적 원인은 무엇인가: 사례를 포함하여 | {$number}", 12],
    ];

    $html = pdf_html([
        $page(89, '앞 페이지에서 시작한 문장은 충분히 길게 작성되어 있고'),
        $page(91, '다음 페이지에서도 같은 문장이 계속해서 이어지고 있다'),
    ]);

    expect($html)->not->toContain('참여율')->and(substr_count($html, '<p>'))->toBe(1);
});

test('다음 페이지로 넘어간 각주는 앞 각주에 이어 붙인다', function () {
    $html = pdf_html([
        [
            [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 생태계', 17],
            [1000, 100, 600, '2 당시 회의 결과는 다음과 같다. 아직은', 14],
        ],
        [
            [300, 100, 700, '전문가가 아닌 주민이라는 본문이 계속 이어진다', 17],
            [900, 118, 600, '공동연구가 아니라는 설명이', 14],
            [921, 118, 600, '3) 이어지는 내용이다', 14],
        ],
    ]);

    expect($html)->toBe(implode("\n", [
        '<p>본문은 충분히 긴 문장으로 작성되어 있으며 생태계 전문가가 아닌 주민이라는 본문이 계속 이어진다</p>',
        '<hr>',
        '<p><strong>각주</strong></p>',
        '<p>2 당시 회의 결과는 다음과 같다. 아직은 공동연구가 아니라는 설명이 3) 이어지는 내용이다</p>',
    ]));
});

test('문장 끝의 "다."가 다음 줄로 넘어간 것은 목록 기호로 보지 않는다', function () {
    $html = pdf_html([[
        [200, 100, 700, '모임 바깥에서 일어났'],
        [228, 100, 700, '다. 동아리를 처음 해보는 학생들이'],
        [256, 100, 300, '나섰다.'],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(1);
});

test('각주 번호는 같은 페이지의 각주와 서로 링크한다', function () {
    // 페이지마다 각주 번호가 1부터 다시 시작해도 각각 연결되어야 한다.
    $page = fn (string $body, string $note) => [
        [300, 100, 200, $body, 16],
        [296, 300, 8, '1', 9],
        [300, 320, 480, '에 대한 설명이 이어지는 본문이다.', 16],
        [1000, 100, 500, "1 {$note}", 11],
    ];

    $html = pdf_html([$page('첫째 용어', '첫 각주'), $page('둘째 용어', '둘째 각주')]);

    expect($html)
        ->toContain('첫째 용어<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup>')
        ->toContain('둘째 용어<sup><a id="pdf-fnref-2" href="#pdf-fn-2">1</a></sup>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 첫 각주</p>')
        ->toContain('<p id="pdf-fn-2"><a href="#pdf-fnref-2">1</a> 둘째 각주</p>');
});

test('장마다 각주 번호가 다시 시작하면 각주 목록에 장 제목을 넣는다', function () {
    $page = fn (string $title, string $body, string $note) => [
        [200, 100, 300, $title, 28],
        [300, 100, 200, $body, 16],
        [296, 300, 8, '1', 9],
        [300, 320, 480, '에 대한 설명이 이어지는 본문이다.', 16],
        [1000, 100, 500, "1 {$note}", 11],
    ];

    $html = pdf_html([$page('첫째 장', '첫째 용어', '첫 각주'), $page('둘째 장', '둘째 용어', '둘째 각주')]);

    expect($html)->toContain(implode("\n", [
        '<p><strong>첫째 장</strong></p>',
        '<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 첫 각주</p>',
        '<p><strong>둘째 장</strong></p>',
        '<p id="pdf-fn-2"><a href="#pdf-fnref-2">1</a> 둘째 각주</p>',
    ]));
});

test('ctype 확장이 없는 서버에서도 각주 목록을 만든다', function () {
    // 개발용 의존성에는 ctype을 대신하는 패키지가 있어서, 이 패키지의 소스만 불러와 확인한다.
    $code = <<<'PHP'
        spl_autoload_register(static function (string $class): void {
            require $_SERVER['argv'][1].'/'.str_replace(['Drunkencure\\Pdf2Html\\', '\\'], ['', '/'], $class).'.php';
        });
        $notes = [
            1 => ['html' => '1 첫 각주', 'label' => '1', 'linked' => false],
            2 => ['html' => '* 별표 각주', 'label' => '*', 'linked' => false],
        ];
        $linker = (new ReflectionClass(Drunkencure\Pdf2Html\PdfNoteLinker::class))->newInstanceWithoutConstructor();
        echo implode('|', $linker->group_notes_by_chapter($linker->render_notes($notes, [1, 2]), $notes, [1, 2], []));
        PHP;
    $process = new Process([PHP_BINARY, '-d', 'disable_functions=ctype_digit', '-r', $code, '--', dirname(__DIR__, 2).'/src']);
    $process->run();

    expect($process->getOutput())->toBe('<p>1 첫 각주</p>|<p>* 별표 각주</p>');
});

test('본문에서 번호를 찾지 못한 각주는 링크를 만들지 않는다', function () {
    $html = pdf_html([[
        [300, 100, 700, '위첨자가 없는 본문이다'],
        [1000, 100, 500, '1 각주 내용', 11],
    ]]);

    expect($html)->toContain('<p>1 각주 내용</p>')->not->toContain('<a ');
});

test('여백보다 조금 안쪽에 있는 홀짝 꼬리말은 각주가 아니라 제거한다', function () {
    $pages = [];
    foreach (range(60, 64) as $number) {
        $footer = $number % 2 === 0
            ? [[1052, 140, 15, (string) $number, 15], [1054, 157, 250, '  |  2020년 운영자 연수회 자료집1', 12]]
            : [[1054, 500, 100, '경기 분관 활동 보고  |  ', 12], [1052, 729, 15, (string) $number, 15]];

        // 도우미의 페이지 높이는 1200이므로 1052는 아래에서 약 12% 위치다.
        $pages[] = [[300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 계속 이어지는 내용이다', 17], ...$footer];
    }

    expect(pdf_html($pages))->not->toContain('각주')->not->toContain('자료집')->not->toContain('활동 보고');
});

test('쪽 번호와 구분선으로 시작하는 작은 글씨는 각주로 보지 않는다', function () {
    $html = pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며', 17],
        [950, 100, 300, '60 | 자료집', 12],
    ]]);

    expect($html)->not->toContain('각주');
});

test('쪽마다 각주 들여쓰기가 달라도 본문에 번호가 있으면 새 각주로 본다', function () {
    $html = pdf_html([
        [
            [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며', 17],
            [1000, 100, 600, '3 앞쪽의 각주', 14],
        ],
        [
            [300, 100, 200, '다음 쪽의 용어', 17],
            [296, 300, 8, '1', 9],
            [300, 320, 480, '설명이 포함된 본문이 계속 이어진다', 17],
            [900, 122, 500, '1 들여 쓴 새 각주', 14],
        ],
    ]);

    expect($html)
        ->toContain('<p>3 앞쪽의 각주</p>')
        ->toContain('<p id="pdf-fn-2"><a href="#pdf-fnref-2">1</a> 들여 쓴 새 각주</p>');
});

/** 글꼴 이름을 바꿔 가며 한 줄씩 담은 XML을 만든다. */
function pdf_font_xml(string $body_family, string $other_family): string
{
    return '<pdf2xml><page number="1" top="0" left="0" height="1200" width="900">'
        .'<fontspec id="0" size="17" family="'.$body_family.'"/><fontspec id="1" size="17" family="'.$other_family.'"/>'
        .'<text top="300" left="100" width="200" height="20" font="1">강조한 문장.</text>'
        .'<text top="300" left="308" width="492" height="20" font="0">본문은 충분히 긴 문장으로 작성되어 있으며 계속 이어진다.</text>'
        .'</page></pdf2xml>';
}

test('굵은 글씨 속성이 없어도 글꼴 이름으로 강조를 알아낸다', function (string $body, string $other) {
    // 명조/고딕 표시는 여기서 보지 않는다.
    $html = preg_replace('#</?span[^>]*>#', '', (new PdfXml2Html)->convert(pdf_font_xml($body, $other)));

    expect($html)->toContain('<strong>강조한 문장.</strong> 본문은');
})->with([
    '명조 본문의 고딕' => ['ABCDEF+YDVYMjOStd32', 'GHIJKL+YDVYGOStd32'],
    '대소문자가 다른 명조 이름' => ['ABCDEF+SMSMyungJoStd-Regular', 'GHIJKL+SMJGothicStd-Regular'],
    '이름에 Bold가 있는 글꼴' => ['ABCDEF+NotoSans-Regular', 'GHIJKL+NotoSans-Bold'],
]);

test('단순히 다른 글꼴은 강조로 보지 않는다', function () {
    expect((new PdfXml2Html)->convert(pdf_font_xml('MalgunGothic', 'TimesNewRoman')))->not->toContain('<strong>');
});

test('조금만 들여 쓴 줄도 새 문단으로 본다', function () {
    $html = pdf_html([[[200, 100, 700, '앞 문단의 마지막 줄이다.', 17], [233, 113, 687, '들여 쓴 새 문단', 17]]]);

    expect(substr_count($html, '<p>'))->toBe(2);
});

test('박스 안의 글은 따로 묶고 박스의 각주는 박스 안에 모아 연결한다', function () {
    $lines = [
        [100, 100, 200, '바깥 용어', 17],
        [96, 300, 8, '1', 9],
        [100, 320, 480, '설명이 이어지는 바깥 본문이다.', 17],
        [400, 130, 200, '박스 용어', 17],
        [396, 330, 8, '1', 9],
        [400, 350, 400, '설명이 이어지는 박스 본문이다.', 17],
        [700, 130, 500, '1 박스 각주', 14],
        [1000, 100, 500, '1 바깥 각주', 14],
    ];
    // 좌표는 페이지(900x1200)에 대한 비율이다.
    $box = [0.1, 0.25, 0.9, 0.65];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(boxes: [0 => [$box]]));

    expect($html)->toContain(implode("\n", [
        '<div class="c-framed-box">',
        '<p>박스 용어<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup> 설명이 이어지는 박스 본문이다.</p>',
        '<hr>',
        '<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 박스 각주</p>',
        '</div>',
    ]))
        ->toContain('바깥 용어<sup><a id="pdf-fnref-2" href="#pdf-fn-2">1</a></sup>')
        ->toEndWith('<p id="pdf-fn-2"><a href="#pdf-fnref-2">1</a> 바깥 각주</p>');
});

test('여러 페이지에 걸친 박스는 하나로 합치고 문장을 잇는다', function () {
    $html = (new PdfXml2Html)->convert(pdf_xml([
        [[900, 130, 640, '박스에서 시작한 문장은 다음 쪽으로', 17]],
        [[200, 130, 640, '넘어가서도 계속 이어진다', 17]],
    ]), new PdfPageHints(boxes: [0 => [[0.1, 0.7, 0.9, 0.85]], 1 => [[0.1, 0.12, 0.9, 0.4]]]));

    expect($html)->toBe("<div class=\"c-framed-box\">\n<p>박스에서 시작한 문장은 다음 쪽으로 넘어가서도 계속 이어진다</p>\n</div>");
});

test('전각 괄호를 쓰는 각주 번호도 서로 링크한다', function () {
    $html = pdf_html([[
        [300, 100, 200, '전시회였다.', 15],
        [296, 300, 12, '3）', 9],
        [300, 314, 480, '다음 설명이 이어지는 본문이다.', 15],
        [1000, 100, 500, "3）\u{3000}각주 내용", 12],
    ]]);

    expect($html)
        ->toContain('전시회였다.<sup><a id="pdf-fnref-1" href="#pdf-fn-1">3）</a></sup>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">3</a>） 각주 내용</p>');
});

test('본문보다 조금만 작은 글씨는 같은 번호의 위첨자가 있으면 각주로 본다', function () {
    $html = pdf_html([
        [
            [300, 100, 200, '첫 용어', 15],
            [296, 300, 8, '1', 9],
            [300, 320, 480, '설명이 포함된 본문은 다음 쪽으로', 15],
            [1000, 100, 600, '1 본문과 크기가 비슷한 각주는', 14],
        ],
        [
            [300, 100, 700, '계속해서 이어지는 내용이다', 15],
            [1000, 118, 600, '다음 쪽까지 이어진다', 14],
        ],
    ]);

    expect($html)
        ->toContain('<p>첫 용어<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup> 설명이 포함된 본문은 다음 쪽으로 계속해서 이어지는 내용이다</p>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 본문과 크기가 비슷한 각주는 다음 쪽까지 이어진다</p>');
});

test('본문보다 조금만 작은 글씨는 짝이 되는 위첨자가 없으면 각주로 보지 않는다', function (array $lines) {
    expect(pdf_html([$lines]))->not->toContain('각주</strong>')->not->toContain('<a ');
})->with([
    '위첨자 없음' => [[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 계속 이어진다', 15],
        [1000, 100, 500, '1 조금 작은 인용문', 14],
    ]],
    '다른 번호의 위첨자' => [[
        [300, 100, 200, '용어', 15],
        [296, 300, 8, '2', 9],
        [300, 320, 480, '설명이 충분히 길게 이어지는 본문이다', 15],
        [1000, 100, 500, '1 조금 작은 목록 항목', 14],
    ]],
]);

test('전각 괄호 각주 안에서 숫자로 시작하는 줄은 새 각주로 나누지 않는다', function () {
    $html = pdf_html([[
        [300, 100, 200, '첫 용어', 15],
        [296, 300, 12, '1）', 9],
        [300, 314, 480, '설명이 충분히 길게 이어지는 본문이며 각주보다 훨씬 많은 글자를 담고 있어서 본문 크기로 판단된다', 15],
        [1000, 100, 600, '1） 행사가 열린 날 오후', 12],
        [1018, 124, 300, '1시 열린 안내 방송 내용', 12],
    ]]);

    expect($html)->toContain('<a href="#pdf-fnref-1">1</a>） 행사가 열린 날 오후 1시 열린 안내 방송 내용</p>');
});

test('쪽 번호 글자가 읽히지 않아도 구분선이 있는 꼬리말은 제거한다', function () {
    // 일부 PDF는 글꼴 문제로 특정 쪽 번호 숫자가 추출되지 않는다.
    $page = fn (string $footer) => [
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 계속 이어지는', 15],
        [1150, 100, 400, $footer, 14],
    ];

    $html = pdf_html([
        $page('상반기 행사를 돌아보며  |  7'),
        $page('  |  2020년 발표 자료'),
        $page('상반기 행사를 돌아보며  |  '),
        $page('10  |  2020년 발표 자료'),
    ]);

    expect($html)->not->toContain('|')->and(substr_count($html, '<p>'))->toBe(1);
});

test('구분선이 없는 여백 문구는 숫자 유무가 다르면 같은 꼬리말로 보지 않는다', function () {
    $html = pdf_html([
        [[1150, 100, 400, '참고 자료 3', 15]],
        [[1150, 100, 400, '참고 자료', 15]],
    ]);

    expect($html)->toContain('참고 자료 3')->toContain('참고 자료');
});

test('구분선이 있어도 한 번만 나온 여백 문구는 남긴다', function () {
    $html = pdf_html([[[1150, 100, 400, '이름 | 소속', 15]], [[300, 100, 400, '본문', 15]]]);

    expect($html)->toContain('이름 | 소속');
});

test('페이지 밖에 남아 있는 글자는 결과에서 제외한다', function () {
    // 펼침면을 한 쪽씩 자른 PDF에는 옆 쪽의 글이 화면 밖에 같은 높이로 남아 있다.
    $html = pdf_html([[
        [200, -800, 700, '옆 쪽의 첫 줄'],
        [200, 100, 700, '이 쪽의 첫 줄은'],
        [228, -800, 700, '옆 쪽의 둘째 줄'],
        [228, 100, 300, '이어진다'],
        [256, 950, 100, '오른쪽 밖의 글'],
        [1300, 100, 100, '아래쪽 밖의 글'],
        [-100, 100, 100, '위쪽 밖의 글'],
    ]]);

    expect($html)->toBe('<p>이 쪽의 첫 줄은 이어진다</p>');
});

test('페이지 경계에 일부가 걸친 글자는 남긴다', function () {
    expect(pdf_html([[[200, 850, 300, '걸친 글']]]))->toContain('걸친 글');
});

test('굵은 글씨 안에서 줄이 바뀌어도 영어 하이픈을 잇고 공백은 태그 밖에 둔다', function () {
    $html = pdf_html([[
        [200, 100, 700, '<b>도서목록 pre-</b>'],
        [228, 100, 300, '<b>publication 상황 </b>'],
    ]]);

    expect($html)->toBe('<p><strong>도서목록 prepublication 상황</strong></p>');
});

/** 본문과 맨 아래의 여백 줄 하나로 된 한 쪽짜리 문서를 만든다. */
function pdf_with_bottom_line(string $text, int $size = 12, int $top = 1100): string
{
    return pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주나 꼬리말보다 글자가 많아서 본문 크기로 판단된다', 15],
        [328, 100, 300, '끝나는 문장이다.', 15],
        [$top, 100, 500, $text, $size],
    ]]);
}

test('한 쪽짜리 문서에서도 외따로 떨어진 꼬리말은 제거한다', function (string $footer) {
    expect(pdf_with_bottom_line($footer))->toBe('<p>본문은 충분히 긴 문장으로 작성되어 있으며 각주나 꼬리말보다 글자가 많아서 본문 크기로 판단된다 끝나는 문장이다.</p>');
})->with([
    '번호 | 제목' => ['6 | 2020 운영자 연수회 자료집 3'],
    '제목 | 번호' => ['독서동아리 운영과 소모임 | 65'],
    '번호 • 제목' => ['14 • 2020 책마루 연수회 자료집 3'],
    '번호 연도 자료집' => ['188 2020 책마루한빛모임 운영자 연수회 자료집'],
    '번호 연도 제목' => ['188 2020 책마루한빛모임 운영자 결정 모음'],
    '제목 번호' => ['도서분류법에 대한 해석을 우려하며 455'],
    '인쇄 표식' => ['책1.indb 41 2020-01-01 오후 1:00:00'],
]);

test('꼬리말처럼 보이지 않는 맨 아래 줄은 남긴다', function (string $text, int $size, int $top) {
    expect(pdf_with_bottom_line($text, $size, $top))->toContain(htmlspecialchars($text, ENT_QUOTES));
})->with([
    '번호로 시작하는 각주' => ['3 같은 책, 해당 부분의 설명 49', 12, 1100],
    '마침표로 끝나는 각주 설명' => ['자세한 내용은 같은 책 49쪽.', 12, 1100],
    '본문 크기의 줄' => ['올해 신청한 인원은 모두 35', 15, 1100],
    '가장자리가 아닌 줄' => ['올해 신청한 인원은 모두 35', 12, 900],
    '연도가 아닌 번호로 시작하는 줄' => ['35 명이 참석한 회의', 12, 1100],
]);

test('앞줄에 바로 이어지는 맨 아래 줄은 숫자로 끝나도 남긴다', function () {
    $html = pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주나 꼬리말보다 글자가 많아서 본문 크기로 판단된다', 15],
        [1082, 100, 600, '긴 설명이 이어지고 있으며', 12],
        [1100, 100, 300, '참석자는 모두 35', 12],
    ]]);

    expect($html)->toContain('참석자는 모두 35');
});

test('본문 오른쪽 끝에 맞춘 짧은 줄은 오른쪽 정렬한다', function () {
    $html = pdf_html([[
        [200, 680, 120, '김필자'],
        [260, 100, 700, '본문은 오른쪽 끝까지 이어지는 긴 줄이고'],
        [288, 100, 700, '두 번째 줄도 끝까지 이어진 다음에'],
        [316, 100, 200, '끝난다.'],
    ]]);

    expect($html)->toBe(implode("\n", [
        '<p style="text-align: right;">김필자</p>',
        '<p>본문은 오른쪽 끝까지 이어지는 긴 줄이고 두 번째 줄도 끝까지 이어진 다음에 끝난다.</p>',
    ]));
});

test('오른쪽 정렬이 이어지면 줄마다 나누고 다음 본문과 합치지 않는다', function () {
    $html = pdf_html([[
        [200, 680, 120, '김필자'],
        [228, 560, 240, '2020년 1월 2일'],
        [256, 100, 700, '본문은 오른쪽 끝까지 이어지는 긴 줄이고'],
        [284, 100, 700, '두 번째 줄도 끝까지 이어진다'],
    ]]);

    expect(substr_count($html, 'text-align: right'))->toBe(2)->and(substr_count($html, '<p'))->toBe(3);
});

test('오른쪽 정렬이 아닌 줄은 정렬을 지정하지 않는다', function (array $lines) {
    expect(pdf_html([$lines]))->not->toContain('text-align');
})->with([
    '들여 쓴 꽉 찬 줄' => [[[200, 130, 670, '들여 쓴 첫 줄'], [228, 100, 700, '이어지는 줄'], [256, 100, 700, '이어지는 줄']]],
    '가운데에 있는 짧은 줄' => [[[200, 400, 120, '가운데'], [260, 100, 700, '긴 줄'], [288, 100, 700, '긴 줄']]],
    '기준이 될 본문 줄이 없는 쪽' => [[[200, 100, 200, '짧은 제목'], [260, 680, 120, '이름']]],
    '표의 행' => [[[200, 600, 40, '합계'], [200, 760, 40, '35'], [260, 100, 700, '긴 줄'], [288, 100, 700, '긴 줄']]],
]);

test('그림 옆에 흐르는 좁은 본문과 그래프 숫자는 오른쪽 정렬하지 않는다', function (array $lines) {
    expect(pdf_html([[...$lines, [400, 100, 700, '긴 줄'], [428, 100, 700, '긴 줄']]]))->not->toContain('text-align');
})->with([
    '시작 위치가 같은 줄의 묶음' => [[[200, 500, 300, '그림 옆의 좁은 본문이'], [228, 500, 300, '여러 줄로 이어지고']]],
    '글자가 없는 숫자' => [[[200, 740, 60, '250%']]],
]);

/** 후주 검증에 쓰는 본문 한 쪽. 위첨자 번호 두 개가 있다. */
function pdf_page_with_references(string $first, string $second): array
{
    return [
        [300, 100, 200, '첫 용어', 17],
        [296, 300, 12, $first, 9],
        [300, 314, 200, '다음 용어', 17],
        [296, 514, 12, $second, 9],
        [300, 528, 270, '설명이 충분히 길게 이어지는 본문이다.', 17],
    ];
}

test('후주 제목 아래의 주석은 문서 끝에 모으고 본문 번호와 링크한다', function () {
    $html = pdf_html([
        pdf_page_with_references('1', '2'),
        [
            [200, 100, 60, '후주', 18],
            [260, 100, 700, '1 첫 번째 후주는 두 줄에 걸쳐', 15],
            [286, 118, 600, '이어진다.', 15],
            [312, 100, 400, '2 두 번째 후주', 15],
        ],
        [[200, 118, 400, '다음 쪽까지 이어진다.', 15]],
    ]);

    expect($html)
        ->toContain('첫 용어<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup>')
        ->toEndWith(implode("\n", [
            '<hr>',
            '<p><strong>후주</strong></p>',
            '<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 첫 번째 후주는 두 줄에 걸쳐 이어진다.</p>',
            '<p id="pdf-fn-2"><a href="#pdf-fnref-2">2</a> 두 번째 후주 다음 쪽까지 이어진다.</p>',
        ]));
});

test('로마 숫자를 쓰는 미주도 링크한다', function () {
    $html = pdf_html([
        pdf_page_with_references('i', 'ii'),
        [[200, 100, 60, '미주', 18], [260, 100, 400, "i\u{3000}첫 미주", 15], [286, 100, 400, "ii\u{3000}둘째 미주", 15]],
    ]);

    expect($html)->toContain('<strong>미주</strong>')->and(substr_count($html, 'id="pdf-fnref-'))->toBe(2);
});

test('번호 목록이 따라오지 않는 후주라는 낱말은 본문이다', function () {
    $html = pdf_html([[[200, 100, 60, '후주', 17], [260, 100, 700, '이 낱말은 본문의 소제목일 뿐이다', 17]]]);

    expect($html)->not->toContain('<hr>')->toContain('이 낱말은');
});

test('본문과 같은 크기의 별표도 같은 쪽의 별표 주석과 링크한다', function (string $before, string $after) {
    $html = pdf_html([[
        [300, 100, 700, "{$before}*{$after} 설명이 이어지는 본문이다", 17],
        [1000, 100, 500, '* 별표 주석 내용', 14],
    ]]);

    expect($html)->toContain('<sup><a id="pdf-fnref-1" href="#pdf-fn-1">*</a></sup>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">*</a> 별표 주석 내용</p>');
})->with([
    '낱말과 조사 사이' => ['원탁토의', '를'],
    '따옴표 뒤' => ['‘도서관을 찾은 아이의 질문’', '처럼'],
    '문장 끝' => ['사람도 있다.', ''],
]);

test('따로 떨어진 별표 조각도 별표 주석과 링크한다', function () {
    $html = pdf_html([[
        [300, 100, 200, '지난 활동', 17], [300, 306, 8, '*', 17], [300, 320, 400, '평가를 정리한 본문이다', 17],
        [1000, 100, 500, '* 별표 주석 내용', 14],
    ]]);

    expect($html)->toContain('지난 활동<sup><a id="pdf-fnref-1" href="#pdf-fn-1">*</a></sup>');
});

test('이름을 가린 별표는 주석 링크로 쓰지 않는다', function (string $name) {
    $html = pdf_html([[
        [300, 100, 700, "{$name} 씨가 참석한 회의였다", 17],
        [1000, 100, 500, '* 별표 주석 내용', 14],
    ]]);

    expect($html)->not->toContain('<a ')->toContain($name);
})->with(['홍*동', '가나*', '다*']);

test('참조가 없는 별표 목록은 각주로 옮기지 않는다', function () {
    $lines = [[200, 100, 700, '더 읽을거리를 소개하는 충분히 긴 본문 문장이며 본문 크기를 정한다', 17]];
    foreach (range(1, 5) as $i) {
        $lines[] = [600 + $i * 60, 100, 500, "* 참고 문헌 {$i}", 14];
    }

    expect(pdf_html([$lines]))->not->toContain('각주')->not->toContain('<hr>');
});

test('같은 긴 줄이 겹친 쪽은 화면에 보이는 글자만 남긴다', function () {
    $lines = [];
    foreach (range(1, 10) as $i) {
        $text = "화면에 겹쳐 있는 충분히 긴 문장의 {$i}번째 줄이다";
        $lines[] = [100 + $i * 60, 100, 600, $text, 16];
        $lines[] = [130 + $i * 60, 80, 600, $text, 16];
    }
    $xml = pdf_xml([$lines]);
    $converter = new PdfXml2Html;

    expect($converter->pages_with_hidden_layers($xml))->toBe([0]);

    // 첫 번째 복사본의 위치에만 글리프가 있다. 좌표는 페이지(900x1200)에 대한 비율이다.
    $glyphs = [];
    foreach (range(1, 10) as $i) {
        foreach (range(0, 39) as $k) {
            $glyphs[] = [(100 + $k * 15) / 900, (100 + $i * 60 + 15) / 1200];
        }
    }
    $html = $converter->convert($xml, new PdfPageHints(visible_glyphs: [0 => $glyphs]));

    expect(substr_count($html, '1번째 줄'))->toBe(1)->and(substr_count($html, '10번째 줄'))->toBe(1);
});

test('목차처럼 쪽 전체가 조금 어긋나게 두 벌 그려졌으면 뒤의 복사본을 지운다', function () {
    $lines = [[60, 100, 300, '목차', 16]];
    foreach (range(1, 8) as $i) {
        $text = "목차에 겹쳐 있는 충분히 긴 항목의 {$i}번째 줄이다";
        $lines[] = [100 + $i * 60, 100, 600, $text, 16];
        $lines[] = [103 + $i * 60, 70, 600, $text, 16];
        $lines[] = [100 + $i * 60, 720, 80, "… {$i}", 16];
        $lines[] = [103 + $i * 60, 690, 80, "… {$i}", 16];
    }
    $lines[] = [700, 100, 600, '겹치지 않은 충분히 긴 마지막 항목의 줄이다', 16];

    $html = pdf_html([$lines]);

    foreach (range(1, 8) as $i) {
        expect(substr_count($html, "{$i}번째 줄이다"))->toBe(1);
    }
    expect($html)->toContain('겹치지 않은 충분히 긴 마지막 항목');
});

test('어긋나게 겹친 복사본은 나중에 그려진 쪽을 남긴다', function () {
    $lines = [];
    foreach (range(1, 6) as $i) {
        $lines[] = [100 + $i * 60, 100, 600, "가려진 쪽의 충분히 긴 항목 {$i}번째 줄이다", 16];
    }
    foreach (range(1, 6) as $i) {
        $lines[] = [103 + $i * 60, 70, 600, "가려진 쪽의 충분히 긴 항목 {$i}번째 줄이다", 16];
    }
    $xml = pdf_xml([$lines]);
    $document = new DOMDocument;
    $document->loadXML($xml);
    $method = new ReflectionMethod(PdfTextCleaner::class, 'remove_shifted_page_copies');
    $method->invoke(new PdfTextCleaner, $document);

    $lefts = array_map(fn (DOMElement $node): string => $node->getAttribute('left'), iterator_to_array($document->getElementsByTagName('text')));

    expect($lefts)->toHaveCount(6)->and(array_unique($lefts))->toBe([0 => '70']);
});

test('표 머리글처럼 멀리 떨어져 반복되는 줄은 지우지 않는다', function () {
    $lines = [];
    foreach (range(1, 6) as $i) {
        foreach ([100, 400, 700] as $top) {
            $lines[] = [$top + $i * 20, 100, 300, "표 머리글로 반복되는 충분히 긴 이름 {$i}", 16];
        }
    }

    expect(substr_count(pdf_html([$lines]), '충분히 긴 이름 1'))->toBe(3);
});

test('일부 줄만 겹친 본문은 지우지 않는다', function () {
    $lines = [];
    foreach (range(1, 6) as $i) {
        $lines[] = [100 + $i * 30, 100, 600, "같은 줄이 붙어서 반복되는 충분히 긴 문장 {$i}", 16];
        $lines[] = [103 + $i * 30, 70, 600, "같은 줄이 붙어서 반복되는 충분히 긴 문장 {$i}", 16];
    }
    foreach (range(1, 14) as $i) {
        $lines[] = [500 + $i * 40, 100, 600, "겹치지 않은 충분히 긴 본문의 {$i}번째 줄이다", 16];
    }

    expect(substr_count(pdf_html([$lines]), '같은 줄이 붙어서 반복되는 충분히 긴 문장 1'))->toBeGreaterThan(1);
});

test('겹친 줄이 적은 문서는 숨은 글자 검사 대상이 아니다', function () {
    $line = '표에서 반복되는 충분히 긴 항목의 이름입니다';

    expect((new PdfXml2Html)->pages_with_hidden_layers(pdf_xml([[[200, 100, 300, $line], [300, 100, 300, $line]]])))->toBe([]);
});

test('글리프의 같은 위치는 가장 많이 맞는 줄 하나만 차지한다', function () {
    $lines = [];
    foreach (range(1, 10) as $i) {
        $text = "화면에 겹쳐 있는 충분히 긴 문장의 {$i}번째 줄이다";
        $lines[] = [100 + $i * 60, 100, 600, $text, 16];
        $lines[] = [130 + $i * 60, 80, 600, $text, 16];
    }
    // 한 줄만큼 어긋나 1번째 줄의 글리프 위치에 겹친 더 짧은 복사본
    $lines[] = [158, 100, 300, '어긋난 짧은 복사본 줄', 16];

    $glyphs = [];
    foreach (range(1, 10) as $i) {
        foreach (range(0, 39) as $k) {
            $glyphs[] = [(100 + $k * 15) / 900, (100 + $i * 60 + 13) / 1200];
        }
    }

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(visible_glyphs: [0 => $glyphs]));

    expect($html)->toContain('1번째 줄')->not->toContain('어긋난');
});

test('줄 맨 앞의 글머리표 별표는 주석 참조로 쓰지 않고 목록을 나누지 않는다', function () {
    $lines = [[200, 100, 700, '더 읽을거리를 소개하는 충분히 긴 본문 문장이며 본문 크기를 정한다', 17]];
    foreach (range(1, 3) as $i) {
        $lines[] = [300 + $i * 40, 100, 500, "* 큰 글씨 참고 문헌 {$i}", 17];
    }
    foreach (range(4, 6) as $i) {
        $lines[] = [600 + $i * 40, 100, 500, "* 작은 글씨 참고 문헌 {$i}", 14];
    }

    expect(pdf_html([$lines]))->not->toContain('<a ')->not->toContain('<hr>');
});

test('줄이 바뀌어 맨 앞에 온 작은 별표는 참조로 링크한다', function () {
    $html = pdf_html([[
        [300, 100, 700, '그들을 국제적으로는 흔히 자원인', 17],
        [326, 100, 6, '*', 10], [328, 108, 400, '들에 대한 호칭이라고 부른다', 17],
        [1000, 100, 500, '* 별표 주석 내용', 14],
    ]]);

    expect($html)->toContain('<sup><a id="pdf-fnref-1" href="#pdf-fn-1">*</a></sup>');
});

/**
 * 가로 $cols칸, 세로 $rows칸인 균등한 표의 칸 정의. 좌표는 페이지(900x1200)에 대한 비율이다.
 *
 * @return array{box: array<int, float>, rows: int, cols: int, cells: array<int, array<string, mixed>>}
 */
function pdf_table(int $rows, int $cols, array $box = [0.1, 0.2, 0.9, 0.3], array $merged = []): array
{
    $cell_width = ($box[2] - $box[0]) / $cols;
    $cell_height = ($box[3] - $box[1]) / $rows;
    $cells = [];
    $covered = [];

    foreach (range(0, $rows - 1) as $row) {
        foreach (range(0, $cols - 1) as $col) {
            if (isset($covered["{$row},{$col}"])) {
                continue;
            }
            [$rowspan, $colspan] = $merged["{$row},{$col}"] ?? [1, 1];
            foreach (range($row, $row + $rowspan - 1) as $r) {
                foreach (range($col, $col + $colspan - 1) as $c) {
                    $covered["{$r},{$c}"] = true;
                }
            }
            $cells[] = [
                'row' => $row, 'col' => $col, 'rowspan' => $rowspan, 'colspan' => $colspan,
                'box' => [
                    round($box[0] + $col * $cell_width, 4), round($box[1] + $row * $cell_height, 4),
                    round($box[0] + ($col + $colspan) * $cell_width, 4), round($box[1] + ($row + $rowspan) * $cell_height, 4),
                ],
            ];
        }
    }

    return ['box' => $box, 'rows' => $rows, 'cols' => $cols, 'cells' => $cells];
}

/** 본문 한 줄 위, 한 줄 아래에 표가 있는 한 쪽을 변환한다. */
function pdf_html_with_table(array $table, array $table_lines): string
{
    $lines = [
        [190, 100, 700, '표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        ...$table_lines,
        [500, 100, 700, '표 아래의 본문도 충분히 긴 문장으로 작성되어 있다', 16],
    ];

    return (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(tables: [0 => [$table]]));
}

test('표의 칸에 글자를 넣고 본문 순서 사이에 끼워 넣는다', function () {
    // 표: x 90~810, y 240~360. 2행 2열이라 열 경계는 x=450, 행 경계는 y=300이다.
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '<b>구분</b>'], [255, 500, 60, '<b>인원</b>'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
    ]);

    expect($html)->toBe(implode("\n", [
        '<p>표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다</p>',
        '<table><thead><tr><th>구분</th><th>인원</th></tr></thead><tbody><tr><td>항목</td><td>35</td></tr></tbody></table>',
        '<p>표 아래의 본문도 충분히 긴 문장으로 작성되어 있다</p>',
    ]));
});

test('합쳐진 칸은 rowspan과 colspan으로 나타낸다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2, [0.1, 0.2, 0.9, 0.3], ['0,0' => [1, 2]]), [
        [255, 100, 200, '<b>합친 제목</b>'],
        [315, 100, 60, '왼쪽'], [315, 500, 60, '오른쪽'],
    ]);

    expect($html)->toContain('<thead><tr><th colspan="2">합친 제목</th></tr></thead><tbody><tr><td>왼쪽</td><td>오른쪽</td></tr></tbody>');
});

test('칸 안에서 줄이 바뀐 글은 이어 붙이고 짧은 줄 뒤에서는 줄을 바꾼다', function () {
    // 칸은 x 90~390. 첫 줄은 칸 오른쪽 끝까지 이어지고, 둘째 줄은 짧게 끝난 뒤 셋째 줄이 시작한다.
    $html = pdf_html_with_table(pdf_table(1, 3, [0.1, 0.2, 0.9, 0.3]), [
        [245, 95, 220, '칸 안에서 줄이 바뀌는'], [263, 95, 100, '긴 설명 문장'], [281, 95, 100, '새 항목'],
        [245, 400, 60, '값'], [245, 700, 60, '끝'],
    ]);

    expect($html)->toContain('<td>칸 안에서 줄이 바뀌는 긴 설명 문장<br>새 항목</td>');
});

test('글자가 거의 없는 격자는 표가 아니다', function () {
    $html = pdf_html_with_table(pdf_table(3, 3), [[255, 100, 40, '0']]);

    expect($html)->not->toContain('<table')->toContain('0');
});

test('표 바깥의 글자는 본문으로 남는다', function () {
    $html = pdf_html_with_table(pdf_table(1, 3), [[245, 100, 60, '칸'], [245, 400, 60, '값'], [245, 700, 60, '끝'], [400, 100, 300, '표 아래 설명 문장이다']]);

    expect($html)->toContain('<td>칸</td><td>값</td><td>끝</td>')->toContain('<p>표 아래 설명 문장이다</p>');
});

test('칸에 걸치지 않은 표 안의 글자는 가까운 칸에 넣는다', function () {
    $html = pdf_html_with_table(pdf_table(1, 3), [[245, 100, 60, '칸'], [245, 400, 60, '값'], [245, 700, 60, '끝'], [262, 360, 30, '여백']]);

    expect($html)->toContain('<td>값<br>여백</td>');
});

test('표가 된 격자와 겹치는 사각형은 박스로 보지 않고, 표가 되지 못한 격자의 박스는 남긴다', function () {
    $lines = [
        [190, 100, 700, '표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [255, 100, 60, '구분'], [255, 400, 60, '값'], [255, 700, 60, '끝'],
        [800, 130, 600, '글자가 적은 격자의 박스 안 문장이다', 16],
    ];
    $table = pdf_table(1, 3);
    $empty_grid = pdf_table(3, 3, [0.1, 0.62, 0.9, 0.8]);
    $boxes = [[0.1, 0.2, 0.9, 0.3], [0.1, 0.62, 0.9, 0.8]];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(boxes: [0 => $boxes], tables: [0 => [$table, $empty_grid]]));

    expect($html)->toContain('<table>')->and(substr_count($html, 'c-framed-box'))->toBe(1);
});

test('머리글 칸이 아래 행까지 이어지면 머리글을 따로 묶지 않는다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2, [0.1, 0.2, 0.9, 0.3], ['0,0' => [2, 1]]), [
        [270, 100, 120, '<b>세로로 합친</b>'], [255, 500, 60, '<b>위</b>'], [315, 500, 60, '<b>아래</b>'],
    ]);

    expect($html)->not->toContain('<thead>');
});

test('표 칸 안의 위첨자도 같은 쪽의 각주와 링크한다', function () {
    $lines = [
        [190, 100, 700, '표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [255, 100, 60, '구분', 16], [255, 400, 60, '값', 16], [255, 700, 60, '끝', 16],
        [251, 462, 10, '1', 9],
        [1000, 100, 500, '1 칸 안의 번호에 대한 각주', 12],
    ];
    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(tables: [0 => [pdf_table(1, 3)]]));

    expect($html)
        ->toContain('<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 칸 안의 번호에 대한 각주</p>');
});

test('표 칸 안의 위첨자도 후주와 링크한다', function () {
    $table_page = [
        [190, 100, 700, '표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [255, 100, 60, '구분', 16], [255, 400, 60, '값', 16], [255, 700, 60, '끝', 16],
        [251, 462, 10, '1', 9],
    ];
    $html = (new PdfXml2Html)->convert(pdf_xml([$table_page, [[200, 100, 60, '후주', 18], [260, 100, 600, '1 후주 내용', 15]]]), new PdfPageHints(tables: [0 => [pdf_table(1, 3)]]));

    expect($html)->toContain('<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup>')->toContain('<p><strong>후주</strong></p>');
});

/** 본문 한 줄 위, 한 줄 아래에 그림이 있는 한 쪽을 변환한다. 그림은 x 90~810, y 480~720이다. */
function pdf_html_with_figure(array $figure_lines, array $extra = []): string
{
    $lines = [
        [250, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        ...$figure_lines,
        [800, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 있다', 16],
    ];
    $figure = ['box' => [0.1, 0.4, 0.9, 0.6], 'src' => 'data:image/jpeg;base64,AAAA'];

    return (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(boxes: $extra['boxes'] ?? [], tables: $extra['tables'] ?? [], figures: [0 => [$figure]]));
}

test('그림은 본문 순서 사이에 끼워 넣고 그림 안의 글자는 본문에서 뺀다', function () {
    $html = pdf_html_with_figure([[500, 200, 80, '축 숫자 100'], [600, 300, 80, '범례']]);

    expect($html)->toBe(implode("\n", [
        '<p>그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다</p>',
        '<figure><img src="data:image/jpeg;base64,AAAA" alt="축 숫자 100 범례"></figure>',
        '<p>그림 아래의 본문도 충분히 긴 문장으로 작성되어 있다</p>',
    ]));
});

test('그림 아래 경계에 걸친 본문 줄은 그림 글자로 보지 않고 본문에 남긴다', function () {
    // 그림은 y 480~720. 줄은 y 712~736(높이 24)이라 중심(724)은 그림 밖이지만, y 710~734의 줄은 중심이 안쪽에 걸친다.
    $html = pdf_html_with_figure([[500, 200, 80, '축 숫자 100'], [708, 100, 700, '그림 바로 아래에 이어지는 충분히 긴 본문 문장이다', 16]]);

    expect($html)->toContain('그림 바로 아래에 이어지는')->not->toContain('alt="축 숫자 100 그림 바로');
});

test('그림 안에 글자가 없어도 그림은 들어간다', function () {
    expect(pdf_html_with_figure([]))->toContain('<figure><img src="data:image/jpeg;base64,AAAA" alt="그림">');
});

test('그림 안의 글자가 너무 길면 대체 텍스트를 잘라 낸다', function () {
    $lines = array_map(static fn (int $i): array => [500 + $i * 8, 200, 80, "항목 {$i}"], range(1, 60));

    $html = pdf_html_with_figure($lines);

    preg_match('/alt="([^"]*)"/u', $html, $matches);

    expect(mb_strlen($matches[1]))->toBeLessThanOrEqual(300);
});

test('그림 밖의 글이 함께 들어 있는 박스 안의 그림은 그대로 두고 글자도 남긴다', function () {
    // 박스는 y 456~744로 그림(480~720)보다 크고, 그림 밖(y 722)에 박스의 글이 있다.
    $html = pdf_html_with_figure([[500, 200, 80, '그림 속 글자'], [722, 200, 400, '박스의 설명 문장이다']], ['boxes' => [0 => [[0.08, 0.38, 0.92, 0.62]]]]);

    expect($html)->not->toContain('<figure')->toContain('c-framed-box')->toContain('박스의 설명 문장이다');
});

test('그림을 둘러싼 테두리선뿐인 박스는 버리고 그림만 넣는다', function () {
    $html = pdf_html_with_figure([[500, 200, 80, '그림 속 글자']], ['boxes' => [0 => [[0.08, 0.38, 0.92, 0.62]]]]);

    expect($html)->toContain('<figure><img')->not->toContain('c-framed-box');
});

test('화면을 캡처한 이미지처럼 긴 글이 인식된 영역도 그림으로 만든다', function () {
    $html = pdf_html_with_figure([
        [500, 200, 500, '캡처한 화면 속에 인식된 글의 첫 번째 문장은 충분히 길다'],
        [540, 200, 500, '캡처한 화면 속에 인식된 글의 두 번째 문장도 충분히 길다'],
        [580, 200, 500, '캡처한 화면 속에 인식된 글의 세 번째 문장도 충분히 길다'],
    ]);

    expect($html)->toContain('<figure><img')->not->toContain('<p>캡처한');
});

test('그래프의 축 숫자와 짧은 범례만 있는 영역은 그림으로 만든다', function () {
    $html = pdf_html_with_figure([
        [500, 200, 80, '100'], [540, 200, 80, '200'], [580, 200, 80, '300'],
        [620, 300, 300, '2012 2013 2014 연도별 추이'],
    ]);

    expect($html)->toContain('<figure><img')->toContain('alt="100 200 300 2012 2013 2014 연도별 추이"')->not->toContain('<p>2012');
});

test('그림 아래의 "그림 1." 문단은 그림 설명으로 묶는다', function () {
    $html = pdf_html_with_figure([[760, 100, 300, '그림 1. 연도별 판매 추이', 16]]);

    expect($html)->toContain('<figcaption>그림 1. 연도별 판매 추이</figcaption></figure>')->not->toContain('<p>그림 1.');
});

test('그림 위의 "[그림2]" 문단도 그림 설명으로 묶는다', function () {
    $html = pdf_html_with_figure([[440, 100, 300, '[그림2] 지역별 비중', 16]]);

    expect($html)->toContain('<figcaption>[그림2] 지역별 비중</figcaption></figure>')->not->toContain('<p>[그림2]');
});

test('번호나 괄호가 없는 "그림으로" 문장은 설명으로 묶지 않는다', function () {
    $html = pdf_html_with_figure([[760, 100, 300, '그림으로 보면 차이가 크다', 16]]);

    expect($html)->not->toContain('<figcaption>')->toContain('<p>그림으로 보면 차이가 크다</p>');
});

test('도형 그래프 영역 안에 통째로 들어 있는 표는 그래프의 눈금선으로 보고 표 대신 그림을 남긴다', function () {
    $table = pdf_table(1, 3, [0.2, 0.43, 0.8, 0.57]);
    $lines = [[250, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16], [500, 200, 80, '100'], [540, 200, 80, '200'], [580, 200, 80, '300']];
    $graph = ['box' => [0.1, 0.4, 0.9, 0.6], 'src' => 'data:image/jpeg;base64,AAAA', 'vector' => true];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(tables: [0 => [$table]], figures: [0 => [$graph]]));

    expect($html)->toContain('<figure><img')->not->toContain('<table');
});

test('표를 이미지로 넣은 래스터 그림 안의 표는 그대로 표로 남긴다', function () {
    $html = pdf_html_with_figure([[500, 200, 80, '100'], [540, 200, 80, '200'], [580, 200, 80, '300']], ['tables' => [0 => [pdf_table(3, 1, [0.2, 0.4, 0.8, 0.5])]]]);

    expect($html)->toContain('<table')->not->toContain('<figure');
});

/** 본문 세 줄(y 100, 140, 180)과 눈금 숫자 세 개가 있는 쪽. 숫자는 y 300, 340, 380이다. */
function pdf_html_with_labels(array $glyphs): string
{
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [300, 200, 30, '140', 12], [340, 200, 30, '130', 12], [380, 200, 30, '120', 12],
    ];

    return (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));
}

test('그림이 있는 쪽에서 그려지지 않은 눈금 숫자는 지우고 그려진 숫자는 남긴다', function () {
    // 본문 세 줄과 140, 130 자리에만 글리프가 있다. 120은 잘려 보이지 않는 사본이다.
    $glyphs = [[100 / 900, 115 / 1200], [100 / 900, 155 / 1200], [100 / 900, 195 / 1200], [200 / 900, 315 / 1200], [200 / 900, 355 / 1200]];

    expect(pdf_html_with_labels($glyphs))->toContain('140')->toContain('130')->not->toContain('120');
});

test('본문 줄이 그려져 있지 않은 쪽은 좌표가 어긋난 것으로 보고 숫자를 지우지 않는다', function () {
    expect(pdf_html_with_labels([[10 / 900, 10 / 1200]]))->toContain('140')->toContain('130')->toContain('120');
});

test('글리프 위치를 넘기지 않은 쪽의 숫자는 그대로 둔다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [300, 200, 30, '140', 12],
    ];

    expect((new PdfXml2Html)->convert(pdf_xml([$lines])))->toContain('140');
});

test('그려지지 않은 범례 글자도 지우되 그려진 본문 줄은 남긴다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [220, 100, 150, '그려지지 않은 범례', 12],
    ];
    $glyphs = [];
    foreach ([115, 155, 195] as $baseline) {
        foreach (range(0, 30) as $k) {
            $glyphs[] = [(100 + $k * 20) / 900, $baseline / 1200];
        }
    }

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('본문은 충분히')->toContain('셋째 줄도')->not->toContain('범례');
});

test('본문 줄에 겹쳐 있고 그 줄의 글리프가 글자 수뿐이면 시작 위치에 글리프가 있어도 지운다', function () {
    $text = '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다';
    $lines = [
        [100, 100, 700, $text, 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [100, 300, 23, '135', 14],
    ];
    $glyphs = [];
    foreach ([[100, mb_strlen(str_replace(' ', '', $text)), 115], [140, 31, 155], [180, 31, 195]] as [$top, $count, $baseline]) {
        foreach (range(0, $count - 1) as $k) {
            $glyphs[] = [(100 + $k * 20) / 900, $baseline / 1200];
        }
    }

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('본문은 충분히')->not->toContain('135');
});

test('두 줄로 나뉜 캡션은 끝맺음이 없으면 다음 줄까지 이어 붙여 그림 설명으로 만든다', function () {
    $html = pdf_html_with_figure([[730, 100, 600, '그림 1. 서부지점의 전체 잡지 대출 변화. (모든 날짜는 잡지 발행일이며 화살표는 축제일 기간을 가리킨다. 회원들이 전시용으로 빌려서 갔지만 실제로 방문객에게 전', 12], [746, 100, 300, '시되지는 않았다.)', 12]]);

    expect($html)->toContain('<figcaption>그림 1. 서부지점의 전체 잡지 대출 변화. (모든 날짜는 잡지 발행일이며 화살표는 축제일 기간을 가리킨다. 회원들이 전시용으로 빌려서 갔지만 실제로 방문객에게 전시되지는 않았다.)</figcaption>')->not->toContain('<p>시되지는');
});

test('연한 색의 아주 큰 워터마크는 본문에 넣지 않는다', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" top="0" left="0" height="1200" width="900">'
        .'<fontspec id="0" size="17" family="F" color="#231f20"/><fontspec id="1" size="177" family="F" color="#e4e4e4"/>'
        .'<text top="443" left="194" width="460" height="246" font="1">회원용</text>'
        .'<text top="447" left="100" width="700" height="21" font="0">첫 번째 줄은 오른쪽 끝까지</text>'
        .'<text top="480" left="100" width="300" height="21" font="0">여기서 끝난다.</text>'
        .'</page></pdf2xml>';

    expect((new PdfXml2Html)->convert($xml))->toBe('<p>첫 번째 줄은 오른쪽 끝까지 여기서 끝난다.</p>');
});

test('책등처럼 한두 글자씩 아래로 쌓은 세로쓰기는 옆 제목 줄에 끼우지 않고 뺀다', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" top="0" left="0" height="1200" width="1600">'
        .'<fontspec id="0" size="69" family="F" color="#231f20"/><fontspec id="1" size="11" family="F" color="#231f20"/>'
        .'<text top="198" left="950" width="216" height="72" font="0">2019년</text>'
        .'<text top="280" left="950" width="316" height="75" font="0">시험행사</text>'
        .'<text top="362" left="950" width="371" height="75" font="0">연수회 자료집 1</text>'
        .'<text top="201" left="831" width="0" height="11" font="1">20</text>'
        .'<text top="210" left="831" width="0" height="15" font="1">19</text>'
        .'<text top="220" left="831" width="0" height="11" font="1">년 </text>'
        .'<text top="232" left="831" width="0" height="11" font="1">시</text>'
        .'<text top="240" left="831" width="0" height="11" font="1">험</text>'
        .'<text top="249" left="832" width="0" height="11" font="1">행 사</text>'
        .'<text top="269" left="831" width="0" height="11" font="1">연</text>'
        .'<text top="286" left="831" width="0" height="11" font="1">수</text>'
        .'<text top="295" left="831" width="0" height="11" font="1">회</text>'
        .'</page></pdf2xml>';

    $html = (new PdfXml2Html)->convert($xml);

    expect(strip_tags($html))->not->toContain('20 19')
        ->and($html)->not->toMatch('/>\s*(시|험|연|수|회)\s*</u')
        ->and($html)->toContain('2019년')
        ->and($html)->toContain('연수회 자료집 1');
});

test('옆으로 늘어선 폭 0 눈금 글자와 세 조각 이하의 세로 글자는 지우지 않는다', function () {
    $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" top="0" left="0" height="1200" width="900">'
        .'<fontspec id="0" size="14" family="F" color="#000000"/>'
        .'<text top="921" left="277" width="0" height="14" font="0">1993</text>'
        .'<text top="921" left="301" width="0" height="14" font="0">1994</text>'
        .'<text top="921" left="324" width="0" height="14" font="0">1995</text>'
        .'<text top="921" left="348" width="0" height="14" font="0">1996</text>'
        .'<text top="300" left="500" width="0" height="14" font="0">가</text>'
        .'<text top="314" left="500" width="0" height="14" font="0">나</text>'
        .'<text top="328" left="500" width="0" height="14" font="0">다</text>'
        .'</page></pdf2xml>';

    $text = strip_tags((new PdfXml2Html)->convert($xml));

    expect($text)->toContain('1993')->and($text)->toContain('1996')
        ->and($text)->toContain('가')->and($text)->toContain('다');
});

test('단어마다 조각난 1단 글을 2단으로 보지 않는다', function () {
    $lines = [];
    $expected = [];
    foreach (range(1, 6) as $row) {
        $top = 200 + $row * 28;
        $lines[] = [$top, 100, 340, "왼쪽{$row}"];
        $lines[] = [$top, 450, 340, "오른쪽{$row}"];
        $expected[] = "왼쪽{$row} 오른쪽{$row}";
    }

    expect(pdf_html([$lines]))->toBe('<p>'.implode(' ', $expected).'</p>');
});

test('덮여서 안 보이는 글은 본문에 넣지 않는다', function () {
    $xml = pdf_xml([[[100, 100, 200, '가려진 제목'], [300, 100, 200, '보이는 본문']]]);
    $covered = [0 => ['aspect' => 0.75, 'covered' => [[100 / 900, 114 / 1200]], 'visible' => [[100 / 900, 314 / 1200]]]];

    expect((new PdfXml2Html)->convert($xml, new PdfPageHints(covered_glyphs: $covered)))->toBe('<p>보이는 본문</p>');
});

/**
 * 첫 쪽 끝에서 문장이 끊기고 그 사이에 그림이 들어간 두 쪽짜리 문서를 변환한다.
 *
 * @param  array<int, array{0:int, 1:int, 2:int, 3:string, 4?:int}>  $second_page_head
 */
function pdf_html_with_interrupting_figure(string $last_line, array $second_page_head = []): string
{
    $pages = [
        [
            [100, 100, 700, '첫째 줄은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정하고', 16],
            [140, 100, 700, $last_line, 16],
        ],
        [
            ...$second_page_head,
            [300, 100, 700, '끊겼다가 다음 쪽에서 이어지는 문장으로 끝까지 충분히 길게 쓴다', 16],
            [340, 100, 300, '짧은 끝줄이다.', 16],
        ],
    ];
    $figure = ['box' => [0.1, 0.5, 0.9, 0.8], 'src' => 'data:image/jpeg;base64,AAAA'];

    return (new PdfXml2Html)->convert(pdf_xml($pages), new PdfPageHints(figures: [0 => [$figure]]));
}

test('쪽 끝에서 끊긴 문장 사이에 끼어든 그림은 문장이 끝나는 문단 뒤로 옮긴다', function () {
    $html = pdf_html_with_interrupting_figure('둘째 줄도 충분히 긴 문장으로 작성되어 있으며 쪽 끝에서 문장이');

    expect($html)->toMatch('#<p>첫째 줄은[^<]*문장이 ?끊겼다가[^<]*짧은 끝줄이다\.</p>\n<figure>#u');
});

test('문장이 끝난 문단 뒤의 그림은 제자리에 둔다', function () {
    $html = pdf_html_with_interrupting_figure('둘째 줄도 충분히 긴 문장으로 작성되어 있으며 여기서 끝나는 문장이다.');

    expect($html)->toMatch('#끝나는 문장이다\.</p>\n<figure>.*</figure>\n<p>끊겼다가#su');
});

test('끊긴 문장 앞에 있는 그림 제목 줄은 그림과 함께 두고 문장만 잇는다', function () {
    $html = pdf_html_with_interrupting_figure('둘째 줄도 충분히 긴 문장으로 작성되어 있으며 쪽 끝에서 문장이', [[200, 100, 300, '[그림1] 그래프 제목', 12]]);

    expect($html)
        ->toMatch('#문장이 ?끊겼다가[^<]*짧은 끝줄이다\.</p>\n<figure>#u')
        ->toContain('[그림1] 그래프 제목')
        ->not->toMatch('#문장이 ?\[그림1\]#u');
});

/**
 * 본문 세 줄의 글자마다 글리프를 찍는다. 띄어쓰기까지 글리프로 그리는 문서를 흉내 내려면 $with_spaces를 켠다.
 *
 * @param  array<int, array{0:int, 1:int, 2:int, 3:string, 4?:int}>  $lines
 * @return array<int, array{0: float, 1: float}>
 */
function pdf_line_glyphs(array $lines, bool $with_spaces): array
{
    $glyphs = [];
    foreach ($lines as [$top, $left, , $text]) {
        $count = mb_strlen($with_spaces ? $text : str_replace(' ', '', $text));
        foreach (range(0, $count - 1) as $k) {
            $glyphs[] = [($left + $k * 10) / 900, ($top + 15) / 1200];
        }
    }

    return $glyphs;
}

test('그려지지 않은 날짜 눈금 행은 지운다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
    ];
    $glyphs = pdf_line_glyphs($lines, false);
    $lines[] = [300, 200, 400, '2012년 1월 2012년 5월 2012년 9월 2013년 1월', 12];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('셋째 줄도')->not->toContain('2012년 1월');
});

test('본문 줄에 겹친 짧은 범례 글은 띄어쓰기를 그리는 문서에서도 지운다', function (bool $with_spaces) {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
    ];
    $glyphs = pdf_line_glyphs($lines, $with_spaces);
    $lines[] = [102, 300, 70, '중간 크기 화분', 12];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('본문은 충분히')->not->toContain('중간 크기 화분');
})->with(['띄어쓰기를 그리지 않음' => false, '띄어쓰기도 그림' => true]);

test('그려지지 않은 큰 제목은 겹친 캡션의 글리프가 있어도 지운다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [400, 350, 250, '[그림1] 작은 캡션은 실제로 그려진 글이다', 12],
    ];
    $glyphs = pdf_line_glyphs($lines, false);
    // 큰 제목은 캡션과 같은 높이에 걸쳐 있지만 제 글리프는 하나도 없다.
    $lines[] = [385, 120, 500, '그려지지 않은 큰 그래프 제목', 30];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('[그림1] 작은 캡션은')->not->toContain('그래프 제목');
});

test('시작 위치에 다른 글의 글리프만 걸려 있는 글도 제 글리프가 없으면 지운다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
    ];
    $glyphs = pdf_line_glyphs($lines, false);
    $lines[] = [128, 100, 400, '숨은 그래프 제목 글자', 26];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('둘째 줄도')->not->toContain('숨은 그래프 제목');
});

test('그려진 줄 끝에 맞붙은 따옴표 조각은 지우지 않는다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
    ];
    $glyphs = [...pdf_line_glyphs($lines, false), [800 / 900, 115 / 1200]];
    $lines[] = [98, 800, 3, '’', 19];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('’');
});

test('다음 쪽 아래의 그림 제목은 앞 쪽 각주의 연속으로 보지 않는다', function () {
    $html = pdf_html([
        [
            [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 첫 쪽에서 끝난다.', 17],
            [1000, 100, 600, '1 첫 쪽의 각주 내용이다.', 14],
        ],
        [
            [300, 100, 700, '둘째 쪽의 본문도 충분히 긴 문장으로 작성되어 있다.', 17],
            [1000, 300, 300, '[그림2] 쪽 아래의 그림 제목', 14],
        ],
    ]);

    expect($html)->toContain('<p>1 첫 쪽의 각주 내용이다.</p>')->not->toContain('내용이다. [그림2]');
});

test('표 바로 아래의 "[그림N]" 문단은 표의 caption으로 묶는다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '<b>구분</b>'], [255, 500, 60, '<b>인원</b>'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 300, 300, '[그림6] 표의 제목', 12],
    ]);

    expect($html)->toContain('<table><caption>[그림6] 표의 제목</caption><thead>')->not->toContain('<p>[그림6]');
});

test('번호 뒤에 마침표가 있는 설명은 길어도 표의 caption으로 묶는다', function (string $start, bool $is_caption) {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '<b>구분</b>'], [255, 500, 60, '<b>인원</b>'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 100, 700, $start.' '.str_repeat('가상의 설명이 길게 이어진다. ', 10), 12],
    ]);

    expect(str_contains($html, '<caption>'.$start))->toBe($is_caption);
})->with([
    '마침표' => ['표 1.', true],
    '번호만' => ['표 1', false],
]);

test('"[표1]을 보면"처럼 번호 뒤에 조사가 붙은 문장은 제목으로 보지 않는다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '<b>구분</b>'], [255, 500, 60, '<b>인원</b>'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 100, 300, '[표1]을 보면 알 수 있다.', 16],
    ]);

    expect($html)->toContain('<p>[표1]을 보면 알 수 있다.</p>')->not->toContain('<caption>');
});

test('꽉 찬 줄 다음의 "자."는 목록 기호가 아니라 문장의 끝이다', function () {
    $html = pdf_html([[
        [200, 100, 700, '유명한 사례를 보'],
        [228, 100, 700, '자. 서점은 재고를 정리한 뒤 다시 채웠다'],
        [256, 100, 300, '끝났다.'],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(1);
});

test('짧은 줄에서 끊긴 문장은 그림 뒤 본문이 조사로 시작할 때만 잇는다', function (string $head, bool $joins) {
    $pages = [
        [
            [100, 100, 700, '첫째 줄은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정하고', 16],
            [140, 100, 300, '[그림18]와 [그림19]', 16],
        ],
        [
            [300, 100, 700, $head.' 다음 쪽에서 이어지는 문장으로 끝까지 충분히 길게 쓴다', 16],
            [340, 100, 300, '짧은 끝줄이다.', 16],
        ],
    ];
    $figure = ['box' => [0.1, 0.5, 0.9, 0.8], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml($pages), new PdfPageHints(figures: [0 => [$figure]]));

    if ($joins) {
        expect($html)->toMatch('#\[그림19\] ?에서 다음 쪽[^<]*짧은 끝줄이다\.</p>\n<figure>#u');
    } else {
        expect($html)->toMatch('#\[그림19\]</p>\n<figure>.*</figure>\n<p>그래서#su');
    }
})->with([
    '조사로 시작' => ['에서', true],
    '새 문장으로 시작' => ['그래서', false],
]);

test('오른쪽 여백의 메모 칸은 본문과 섞지 않고 메모마다 박스로 만든다', function () {
    // 본문은 x 100~660, 메모는 빈 띠를 두고 x 705~880에 있다.
    $lines = [];
    foreach (range(0, 17) as $i) {
        $lines[] = [100 + $i * 25, 100, 560, "본문 {$i}번째 줄은 쪽 끝까지 꽉 차게 쓴 문장이고 다음 줄로", 16];
    }
    $lines[] = [550, 100, 300, '마지막 줄이다.', 16];
    // 메모 줄 간격(20)은 글자 높이(16)보다 넓지만 한 메모다. c2와 c3은 간격이 같아도 메모 번호로 나뉜다.
    array_push($lines,
        [100, 705, 170, '메모 [c1]: 각주 삭제', 12],
        [120, 705, 170, '돌아보면 과했다.', 12],
        [140, 705, 170, '그렇게 생각한다.', 12],
        [200, 705, 170, '메모 [c2]: 새로 추가.', 12],
        [225, 705, 170, '메모 [c3]: 표현 변경.', 12],
    );

    $html = pdf_html([$lines]);

    expect(substr_count($html, '<div class="c-framed-box">'))->toBe(3)
        ->and($html)->toContain('<p>메모 [c1]: 각주 삭제 돌아보면 과했다. 그렇게 생각한다.</p>')
        ->and($html)->toMatch('#<p>본문 0번째[^<]*마지막 줄이다\.</p>\n<div class="c-framed-box">\n<p>메모 \[c1\]#u')
        ->not->toMatch('#다음 줄로 메모#u');
});

test('일부만 줄 간격을 넓게 쓴 부분도 줄마다 문단을 나누지 않는다', function () {
    $lines = [
        [100, 100, 700, '넓은 간격의 안내문 첫 줄은 충분히 길게 써서 줄 끝까지', 16],
        [130, 100, 700, '차 있으며 둘째 줄로 이어지는 같은 문단이다', 16],
        [180, 100, 700, '안내문의 다음 문단은 간격이 더 벌어져 새로 시작한다', 16],
    ];
    foreach (range(0, 9) as $i) {
        $lines[] = [260 + $i * 22, 100, 700, "좁은 간격의 본문 {$i}번째 줄은 충분히 길게 써서 줄 끝까지 차 있다", 16];
    }

    $html = pdf_html([$lines]);

    expect($html)->toContain('<p>넓은 간격의 안내문 첫 줄은 충분히 길게 써서 줄 끝까지 차 있으며 둘째 줄로 이어지는 같은 문단이다</p>')
        ->toContain('<p>안내문의 다음 문단은');
});

test('가로줄 기호로 시작하는 줄은 새 목록 항목이다', function () {
    $html = pdf_html([[
        [200, 100, 700, '─ 첫 항목은 충분히 긴 문장으로 줄 끝까지 차 있으며 끝난다.'],
        [228, 100, 700, '─ 둘째 항목이다.'],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(2);
});

test('문장 끝 뒤의 각주 번호가 본문보다 길어도 줄의 기준은 본문 글자다', function () {
    // "다." 뒤 위첨자 "127"은 글자 수가 더 많지만 폭은 좁다.
    $html = pdf_html([[
        [200, 100, 700, '어느 편집자의 성실함과 끈기를 끝까지 칭찬한', 16],
        [228, 100, 20, '다.', 16],
        [226, 120, 14, '127', 9],
        [256, 100, 700, '다음 문단이다.', 16],
    ]]);

    expect($html)->toBe('<p>어느 편집자의 성실함과 끈기를 끝까지 칭찬한 다.<sup>127</sup></p>'."\n".'<p>다음 문단이다.</p>');
});

test('둘째 줄부터 들여 쓴 내어쓰기 문단은 단어가 끊긴 곳에서 잇는다', function () {
    $html = pdf_html([[
        [200, 100, 700, '김가온 2020, ‘도시의 걷기 중심 생활문화’, 〈마을길 소', 16],
        [228, 140, 200, '식〉 101호.', 16],
        [256, 100, 700, '이나래 2020, ‘작은도서관 확대와 마을 변화’, 〈마을길 소', 16],
        [284, 140, 200, '식〉 102호.', 16],
    ]]);

    expect($html)->toBe("<p>김가온 2020, ‘도시의 걷기 중심 생활문화’, 〈마을길 소 식〉 101호.</p>\n<p>이나래 2020, ‘작은도서관 확대와 마을 변화’, 〈마을길 소 식〉 102호.</p>");
});

test('줄 첫머리의 "가."나 "다)"도 앞줄이 단어 중간에서 끊겼으면 목록 기호가 아니다', function (string $tail, string $joined) {
    $html = pdf_html([[
        [200, 100, 700, '이것은 모두 함께 가꾼 정원을 지키려는 것인', 16],
        [228, 100, 300, $tail, 16],
    ]]);

    expect($html)->toBe("<p>이것은 모두 함께 가꾼 정원을 지키려는 {$joined}</p>");
})->with([
    '물음' => ['가. 왜 그런가?', '것인 가. 왜 그런가?'],
    '괄호' => ['다) 이 행사에서', '것인 다) 이 행사에서'],
]);

test('앞 문단이 바로 앞 차례 기호로 시작했다면 꽉 찬 줄 다음이라도 목록이다', function () {
    $html = pdf_html([[
        [200, 100, 700, '가. 사실 관계를 다시 확인하고 환불 사유가 맞는지 따져 보는 절', 16],
        [228, 100, 300, '나. 환불 금액의 적절성', 16],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(2);
});

test('㉮나 1-2. 같은 기호로 시작한 항목의 들여 쓴 둘째 줄은 항목에 잇는다', function (string $marker) {
    $html = pdf_html([[
        // 첫 줄이 마침표로 끝나 단어가 끊기지 않았어도, 기호로 시작한 항목의 들여 쓴 줄은 이어진다.
        [200, 100, 700, "{$marker} 두꺼운 종이는 접기 전에 자를 대고 연하게 금을 그어 둔다.", 16],
        [228, 124, 300, '금을 따라 천천히 접는다.', 16],
    ]]);

    expect($html)->toBe("<p>{$marker} 두꺼운 종이는 접기 전에 자를 대고 연하게 금을 그어 둔다. 금을 따라 천천히 접는다.</p>");
})->with(['㉯', '1-2.']);

test('별표 메모 다음의 들여 쓴 줄은 새 문단이다', function () {
    $html = pdf_html([[
        [200, 100, 700, '* 불참한 것도 모임의 약속을 지키지 않은 것이라는 말인가?', 16],
        [228, 116, 684, '동호회에서는 개인적 취향 때문에 특정 역할을 맡지 못한다면', 16],
        [256, 100, 300, '문제가 된다.', 16],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(2);
});

test('작은 글자가 섞인 줄도 단어가 끊긴 채 평소 간격으로 이어지면 같은 문단이다', function () {
    // 둘째 줄은 괄호 속 설명(11pt)이 더 넓어 줄 크기가 11이 된다.
    $html = pdf_html([[
        [200, 100, 700, '하지만 그 뒤 인기를 다시 얻게 되면서 옛날 만화잡지의 특징적', 16],
        [228, 100, 200, '인 옴니버스', 16],
        [230, 300, 500, '(모음집식: 서로 다른 작가가 모여 각자', 11],
        [258, 100, 250, '이야기하는 형식)', 11],
        [256, 350, 300, '이 다시 떠올랐다.', 16],
    ]]);

    expect($html)->toBe('<p>하지만 그 뒤 인기를 다시 얻게 되면서 옛날 만화잡지의 특징적 인 옴니버스(모음집식: 서로 다른 작가가 모여 각자 이야기하는 형식)이 다시 떠올랐다.</p>');
});

test('줄 끝까지 찬 제목이 한글로 끝나도 아래의 작은 필자 줄은 제목에 잇지 않는다', function () {
    $body = array_map(static fn (int $i): array => [300 + $i * 33, 85, 604, "본문 {$i}번째 줄은 충분히 길게 써서 줄 끝까지 차 있는 문장이다.", 17], range(0, 9));
    $html = pdf_html([[
        [118, 85, 604, '우리는 골목 화단에 계절마다 다른 꽃을 심었습니다', 27],
        [175, 85, 138, '홍길동(서울 분관)', 15],
        ...$body,
    ]]);

    expect($html)->toStartWith("<h2>우리는 골목 화단에 계절마다 다른 꽃을 심었습니다</h2>\n<p>홍길동(서울 분관)</p>\n");
});

test('그림 옆에서 좁아진 단의 꽉 찬 줄이 한글로 끝나면 다음 줄과 같은 문단이다', function () {
    // 위아래 본문은 폭 700까지 차고, 가운데 넉 줄은 오른쪽 그림(x 558~855) 옆이라 폭 400에서 양쪽 맞춤으로 끝난다.
    $figure = ['box' => [0.62, 0.1, 0.95, 0.24], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [100, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
        [140, 100, 400, '좁은 단의 첫 줄은 화분을 창가에 두는 방법이', 16],
        [168, 100, 400, '다. 볕이 드는 자리라면 겨울에도 잎이 푸르게', 16],
        [196, 100, 400, '자란다. 물을 한꺼번에 많이 주면 뿌리가 오히', 16],
        [224, 100, 400, '려 약해지므로 흙이 마른 뒤에 조금씩 나누어', 16],
        [252, 100, 160, '주면 된다.', 16],
        [292, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
    ]]), new PdfPageHints(figures: [0 => [$figure]]));

    expect(substr_count($html, '<p>'))->toBe(3)
        ->and($html)->toMatch('#<p>좁은 단의 첫 줄은[^<]*주면 된다\.</p>#u');
});

test('그림 옆 좁은 단의 꽉 찬 줄은 쉼표나 닫는 따옴표로 끝나도 다음 줄과 같은 문단이다', function (string $ending) {
    $figure = ['box' => [0.62, 0.1, 0.95, 0.24], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [100, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
        [140, 100, 400, '도서관 사이트에 직접 들어가서 찾거나', 16],
        [168, 100, 400, "도서관 앱에 접속해서 서가 이름{$ending}", 16],
        [196, 100, 400, '검색해서 서가를 찾은 다음 버튼을 누르면', 16],
        [224, 100, 160, '된다.', 16],
        [292, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
    ]]), new PdfPageHints(figures: [0 => [$figure]]));

    expect(substr_count($html, '<p>'))->toBe(3);
})->with(['쉼표' => ',', '닫는 따옴표' => ' ‘어린이책방’']);

test('그림 옆 좁은 단에서 끝이 글자 절반보다 조금 더 모자란 줄도 다음 줄과 잇는다', function () {
    $figure = ['box' => [0.62, 0.1, 0.95, 0.24], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [100, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
        [140, 100, 391, '사진과 함께 지면을 꾸미면 사람들은 잡지를', 16],
        [168, 100, 400, '읽을 때 사진처럼 무게감이 있는 곳을 먼저', 16],
        [196, 100, 400, '본다고 한다. 그래서 사진의 자리를 정할 때', 16],
        [224, 100, 160, '신중해야 한다.', 16],
        [292, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.', 16],
    ]]), new PdfPageHints(figures: [0 => [$figure]]));

    expect(substr_count($html, '<p>'))->toBe(3);
});

test('오른쪽 끝이 들쭉날쭉한 짧은 줄들은 한글로 끝나도 잇지 않는다', function () {
    $html = pdf_html([[
        [100, 100, 700, '위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있는 문장이다.', 16],
        [140, 100, 220, '첫째 항목 회원 안내', 16],
        [168, 100, 330, '둘째 항목 도서 대출과 반납', 16],
        [196, 100, 160, '셋째 항목 교육', 16],
        [224, 100, 280, '넷째 항목 분관 모임 운영', 16],
        [264, 100, 700, '아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있는 문장이다.', 16],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(6);
});

test('쪽이 넘어가도 큰 글자 본문의 끊긴 단어는 잇는다', function () {
    // 본문 대부분은 16pt이고 일부 문단만 20pt로 써서 20pt 줄이 제목 크기로 분류된다.
    $body = array_map(static fn (int $i): array => [100 + $i * 28, 100, 700, "보통 크기 본문 {$i}번째 줄은 충분히 길게 써서 줄 끝까지 차 있다.", 16], range(0, 14));
    $html = pdf_html([
        [...$body, [600, 100, 700, '완성된 의자의 다리 길이를 다시 재어 보니 조금 모자', 20]],
        [[100, 100, 400, '랐다는 점', 20]],
    ]);

    expect($html)->toContain('<h3>완성된 의자의 다리 길이를 다시 재어 보니 조금 모자 랐다는 점</h3>');
});

test('여러 쪽의 같은 자리에 놓인 문장 끝 조각은 머리말로 지우지 않는다', function () {
    $html = pdf_html([
        [[300, 100, 700, '첫 쪽은 충분히 긴 문장으로 줄 끝까지 차 있으며 끝나지 않고', 16]],
        [[100, 100, 30, '다.', 16], [300, 100, 700, '둘째 쪽도 충분히 긴 문장으로 줄 끝까지 차 있으며 끝나지 않고', 16]],
        [[100, 100, 30, '다.', 16], [300, 100, 300, '셋째 쪽이다.', 16]],
    ]);

    expect(substr_count($html, '않고 다.'))->toBe(2);
});

test('목차처럼 쪽 번호로 끝나는 줄 뒤에서는 줄이 꽉 차도 문단을 나눈다', function () {
    $html = pdf_html([[
        [200, 100, 680, '텃밭은 어떻게 넓어질 수 있었나 - 분관 활동을 돌아보며 | 정다온 _ 94', 16],
        [228, 100, 300, '부산분관 평가서 | 최한결 _ 102', 16],
        [256, 100, 700, '긴 줄로 너비를 정하는 목차 항목이며 줄 끝까지 차 있는 제목 _ 110', 16],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(3);
});

test('줄 끝에서 나뉜 주소(URL)의 하이픈은 지우지 않고 띄어 쓰지도 않는다', function () {
    $html = pdf_html([[
        [200, 100, 700, 'Jane Doe 2020, https://example.com/the-', 16],
        [228, 100, 400, 'history-of-public-libraries.htm', 16],
    ]]);

    expect($html)->toContain('https://example.com/the-history-of-public-libraries.htm');
});

test('단어가 끊긴 줄 다음 줄 첫머리의 별표는 목록 기호가 아니라 각주 표시다', function () {
    $html = pdf_html([[
        [200, 100, 700, '근거 없는 소문도 떠돌고 방문객과 자원인', 16],
        [228, 100, 300, '*들에 대한 안내도 강화되고 있다.', 16],
        [256, 100, 300, '* 자원인은 행사의 도우미 명칭이다.', 16],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(2);
});

/**
 * 왼쪽에 그림, 오른쪽 단에 본문이 있는 쪽. 그림 바로 아래(y 484)에 짧은 이름표가 본문 줄과 같은 높이로 놓인다.
 *
 * @param  array{0: float, 1: float, 2: float, 3: float}  $box
 */
function pdf_html_with_side_figure(array $box, string $label): string
{
    $lines = [];
    foreach (range(0, 13) as $i) {
        $lines[] = [120 + $i * 28, 400, 400, "오른쪽 단의 {$i}번째 본문 줄은 단 끝까지 차서 이어지고", 16];
    }
    $lines[] = [512, 400, 200, '여기서 끝난다.', 16];
    $lines[] = [484, 100, 60, $label, 16];
    $figure = ['box' => $box, 'src' => 'data:image/jpeg;base64,AAAA'];

    return (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));
}

test('글 옆 좁은 그림 바로 아래의 이름표는 본문에 끼우지 않고 그림 설명으로 붙인다', function () {
    // 그림은 x 100~300, y 120~480
    $html = pdf_html_with_side_figure([0.111, 0.1, 0.333, 0.4], '대화창 5');

    expect($html)->toContain('<figcaption>대화창 5</figcaption></figure>')
        ->and(substr_count($html, '<p>'))->toBe(1)
        ->and($html)->not->toMatch('#이어지고 대화창#u');
});

test('쪽 폭을 거의 다 차지하는 그림 아래의 짧은 줄은 그림 설명으로 옮기지 않는다', function () {
    // 그림은 x 100~810, y 120~480. 바로 아래 소제목 줄 다음에 본문이 이어진다.
    $lines = [
        [484, 100, 60, '결론', 16],
        [520, 100, 700, '그림이 보여 주듯이 본문은 소제목 다음에 이어진다.', 16],
    ];
    $figure = ['box' => [0.111, 0.1, 0.9, 0.4], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->not->toContain('<figcaption>')
        ->and($html)->toContain('결론');
});

test('글 옆 그림 아래 두 줄로 쓴 설명은 함께 묶고 조각 사이는 실제 간격대로 띄어 쓴다', function () {
    $lines = [];
    foreach (range(0, 13) as $i) {
        $lines[] = [120 + $i * 28, 100, 300, "왼쪽 단의 {$i}번째 본문 줄은 단 끝까지 차서 이어지고", 16];
    }
    $lines[] = [512, 100, 200, '여기서 끝난다.', 16];
    // 그림은 x 500~800, y 120~480. 설명은 "<" "나무상자" ">"가 붙은 조각으로 나뉜다.
    array_push($lines,
        [486, 500, 120, '작업대 위에 놓은', 13],
        [486, 628, 8, '&lt;', 13],
        [486, 636, 70, '나무상자', 13],
        [486, 706, 8, '&gt;', 13],
        [486, 722, 30, '뚜껑', 13],
        [506, 500, 110, '색을 칠하기 전 모습', 13],
    );
    $figure = ['box' => [0.556, 0.1, 0.889, 0.4], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toContain('<figcaption>작업대 위에 놓은 &lt;나무상자&gt; 뚜껑 색을 칠하기 전 모습</figcaption>')
        ->and(substr_count($html, '<p>'))->toBe(1);
});

test('글 옆 그림 아래의 "그림 3." 꼴 설명은 굵은 글씨를 살리는 기존 설명 처리에 맡긴다', function () {
    // 그림은 x 100~300, y 120~480. 같은 높이에 옆 단 본문이 없어 기존 처리로도 설명이 붙는다.
    $lines = [
        [100, 100, 700, '그림 앞의 본문은 줄 끝까지 차 있는 문장이다.', 16],
        [484, 100, 120, '<b>그림5. 비교</b>', 16],
        [540, 100, 700, '그림 뒤의 본문이다.', 16],
    ];
    $figure = ['box' => [0.111, 0.1, 0.333, 0.4], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toContain('<figcaption><strong>그림5. 비교</strong></figcaption>');
});

/**
 * 정해진 경계만 이어진다고 답하는 판단기를 만든다.
 *
 * @param  array<string, bool>  $answers  "앞줄|다음 줄" => 이어지는지
 */
function fake_boundary_judge(array $answers): HangulBoundaryJudge
{
    $judge = Mockery::mock(HangulBoundaryJudge::class);
    $judge->shouldReceive('prime');
    $judge->shouldReceive('attaches')->andReturnUsing(
        static fn (string $head, string $tail): ?bool => $answers[$head.'|'.$tail] ?? null
    );

    return $judge;
}

test('줄 끝 공백이 없는 문서는 형태소 분석으로 붙여 쓸지 정한다', function (?bool $attaches, string $expected) {
    $judge = fake_boundary_judge($attaches === null ? [] : ['한빛독서회 토|론모임에서 발표한' => $attaches]);

    $html = (new PdfXml2Html($judge))->convert(pdf_xml([[
        [200, 100, 700, '한빛독서회 토'],
        [228, 100, 300, '론모임에서 발표한'],
    ]]));

    expect($html)->toBe("<p>{$expected}</p>");
})->with([
    '이어지는 낱말' => [true, '한빛독서회 토론모임에서 발표한'],
    '다른 낱말' => [false, '한빛독서회 토 론모임에서 발표한'],
    '판단할 수 없음' => [null, '한빛독서회 토 론모임에서 발표한'],
]);

test('줄 끝 공백을 기록한 문서는 형태소 분석보다 원문 공백을 따른다', function () {
    $judge = fake_boundary_judge(['한빛독서회 토|론모임에서 발표한' => false]);

    $html = (new PdfXml2Html($judge))->convert(pdf_xml([[
        [200, 100, 700, '한빛독서회 토'],
        [228, 100, 700, '론모임에서 발표한 '],
        [256, 100, 700, '내용을 정리해서 '],
        [284, 100, 300, '공유한다'],
    ]]));

    expect($html)->toBe('<p>한빛독서회 토론모임에서 발표한 내용을 정리해서 공유한다</p>');
});

test('글자마다 공백이 들어간 조각은 낱말 사이의 넓은 공백만 남긴다', function (string $text, string $expected) {
    $html = (new PdfXml2Html)->convert(pdf_xml([[[200, 100, 700, $text]]]));

    expect($html)->toContain($expected);
})->with([
    '글자마다 띄어진 줄' => ['축 제 에 서   선 보 일   창 의 적   작 품 들', '축제에서 선보일 창의적 작품들'],
    '일부 낱말만 벌어진 줄' => ['잎   등   많 은   부분에   정성 을   쏟 고', '잎 등 많은 부분에 정성을 쏟고'],
    '문장 사이를 넓게 띄운 일반 문장' => ['우리는 산책했다.   그리고 함께 식사했다.   이제 돌아갈 때다.   모두 출발하자', '우리는 산책했다. 그리고 함께 식사했다.'],
]);

test('큰 글씨로 쓴 설명문은 제목으로 만들지 않고, 하나뿐인 문장형 소제목은 제목으로 둔다', function (array $large, string $expected_tag) {
    $lines = [];
    foreach (range(0, 7) as $index) {
        $lines[] = [100 + $index * 28, 100, 700, '본문 크기를 정하는 충분히 긴 문장이 이어지는 줄입니다', 14];
    }
    foreach ($large as $index => $text) {
        $lines[] = [400 + $index * 80, 100, 500, $text, 18];
    }

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]));

    expect($html)->toContain("<{$expected_tag}>".$large[0]);
})->with([
    '두 문장이 든 긴 큰 글씨' => [['빵 반죽은 따뜻한 곳에서 한 시간쯤 부풀린 다음 같은 크기로 나누어 둥글게 빚어 두어야 한다. 그동안 오븐을 미리 데워 둔다.'], 'p'],
    '두 문장짜리 짧은 소제목' => [['4. 마무리 - 창틀을 닦는다. 마른 걸레로 물기도 없앤다.'], 'h3'],
    '잇따른 설명문 셋' => [['1. 반죽에는 소금을 아주 조금만 넣는 편이 좋다고 적혀 있었다.', '2. 굽는 시간이 줄면서 겉면이 한결 부드러워졌다.', '3. 장식을 더 화려하게 얹겠다는 계획은 뒤로 미뤘다.'], 'p'],
    '하나뿐인 문장형 소제목' => [['4. 비 오는 날에는 빨래를 실내에서 말리는 편이 나음을 알았다.'], 'h3'],
]);

test('가로로 겹치지 않고 왼쪽 아래에 놓인 줄은 앞줄과 다른 문단이다', function () {
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [200, 100, 700, '표지의 너비를 정하는 충분히 긴 안내 문장이 여기에 놓인다.'],
        [1020, 640, 140, '2020년 10월 20일'],
        [1035, 140, 60, '3,000원'],
    ]]));

    expect($html)->not->toContain('20일3,000원')->not->toContain('20일 3,000원')->toContain('3,000원');
});

test('글줄보다 조금 낮게 놓여도 아래 끝이 떠 있는 작은 번호는 위첨자이고, 바닥까지 닿으면 아니다', function (int $top, string $expected) {
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [200, 100, 80, 'to the park.'],
        [$top, 180, 5, '1', 9],
        [200, 185, 300, ' The library was opened.'],
    ]]));

    expect($html)->toContain($expected);
})->with([
    '2px 낮은 각주 번호' => [202, 'park.<sup>1</sup>'],
    '바닥에 닿는 아래 첨자' => [208, 'park.1'],
]);

test('글줄 아래쪽의 작은 숫자가 앞 글자와 떨어져 있으면 위첨자가 아니다', function () {
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [200, 100, 300, '도서관 규모별 연간대출 건수'],
        [202, 500, 17, '726', 9],
    ]]));

    expect($html)->not->toContain('<sup>');
});

test('일부 장에서만 반복되는 쪽 맨 위의 작은 머리말은 지우고, 문장은 쪽을 넘어 이어진다', function () {
    $body = fn (string $text) => [[30, 250, 300, '장 제목 머리말', 11], [100, 100, 700, $text, 16]];
    $plain = fn (string $text) => [[100, 100, 700, $text, 16]];
    $pages = [
        $body('첫째 쪽의 본문은 줄 끝까지 차 있고 다음 쪽으로'),
        $body('이어지며 둘째 쪽에서도 계속해서 다음 쪽으로'),
        $body('이어지고 셋째 쪽에서 끝난다.'),
    ];
    foreach (range(1, 9) as $number) {
        $pages[] = $plain("머리말이 없는 {$number}번째 다른 장의 본문 문장이다.");
    }

    expect(pdf_html($pages))->not->toContain('장 제목 머리말');
});

test('폭과 간격이 고른 3단 색인은 단마다 차례로 읽고 셋째 단을 여백 메모 박스로 만들지 않는다', function () {
    $lines = [];
    foreach (range(0, 13) as $row) {
        foreach ([[100, '가'], [360, '나'], [620, '다']] as [$left, $column]) {
            $lines[] = [100 + $row * 40, $left, 230, "{$column}단의 {$row}번 항목 12, 34, 56"];
        }
    }

    $html = pdf_html([$lines]);

    expect($html)->not->toContain('c-framed-box')
        ->and(strpos($html, '가단의 13번'))->toBeLessThan(strpos($html, '나단의 0번'))
        ->and(strpos($html, '나단의 13번'))->toBeLessThan(strpos($html, '다단의 0번'));
});

test('항목 사이만 간격을 벌린 3단 색인은 이어지는 줄을 한 항목으로 잇는다', function () {
    $lines = [];
    foreach ([[100, '가'], [360, '나'], [620, '다']] as [$left, $column]) {
        foreach (range(0, 6) as $entry) {
            $lines[] = [100 + $entry * 56, $left, 230, "{$column}단 {$entry}번 항목, 12, 34,"];
            $lines[] = [120 + $entry * 56, $left, 90, '56, 78'];
        }
    }

    expect(pdf_html([$lines]))->toContain('<p>가단 0번 항목, 12, 34, 56, 78</p>');
});

test('쪽 번호가 앞에 오고 넓게 떨어진 목차 항목은 윗줄이 길어도 잇지 않는다', function () {
    $html = pdf_html([[
        [200, 100, 700, '14  긴 제목이 줄 끝까지 차 있는 첫째 장의 목차 항목'],
        [260, 100, 660, '37  긴 제목이 줄 끝까지 차 있는 둘째 장의 목차 항목'],
        [320, 100, 300, '52  셋째 장'],
    ]]);

    expect(substr_count($html, '<p>'))->toBe(3);
});

test('글 속의 http(s) 주소는 링크로 만들고 끝의 문장 부호는 뺀다', function (string $text, string $expected) {
    expect(pdf_html([[[200, 100, 700, $text]]]))->toContain($expected);
})->with([
    '문장 끝 마침표' => ['자세한 내용은 https://example.org/a/b.html. 에서 본다', '<a href="https://example.org/a/b.html">https://example.org/a/b.html</a>. 에서'],
    '쉼표' => ['주소 http://example.org/x, 그리고', '<a href="http://example.org/x">http://example.org/x</a>, 그리고'],
    '괄호 안의 주소' => ['(https://example.org/page)를 보라', '(<a href="https://example.org/page">https://example.org/page</a>)를'],
    '주소 안의 괄호' => ['https://example.org/wiki/A_(b) 참고', '<a href="https://example.org/wiki/A_(b)">https://example.org/wiki/A_(b)</a> 참고'],
    '쿼리의 앰퍼샌드' => ['https://example.org/?a=1&amp;b=2 참고', '<a href="https://example.org/?a=1&amp;b=2">'],
    '점 없는 낱말은 주소가 아니다' => ['https://localhost 라는 글자', 'https://localhost 라는'],
]);

test('줄 끝에서 하이픈으로 끊긴 주소는 굵은 글씨여도 하이픈을 남기고 붙인다', function () {
    $html = pdf_html([[
        [300, 100, 700, '<b>참고 자료의 주소는 http://www.example.org/ar-</b>', 16],
        [328, 100, 300, '<b>chive/page.htm 이다</b>', 16],
    ]]);

    expect($html)->toContain('href="http://www.example.org/ar-chive/page.htm"');
});

test('이미 링크 안에 있는 글은 다시 링크하지 않는다', function () {
    $html = pdf_html([[[300, 100, 300, '용어'], [296, 400, 8, '1', 9], [300, 420, 300, '이다.'], [1000, 100, 500, '1 https://example.org/note 참고', 11]]]);

    expect(substr_count($html, 'href="https://example.org/note"'))->toBe(1);
});

test('들여쓰기 없이 항목 사이만 간격을 벌린 참고문헌은 줄이 짧아도 한 항목으로 잇는다', function () {
    $lines = [];
    foreach (range(0, 7) as $entry) {
        $lines[] = [100 + $entry * 70, 100, 300, "저자{$entry}, 2020, 긴 제목의 앞부분이"];
        $lines[] = [120 + $entry * 70, 100, 120, '뒷부분이다.'];
    }

    expect(pdf_html([$lines]))->toContain('<p>저자0, 2020, 긴 제목의 앞부분이 뒷부분이다.</p>');
});

test('점만 길게 이어진 장식 줄은 문단으로 만들지 않는다', function () {
    $html = pdf_html([[[200, 100, 400, '앞 문단이다.'], [330, 100, 400, '.............................................'], [460, 100, 400, '뒤 문단이다.']]]);

    expect($html)->not->toContain('…')->not->toContain('....')->toContain('<p>앞 문단이다.</p>')->toContain('<p>뒤 문단이다.</p>');
});

test('각주 위의 작은 글씨 번호 목록은 각주가 아니라 본문이다', function () {
    $html = pdf_html([[
        [100, 100, 700, '본문은 이렇게 큰 글씨로 길게 이어지며 여섯 가지를 말한다.'],
        [130, 100, 700, '본문의 둘째 줄도 같은 크기의 글씨로 길게 이어지고 있다.'],
        [160, 100, 700, '본문의 셋째 줄도 같은 크기의 글씨로 길게 이어지고 있다.'],
        [700, 130, 600, '4. 넷째 항목은 본문보다 작은 글씨로 쓴 인용 목록이다.', 14],
        [730, 130, 600, '6. 여섯째 항목도 인용 목록이며 위첨자가 붙는다.', 14],
        [728, 735, 10, '34', 8],
        [820, 100, 600, '34 진짜 각주는 더 작은 글씨다.', 12],
    ]]);

    expect($html)->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">34</a> 진짜 각주는')
        ->and(substr_count($html, 'id="pdf-fn-'))->toBe(1)
        ->and(strpos($html, '넷째 항목'))->toBeLessThan(strpos($html, '<hr>'));
});

test('낱말 사이의 공백 조각은 간격이 좁아도 띄어쓰기로 남기고, 맞붙은 조각은 붙인다', function () {
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [200, 100, 13, '될'],
        [200, 112, 4, ' '],
        [200, 117, 14, '수'],
        [200, 129, 4, ' '],
        [200, 134, 38, '있다고'],
        [200, 170, 49, '평가했다'],
    ]]));

    expect($html)->toContain('될 수 있다고평가했다');
});

test('줄 끝 공백 기록이 빠져도 문장 끝 부호로 끝난 줄 다음은 띄운다', function (string $first, string $second, string $expected) {
    // 앞의 두 줄은 줄 끝 공백을 기록해 이 문서는 원문 공백을 따르는 문서로 판단된다.
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [200, 100, 700, '설문 결과는 서로 큰 '],
        [228, 100, 700, '차이가 없었고 초안과 '],
        [256, 100, 700, $first],
        [284, 100, 300, $second],
    ]]));

    expect($html)->toContain($expected);
})->with([
    '마침표' => ['응답 내용도 같았다.', '그러나 새로운 강조점이 있다', '같았다. 그러나'],
    '닫는 따옴표' => ['그는 “늦었다.”', '그래서 모두 웃었다', '늦었다.” 그래서'],
    '물음표' => ['무엇이 달라졌는가?', '이제 살펴본다', '달라졌는가? 이제'],
    '숫자 사이의 점' => ['증가율은 3.', '5퍼센트였다', '3.5퍼센트'],
    '닫는 따옴표 뒤 조사' => ['그는 “늦었다.”', '고 말했다', '늦었다.”고 말했다'],
    '닫는 괄호 뒤 조사' => ['영어로 “No!”)', '에 표시를 남겼다', '“No!”)에 표시를'],
]);

test('짧은 줄에서 끊긴 문장은 형태소 분석으로 그림 뒤 본문이 앞말에 이어질 때만 잇는다', function (bool $attaches) {
    $pages = [
        [
            [100, 100, 700, '첫째 줄은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정하고', 16],
            [140, 100, 300, '그림과 함께 보는 동호회', 16],
        ],
        [
            [300, 100, 700, '원들 다음 쪽에서 이어지는 문장으로 끝까지 충분히 길게 쓴다', 16],
            [340, 100, 300, '짧은 끝줄이다.', 16],
        ],
    ];
    $figure = ['box' => [0.1, 0.5, 0.9, 0.8], 'src' => 'data:image/jpeg;base64,AAAA'];
    $judge = fake_boundary_judge(['그림과 함께 보는 동호회|원들 다음 쪽에서 이어지는 문장으로 끝까지 충분히 길게 쓴다' => $attaches]);

    $html = (new PdfXml2Html($judge))->convert(pdf_xml($pages), new PdfPageHints(figures: [0 => [$figure]]));

    if ($attaches) {
        expect($html)->toMatch('#동호회원들 다음 쪽[^<]*짧은 끝줄이다\.</p>\n<figure>#u');
    } else {
        expect($html)->toMatch('#동호회</p>\n<figure>.*</figure>\n<p>원들#su');
    }
})->with([
    '이어지는 낱말' => [true],
    '이어지지 않는 낱말' => [false],
]);

function renumbered_html(array $pages): string
{
    return (new PdfXml2Html(renumber_footnotes: true))->convert(pdf_xml($pages));
}

/** 본문 별표 하나와 같은 쪽 아래의 별표 주석 */
function pdf_star_page(string $word): array
{
    return [
        [300, 100, 700, "{$word}* 설명이 이어지는 본문이다.", 17],
        [1000, 100, 500, "* {$word} 주석", 14],
    ];
}

test('번호를 통일하면 쪽마다 반복되는 기호 각주에 문서 순서의 숫자를 매긴다', function () {
    $html = renumbered_html([pdf_star_page('과수원'), pdf_star_page('운동장')]);

    expect($html)
        ->toContain('과수원<sup><a id="pdf-fnref-1" href="#pdf-fn-1">1</a></sup>')
        ->toContain('운동장<sup><a id="pdf-fnref-2" href="#pdf-fn-2">2</a></sup>')
        ->toContain('<p id="pdf-fn-1"><a href="#pdf-fnref-1">1</a> 과수원 주석</p>')
        ->toContain('<p id="pdf-fn-2"><a href="#pdf-fnref-2">2</a> 운동장 주석</p>')
        ->not->toContain('*');
});

test('번호를 통일할 때 각주와 후주를 가리지 않고 본문에 나오는 순서로 매긴다', function () {
    $html = renumbered_html([
        pdf_page_with_references('i', 'ii'),
        pdf_star_page('운동장'),
        [[200, 100, 60, '후주', 18], [260, 100, 600, 'i 첫 번째 후주', 15], [286, 100, 600, 'ii 두 번째 후주', 15]],
    ]);

    expect($html)
        ->toContain('<a id="pdf-fnref-2" href="#pdf-fn-2">1</a>')
        ->toContain('<a id="pdf-fnref-3" href="#pdf-fn-3">2</a>')
        ->toContain('<a id="pdf-fnref-1" href="#pdf-fn-1">3</a>')
        ->toContain('<a href="#pdf-fnref-2">1</a> 첫 번째 후주')
        ->toContain('<a href="#pdf-fnref-1">3</a> 운동장 주석');
});

test('본문과 연결하지 못한 각주는 원래 기호를 남긴다', function () {
    $html = renumbered_html([[[300, 100, 700, '표시가 없는 본문이다.', 17], [1000, 100, 500, '* 짝 없는 주석', 14]]]);

    expect($html)->toContain('<p>* 짝 없는 주석</p>');
});

test('번호 통일을 켜지 않으면 원래 기호를 그대로 둔다', function () {
    expect(pdf_html([pdf_star_page('과수원')]))->toContain('>*</a></sup>');
});

test('두 줄 높이의 큰 번호가 있어도 두 줄의 글을 섞지 않는다', function () {
    $html = pdf_html([[
        [228, 85, 18, '6', 43],
        [228, 101, 9, '.', 43],
        [232, 131, 569, '첫째 줄은 오른쪽 끝까지 이어지는 조'],
        [257, 116, 300, '직을 다룬 문장이다.'],
    ]]);

    expect(strip_tags($html))->toContain('이어지는 조')
        ->and(strip_tags($html))->toMatch('/이어지는 조\s?직을 다룬 문장이다\./u');
});

test('물음표나 느낌표로 끝나는 제목 뒤에 쪽 번호가 붙은 꼬리말도 제거한다', function (string $footer) {
    expect(pdf_with_bottom_line($footer))->not->toContain('어떤 상황');
})->with(['지금은 어떤 상황입니까? 89', '지금은 어떤 상황인가! 89']);

test('대괄호 꼬리표 뒤에 맞춰 깊게 내어 쓴 둘째 줄은 같은 문단으로 잇는다', function () {
    $html = pdf_html([[
        [200, 100, 700, '[붙임2] 이 글은 모임에서 보내 온 의견에 대한 답글로 모임에 보'],
        [228, 164, 100, '낸 글이다.'],
        [300, 100, 700, '새 문단이 시작되어 오른쪽 끝까지 이어지는 줄이다'],
    ]]);

    expect($html)->toMatch('/모임에 보\s?낸 글이다\.<\/p>/u');
});

test('그림 왼쪽에서 끝난 줄은 이웃 줄이 적어도 꽉 찬 줄로 보고 다음 줄과 잇는다', function () {
    // 그림 왼쪽 끝은 x=576이고 좁은 단의 첫 줄은 x=560에서 끝난다.
    $figure = ['box' => [0.64, 0.2, 0.9, 0.3], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [150, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.'],
        [250, 100, 460, '좁은 단의 첫 줄은 알림을 강화하기'],
        [281, 100, 120, '로 했다.'],
        [420, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.'],
    ]]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toMatch('/알림을 강화하기\s?로 했다\./u');
});

test('표 왼쪽에서 끝난 줄은 꽉 찬 줄로 보고 다음 줄과 잇는다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2, [0.64, 0.2, 0.9, 0.3]), [
        [250, 100, 460, '좁은 단의 첫 줄은 알림을 강화하기'],
        [281, 100, 120, '로 했다.'],
        [255, 590, 40, '구분'], [255, 710, 40, '값'],
        [315, 590, 40, '첫째'], [315, 710, 40, '둘째'],
    ]);

    expect($html)->toContain('<table>')->toMatch('/알림을 강화하기\s?로 했다\./u');
});

test('그림·표 앞에 제목 줄이 있어도 그 위에서 끊긴 문장을 다음 쪽의 뒷부분과 잇는다', function (string $title) {
    $figure = ['box' => [0.1, 0.6, 0.7, 0.85], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([
        [
            [200, 100, 700, '본문의 첫 줄은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있고'],
            [228, 100, 700, '두 번째 줄은 이런 현상과 연결되어 있다는 사실을 보'],
            [640, 300, 300, $title, 14],
        ],
        [
            [200, 100, 700, '여 준다. 그리고 다음 문장도 줄 끝까지 이어지는 긴 문장이며'],
            [228, 100, 300, '여기서 끝난다.'],
        ],
    ]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toMatch('/사실을 보\s?여 준다\./u')
        ->and(strpos($html, '여기서 끝난다'))->toBeLessThan(strpos($html, '<figure'))
        ->and($html)->toContain('이용 시간');
})->with(['<그림1> 하루 이용 시간' => ['&lt;그림1&gt; 하루 이용 시간'], '번호 없는 제목' => ['연도별 이용 시간']]);

test('그림 윗변에 걸쳐 옆에 놓인 줄은 아랫줄과 같은 단으로 잇는다', function () {
    // 그림은 x=576, y=264부터 시작하고, 첫 줄(y 250~270)은 윗변에 조금만 걸친다.
    $figure = ['box' => [0.64, 0.22, 0.9, 0.35], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [150, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.'],
        [250, 100, 460, '좁은 단의 첫 줄에는 안내하는 웹사이'],
        [281, 100, 120, '트가 있다.'],
        [460, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 줄 끝까지 차 있다.'],
    ]]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toMatch('/웹사이\s?트가 있다\./u');
});

test('그림 너머로 문장을 이을 때 따로 남기는 짧은 이름표 줄은 서로 붙이지 않는다', function () {
    $figure = ['box' => [0.1, 0.6, 0.7, 0.85], 'src' => 'data:image/jpeg;base64,AAAA'];
    $html = (new PdfXml2Html)->convert(pdf_xml([
        [
            [200, 100, 700, '본문의 첫 줄은 충분히 긴 문장으로 작성되어 줄 끝까지 차 있고'],
            [228, 100, 700, '두 번째 줄은 이런 현상과 연결되어 있다는 사실을 보'],
            [640, 100, 200, '&lt;그림1&gt; 하루 이용 시간', 14],
        ],
        [
            [100, 100, 80, '첫째 항목', 14],
            [128, 100, 80, '둘째 항목', 14],
            [200, 100, 700, '여 준다. 그리고 다음 문장도 줄 끝까지 이어지는 긴 문장이며'],
            [228, 100, 300, '여기서 끝난다.'],
        ],
    ]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->not->toContain('첫째 항목둘째 항목')->not->toContain('첫째 항목 둘째 항목');
});

test('꼬리말 아래에 인쇄 표식 줄이 있어도 외딴 꼬리말을 제거한다', function () {
    $html = pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주나 꼬리말보다 글자가 많아서 본문 크기로 판단된다', 15],
        [1090, 100, 300, '136 | 2010 모임 자료집 2', 14],
        [1160, 60, 100, '책1.indb   136', 9],
    ]]);

    expect($html)->not->toContain('모임 자료집')->not->toContain('indb');
});

test('주소 때문에 글자가 큰 줄이 섞여도 그 앞의 각주까지 각주로 분리한다', function () {
    $html = pdf_html([[
        [150, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단된다', 15],
        [175, 100, 700, '둘째 줄도 본문 글자 크기를 분명히 하려고 충분히 긴 문장으로 이어서 작성해 둔다', 15],
        [200, 100, 200, '첫째 용어', 15],
        [196, 300, 8, '1', 9],
        [200, 320, 100, '와 둘째 용어', 15],
        [196, 420, 8, '2', 9],
        [200, 440, 360, '를 차례로 설명하는 본문이다.', 15],
        [700, 100, 500, '1 첫째 각주의 내용이다', 12],
        [720, 100, 600, 'http://example.test/a/very/long/address', 14],
        [740, 100, 500, '2 둘째 각주의 내용이다', 12],
    ]]);

    expect($html)->toMatch('/<hr>.*첫째 각주의 내용.*둘째 각주의 내용/s');
});

test('연도로 시작하고 쪽 번호로 끝나는 외딴 머리말을 제거한다', function () {
    $html = pdf_html([[
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주나 꼬리말보다 글자가 많아서 본문 크기로 판단된다', 15],
        [1180, 100, 500, '2012년 모임 발표 자료    321', 12],
    ]]);

    expect($html)->not->toContain('발표 자료');
});

test('윗줄과 크기가 같고 위첨자가 없는 쪽 아래의 번호 목록은 각주로 보지 않는다', function () {
    $large = '제목 아래의 설명글은 본문보다 큰 글씨로 길게 작성되어 있어서 문서의 본문 크기는 이 크기로 판단된다';
    $html = pdf_html([[
        [100, 100, 700, $large, 18],
        [125, 100, 700, $large, 18],
        [150, 100, 700, $large, 18],
        [175, 100, 700, $large, 18],
        [650, 100, 700, '아래 목록을 소개하는 문장이다.', 15],
        [700, 100, 500, '1. 첫째 항목이다.', 15],
        [760, 100, 500, '2. 둘째 항목이다.', 15],
    ]]);

    expect($html)->not->toContain('각주');
});

test('본문의 위첨자가 전각 숫자여도 글자가 조금 작은 각주를 분리한다', function () {
    $body = '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단된다';
    $html = pdf_html([[
        [150, 100, 700, $body, 15],
        [175, 100, 700, $body, 15],
        [200, 100, 200, '설명할 용어', 15],
        [196, 300, 16, '１９', 9],
        [200, 320, 480, '에 대한 설명이 이어지는 본문이다.', 15],
        [700, 100, 500, '19) 각주의 내용이다', 14],
    ]]);

    expect($html)->toMatch('/<hr>.*각주의 내용/s');
});

test('표 바로 아래의 출처·주석 줄에는 설명 class를 붙인다', function (string $note) {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '구분'], [255, 500, 60, '인원'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 100, 500, $note],
        [405, 100, 500, '※ 이어지는 둘째 주석'],
    ]);

    expect($html)
        ->toContain("<p class=\"c-caption\">{$note}</p>")
        ->toContain('<p class="c-caption">※ 이어지는 둘째 주석</p>');
})->with([
    '출처' => ['출처: 가상 통계 자료'],
    '괄호 자료' => ['(자료: 가상 통계 자료)'],
    '주' => ['주) 잠정치를 포함한다'],
    '별표' => ['* 괄호 안은 증가율'],
]);

test('표 아래의 보통 문장과 표와 떨어진 주석에는 설명 class를 붙이지 않는다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '구분'], [255, 500, 60, '인원'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 100, 500, '자료를 보면 인원이 늘었다.'],
        [440, 100, 500, '※ 본문 뒤의 안내'],
    ]);

    expect($html)->not->toContain('c-caption');
});

function pdf_html_with_rule(array $lines): string
{
    return (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(footnote_rules: [0 => 0.8]));
}

test('구분선 아래의 번호 없는 출처 줄은 각주 위의 출처 항목에 모은다', function () {
    $html = pdf_html_with_rule([
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단된다', 15],
        [325, 100, 200, '설명할 용어', 15],
        [321, 300, 8, '1', 9],
        [325, 320, 480, '에 대한 설명이 이어지는 본문이다.', 15],
        [1000, 100, 500, '출처: 가상 학술지 3호. 번역: 가상 번역자.', 12],
        [1022, 100, 500, '1 첫째 각주의 내용이다', 12],
    ]);

    expect($html)->toMatch('#<hr>\n<p><strong>출처</strong></p>\n<p>가상 학술지 3호\. 번역: 가상 번역자\.</p>\n<hr>\n<p><strong>각주</strong></p>#u');
});

test('출처 항목에서 번역이나 원문 표시로 시작하는 글은 표시를 남긴다', function () {
    $html = pdf_html_with_rule([
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단된다', 15],
        [1000, 100, 500, '<b>출처</b> : 가상 학술지 3호.', 12],
        [1022, 100, 500, '번역: 가상 번역자.', 12],
    ]);

    expect($html)->toContain("<p><strong>출처</strong></p>\n<p>가상 학술지 3호.</p>\n<p>번역: 가상 번역자.</p>");
});

test('구분선 아래의 번호 없는 설명 글은 문장을 끊지 않고 각주 목록에 둔다', function () {
    $html = pdf_html_with_rule([
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단되고 다음 줄로', 15],
        [1000, 100, 700, '이 글은 가상의 상황을 다룬 설명이며 자세한 내용은', 14],
        [1022, 100, 300, '다음 글에서 다룬다.', 14],
    ]);

    expect($html)->toMatch('#다음 줄로</p>\n<hr>\n<p><strong>각주</strong></p>\n<p>이 글은 가상의 상황을 다룬 설명이며 자세한 내용은 다음 글에서 다룬다\.</p>#u');
});

test('구분선에서 멀리 떨어진 작은 글씨는 각주로 옮기지 않는다', function () {
    $html = pdf_html_with_rule([
        [300, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 각주보다 글자가 많아서 본문 크기로 판단된다', 15],
        [1100, 100, 500, '※ 일부 주제는 바뀔 수 있습니다.', 12],
    ]);

    expect($html)->not->toContain('각주</strong>');
});

test('오른쪽 정렬된 출처 줄에도 정렬을 유지한 채 설명 class를 붙인다', function () {
    $html = pdf_html_with_table(pdf_table(2, 2), [
        [255, 100, 60, '구분'], [255, 500, 60, '인원'],
        [315, 100, 60, '항목'], [315, 500, 40, '35'],
        [380, 600, 200, '자료: 가상 통계'],
        [430, 100, 700, '표 아래에 이어지는 본문으로 오른쪽 끝을 알 수 있게 한다', 16],
    ]);

    expect($html)->toContain('<p class="c-caption" style="text-align: right;">자료: 가상 통계</p>');
});

function pdf_two_page_tables(array $second_table, array $second_page_lines = [], bool $bold = false): string
{
    $text = static fn (string $value): string => $bold ? "<b>{$value}</b>" : $value;
    $row = static fn (int $top, string $name, string $count): array => [[$top, 100, 60, $text($name)], [$top, 500, 60, $text($count)]];
    $first = [
        [190, 100, 700, '표 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        ...$row(975, '구분', '인원'),
        ...$row(1035, '첫째', '35'),
    ];
    $top = (int) round($second_table['box'][1] * 1200);
    $second = [...$second_page_lines, ...$row($top + 15, '둘째', '47'), ...$row($top + 75, '셋째', '59')];

    return (new PdfXml2Html)->convert(pdf_xml([$first, $second]), new PdfPageHints(tables: [
        0 => [pdf_table(2, 2, [0.1, 0.8, 0.9, 0.9])],
        1 => [$second_table],
    ]));
}

test('쪽을 넘어 이어지는 표는 하나로 합친다', function () {
    $html = pdf_two_page_tables(pdf_table(2, 2, [0.1, 0.1, 0.9, 0.2]));

    expect(substr_count($html, '<table'))->toBe(1)
        ->and($html)->toContain('<tr><td>첫째</td><td>35</td></tr><tr><td>둘째</td><td>47</td></tr><tr><td>셋째</td><td>59</td></tr></tbody></table>');
});

test('이어진 표의 첫 행이 머리글로 읽혀도 본문 행으로 되돌린다', function () {
    $html = pdf_two_page_tables(pdf_table(2, 2, [0.1, 0.1, 0.9, 0.2]), bold: true);

    expect(substr_count($html, '<thead>'))->toBe(1)
        ->and($html)->toContain('<tr><td><strong>둘째</strong></td><td><strong>47</strong></td></tr>');
});

test('열 배치가 다르거나 사이에 본문이 있으면 다음 쪽의 표를 합치지 않는다', function (array $table, array $lines) {
    expect(substr_count(pdf_two_page_tables($table, $lines), '<table'))->toBe(2);
})->with([
    '열 너비가 다름' => [fn () => [...pdf_table(2, 2, [0.1, 0.1, 0.9, 0.2]), 'cells' => array_map(
        static fn (array $cell): array => [...$cell, 'box' => [$cell['col'] === 0 ? 0.1 : 0.3, $cell['box'][1], $cell['col'] === 0 ? 0.3 : 0.9, $cell['box'][3]]],
        pdf_table(2, 2, [0.1, 0.1, 0.9, 0.2])['cells']
    )], []],
    '사이에 본문' => [fn () => pdf_table(2, 2, [0.1, 0.1, 0.9, 0.2]), [[70, 100, 700, '다음 표를 소개하는 본문 문장이 여기에 있다', 16]]],
    '쪽 중간에서 시작' => [fn () => pdf_table(2, 2, [0.1, 0.4, 0.9, 0.5]), []],
]);

test('그려지지 않은 글자에 겹친 그려진 숫자는 지우지 않는다', function () {
    $lines = [
        [100, 100, 700, '본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [140, 100, 700, '둘째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        [180, 100, 700, '셋째 줄도 충분히 긴 문장으로 작성되어 있으며 이어지는 내용이다', 16],
        // 다른 쪽 그래프의 범례가 보이지 않게 겹쳐 있다.
        [292, 150, 200, '보이지 않는 그래프 범례', 14],
        [300, 200, 30, '8.65', 14],
    ];
    $glyphs = [[100 / 900, 115 / 1200], [100 / 900, 155 / 1200], [100 / 900, 195 / 1200], [200 / 900, 312 / 1200], [207 / 900, 312 / 1200], [214 / 900, 312 / 1200], [221 / 900, 312 / 1200]];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(label_glyphs: [0 => $glyphs]));

    expect($html)->toContain('8.65')->not->toContain('범례');
});

test('화면에 없다고 확인된 글은 결과에서 뺀다', function () {
    $lines = [[100, 100, 700, '보이는 본문 문장이 여기에 있다', 16], [300, 100, 500, '잘려 나간 차례의 첫 줄', 16]];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(invisible_text: [0 => ['300,100,500' => true]]));

    expect($html)->toContain('보이는 본문')->not->toContain('잘려 나간');
});

test('글 옆 그림 위에 놓인 두 줄 설명은 본문 줄과 섞지 않고 그림 설명으로 옮긴다', function () {
    // 그림은 x 450~810, y 540~780. 설명 둘째 줄(508)은 왼쪽 본문 줄(501)과 높이가 겹친다.
    $lines = [
        [444, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [472, 100, 350, '그림을 피해 일찍 줄을 바꾼 줄은,', 16],
        [492, 460, 320, '그림 1 검색 결과에 제목만 보여서 내용을 알 수가', 14],
        [501, 100, 250, '왼쪽 좁은 단의 첫 줄이 여기에서', 16],
        [508, 504, 50, '없었다.', 14],
        [530, 100, 250, '다음 줄로 자연스럽게 이어진다.', 16],
    ];
    $figure = ['box' => [0.5, 0.45, 0.9, 0.65], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)
        ->toContain('<figcaption>그림 1 검색 결과에 제목만 보여서 내용을 알 수가 없었다.</figcaption>')
        ->toContain('그림을 피해 일찍 줄을 바꾼 줄은, 왼쪽 좁은 단의 첫 줄이 여기에서');
});

test('그림 앞이 닫는 괄호로 끝나도 다음 줄이 인용 조사로 시작하면 한 문장으로 잇는다', function (string $next, bool $joined) {
    $html = (new PdfXml2Html)->convert(pdf_xml([[
        [220, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [250, 100, 700, '둘째 줄도 본문 폭을 가득 채우는 길이로 작성해 두며 다음 줄로 이어지고', 16],
        [280, 100, 300, '그 모임의 이름(나중엔 ‘새 모임’)', 16],
        [800, 100, 700, $next, 16],
    ]]), new PdfPageHints(figures: [0 => [['box' => [0.1, 0.4, 0.9, 0.6], 'src' => 'data:image/jpeg;base64,AAAA']]]));

    expect(str_contains($html, "‘새 모임’)</p>\n<figure>"))->toBe(! $joined);
})->with([
    '인용 조사' => ['이라고 검색하면 우리 글이 나오기는 했다는 충분히 긴 문장이다.', true],
    '새 문장' => ['다음 문단은 그림 아래에서 새로 시작하는 충분히 긴 문장이다.', false],
]);

test('괄호로 끝난 줄 아래의 가운데 맞춘 줄은 그림 앞에서 사라지지 않는다', function () {
    $html = pdf_html_with_figure([
        [280, 100, 700, '둘째 줄은 본문 폭을 가득 채운 뒤에 괄호로 끝나는 문장이다(덧붙인 설명)', 16],
        [400, 350, 200, '가운데 놓인 안내 줄이다.', 16],
    ]);

    expect($html)->toContain('가운데 놓인 안내 줄이다.');
});

test('그림 오른쪽의 작은 글씨 줄들은 하나의 그림 설명으로 묶고 끊긴 낱말은 붙인다', function (int $size, bool $is_caption) {
    // 그림은 x 90~360, y 480~720. 설명은 그림 오른쪽 아래에 세 줄로 놓인다.
    $lines = [
        [250, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [650, 380, 200, '어느 모임의 연령 분', $size],
        [668, 380, 200, '포와 인구에 견준 ', $size],
        [686, 380, 60, '비율', $size],
        [800, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 있다', 16],
    ];
    $figure = ['box' => [0.1, 0.4, 0.4, 0.6], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect(str_contains($html, '<figcaption>어느 모임의 연령 분포와 인구에 견준 비율</figcaption>'))->toBe($is_caption);
})->with([
    '본문보다 작은 글씨' => [14, true],
    '본문 크기 글씨' => [16, false],
]);

test('그림 오른쪽의 빈 글은 그림 설명으로 가져가지 않는다', function (string $label) {
    $lines = [
        [250, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [650, 380, 40, $label, 14],
        [800, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 있다', 16],
    ];
    $figure = ['box' => [0.1, 0.4, 0.4, 0.6], 'src' => 'data:image/jpeg;base64,AAAA'];

    expect((new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]])))->not->toContain('<figcaption>');
})->with([
    '줄 바꿈 없는 공백' => ["\u{00A0}"],
]);

test('글 옆 그림의 위와 아래에 설명이 모두 있으면 한 설명에 줄을 바꿔 담는다', function () {
    $lines = [
        [444, 100, 700, '그림 위의 본문은 충분히 긴 문장으로 작성되어 있으며 본문 크기를 정한다', 16],
        [515, 460, 200, '그림 1 위쪽 설명', 14],
        [515, 100, 250, '왼쪽 좁은 단의 본문 줄이다.', 16],
        [785, 460, 80, '대화창 5', 14],
        [900, 100, 700, '그림 아래의 본문도 충분히 긴 문장으로 작성되어 있다', 16],
    ];
    $figure = ['box' => [0.5, 0.45, 0.9, 0.65], 'src' => 'data:image/jpeg;base64,AAAA'];

    $html = (new PdfXml2Html)->convert(pdf_xml([$lines]), new PdfPageHints(figures: [0 => [$figure]]));

    expect($html)->toContain('<figcaption>그림 1 위쪽 설명<br>대화창 5</figcaption></figure>')
        ->and(substr_count($html, '<figcaption>'))->toBe(1);
});
