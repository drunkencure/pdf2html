<?php

use Drunkencure\Pdf2Html\Exceptions\ConversionFailedException;
use Drunkencure\Pdf2Html\Exceptions\ExecutableNotFoundException;
use Drunkencure\Pdf2Html\Exceptions\UnreadablePdfTextException;
use Drunkencure\Pdf2Html\Executable;
use Drunkencure\Pdf2Html\PdfConverter;
use Psr\Log\AbstractLogger;

function converter_temp_dir(): string
{
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pdf2html-test-'.uniqid();
    mkdir($directory);

    return $directory;
}

test('PDF 파일을 문단 HTML로 바꾼다', function () {
    $html = (new PdfConverter)->convert(fixture_path('example.pdf'));

    expect($html)->toContain('<p>보통의 문장입니다.')
        ->and($html)->toContain('굵게 표시된 문장입니다.');
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('PDF 내용을 받아도 파일과 같은 결과를 낸다', function () {
    $converter = new PdfConverter;

    expect($converter->convertContent((string) file_get_contents(fixture_path('example.pdf'))))
        ->toBe($converter->convert(fixture_path('example.pdf')));
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('변환이 끝나면 작업 폴더를 지운다', function () {
    $temp_dir = converter_temp_dir();

    (new PdfConverter(temp_dir: $temp_dir))->convert(fixture_path('example.pdf'));

    expect(glob($temp_dir.DIRECTORY_SEPARATOR.'*'))->toBe([]);
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('pdftocairo와 pdftoppm 없이도 글은 변환한다', function () {
    $html = (new PdfConverter(pdftocairo: null, pdftoppm: null, boundary_judge: null))->convert(fixture_path('example.pdf'));

    expect($html)->toContain('보통의 문장입니다.');
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('pdftohtml이 없으면 예외를 던지고 작업 폴더를 남기지 않는다', function () {
    $temp_dir = converter_temp_dir();

    expect(fn () => (new PdfConverter(pdftohtml: '/없는/경로/pdftohtml', temp_dir: $temp_dir))->convert(fixture_path('example.pdf')))
        ->toThrow(ExecutableNotFoundException::class)
        ->and(glob($temp_dir.DIRECTORY_SEPARATOR.'*'))->toBe([]);
});

test('작업 폴더 경로에 대괄호가 있어도 변환이 끝나면 남기는 파일이 없다', function () {
    $temp_dir = converter_temp_dir().DIRECTORY_SEPARATOR.'작업[1]';

    (new PdfConverter(temp_dir: $temp_dir))->convertContent((string) file_get_contents(fixture_path('example.pdf')));

    expect(array_diff(scandir($temp_dir), ['.', '..']))->toBe([]);
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('변환에 실패해도 숨김 파일까지 지우고 링크가 가리키는 바깥 폴더는 그대로 둔다', function () {
    $base = converter_temp_dir();
    $temp_dir = $base.DIRECTORY_SEPARATOR.'작업[1]';
    $outside = $base.DIRECTORY_SEPARATOR.'바깥';
    mkdir($outside);
    file_put_contents($outside.DIRECTORY_SEPARATOR.'남길 파일', '내용');

    $pdftohtml = $base.DIRECTORY_SEPARATOR.'pdftohtml';
    file_put_contents($pdftohtml, "#!/bin/sh\nfor last; do :; done\ndir=\$(dirname \"\$last\")\ntouch \"\$dir/.hidden\"\nln -s '{$outside}' \"\$dir/link\"\nexit 1\n");
    chmod($pdftohtml, 0755);

    expect(fn () => (new PdfConverter(pdftohtml: $pdftohtml, temp_dir: $temp_dir))->convertContent('내용'))
        ->toThrow(ConversionFailedException::class)
        ->and(array_diff(scandir($temp_dir), ['.', '..']))->toBe([])
        ->and($outside.DIRECTORY_SEPARATOR.'남길 파일')->toBeFile();
})->skip(PHP_OS_FAMILY === 'Windows', '셸 스크립트를 실행할 수 있어야 합니다.');

/** 정해진 바이트까지만 쓸 수 있는 저장 공간. 디스크가 가득 찬 서버를 흉내 낸다. */
class FullDiskStream
{
    public $context;

    public static int $free = 0;

    /** @var array<string, true> 남아 있는 폴더와 파일 */
    public static array $paths = [];

    /** @var array<int, string> */
    private array $names = [];

    public function mkdir(string $path): bool
    {
        return self::$paths[$path] = true;
    }

    public function rmdir(string $path): bool
    {
        unset(self::$paths[$path]);

        return true;
    }

    public function unlink(string $path): bool
    {
        return $this->rmdir($path);
    }

    public function stream_open(string $path): bool
    {
        return self::$paths[$path] = true;
    }

    public function stream_write(string $data): int
    {
        $written = min(strlen($data), self::$free);
        self::$free -= $written;

        return $written;
    }

    public function dir_opendir(string $path): bool
    {
        $children = array_filter(array_keys(self::$paths), static fn (string $child): bool => dirname($child) === $path);
        $this->names = array_map(basename(...), array_values($children));

        return true;
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->names) ?? false;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path): array|false
    {
        return isset(self::$paths[$path]) ? ['mode' => str_ends_with($path, '.pdf') ? 0100600 : 0040700] : false;
    }
}

test('PDF를 다 저장하지 못하면 변환하지 않고 원인을 알린 뒤 작업 폴더를 지운다', function (int $free) {
    stream_wrapper_register('fulldisk', FullDiskStream::class);
    FullDiskStream::$free = $free;
    FullDiskStream::$paths = [];
    set_error_handler(static fn (): bool => true, E_WARNING);

    try {
        expect(fn () => (new PdfConverter(temp_dir: 'fulldisk://temp'))->convertContent(str_repeat('x', 100)))
            ->toThrow(ConversionFailedException::class, "Failed to write pdf to workspace\nOutput:\nPDF를 작업 폴더에 저장하지 못했습니다.")
            ->and(FullDiskStream::$paths)->toBe([]);
    } finally {
        restore_error_handler();
        stream_wrapper_unregister('fulldisk');
    }
})->with(['하나도 못 씀' => 0, '일부만 씀' => 40]);

test('XML에서 쓸 수 없는 제어 문자만 지우고 이모지 같은 보조 평면 문자는 남긴다', function () {
    expect(PdfConverter::strip_invalid_xml_chars("가\x01나\u{1F600}다"))->toBe("가나\u{1F600}다");
});

test('글머리 기호로 쓰인 보조 평면의 사용자 정의 영역 문자는 지운다', function () {
    expect(PdfConverter::strip_invalid_xml_chars("\u{F02EE}가\u{1F600}\u{10FFFD}"))->toBe("가\u{1F600}");
});

test('문서 전체 그림 상한을 주면 넘는 그림을 빼고 로거에 알린다', function () {
    $logger = new class extends AbstractLogger
    {
        /** @var array<int, string> */
        public array $levels = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->levels[] = (string) $level;
        }
    };

    $html = (new PdfConverter(logger: $logger, total_image_size_limit: 1))->convert(fixture_path('figure.pdf'));

    expect($html)->not->toContain('<img')
        ->and($logger->levels)->toContain('warning');
})->skip(fn () => Executable::resolve('pdftoppm') === null || ! is_file(fixture_path('figure.pdf')), 'pdftoppm과 그림이 든 PDF가 필요합니다.');

test('XML에 섞인 CP949 글꼴 이름은 UTF-8로 바꾸고 다른 줄은 그대로 둔다', function () {
    $font = mb_convert_encoding('휴먼고딕', 'CP949', 'UTF-8');
    $xml = "<pdf2xml>\n\t<fontspec id=\"0\" family=\"INPILL+{$font}\"/>\n<text>한글 본문</text>\n</pdf2xml>";

    expect(PdfConverter::to_utf8($xml))
        ->toBe("<pdf2xml>\n\t<fontspec id=\"0\" family=\"INPILL+휴먼고딕\"/>\n<text>한글 본문</text>\n</pdf2xml>");
});

test('글꼴 줄이 아닌 곳의 깨진 바이트는 대체 문자로 바꿔 나머지 글을 살린다', function () {
    $result = PdfConverter::to_utf8("<text>앞\xC8 뒤</text>");

    expect(mb_check_encoding($result, 'UTF-8'))->toBeTrue()
        ->and($result)->toContain('<text>앞')->toContain('뒤</text>');
});

test('정상 UTF-8 XML은 바꾸지 않는다', function () {
    expect(PdfConverter::to_utf8('<text>한글 “인용” 😀</text>'))->toBe('<text>한글 “인용” 😀</text>');
});

function pdffonts_output(string $name, string $encoding = 'Identity-H', string $uni = 'no'): string
{
    return "name type encoding emb sub uni object ID\n--- ---\n{$name} CID Type 0C {$encoding} yes yes {$uni} 10 0\n";
}

function font_xml(string $family, string $text): string
{
    return "<fontspec id=\"0\" size=\"12\" family=\"{$family}\" color=\"#000\"/>\n<text top=\"1\" left=\"1\" width=\"1\" height=\"1\" font=\"0\">".htmlspecialchars($text, ENT_XML1).'</text>';
}

test('글자 코드표가 없는 글꼴의 글자가 읽을 수 없는 값이면 읽을 수 없는 PDF로 본다', function () {
    expect(PdfConverter::is_unreadable_text(pdffonts_output('AB+TTF'), font_xml('AB+TTF', str_repeat('㜄ᚫ]WS`^_G ', 40))))->toBeTrue();
});

test('영어가 다른 대문자로 밀려 읽히면 읽을 수 없는 PDF로 본다', function () {
    // 글꼴 안의 번호가 글자로 읽히면 "the library"가 "WKH OLEUDU\"가 된다.
    $shifted = strtr('the public library lends books and maps to every visitor ', array_combine(range('a', 'z'), array_map(static fn (string $letter): string => chr(ord($letter) - 29), range('a', 'z'))));

    expect(PdfConverter::is_unreadable_text(pdffonts_output('AB+TTF', 'Custom'), font_xml('AB+TTF', str_repeat($shifted, 20))))->toBeTrue();
});

test('짧은 대문자 문구가 번호만 바뀌며 반복되는 문서도 거절하지 않는다', function (string $phrase) {
    $lines = implode(' ', array_map(static fn (int $number): string => "{$phrase} {$number}", range(1, 30)));

    expect(PdfConverter::is_unreadable_text(pdffonts_output('AB+TTF', 'Custom'), font_xml('AB+TTF', $lines)))->toBeFalse();
})->with([
    'READABLE ENGLISH TEXT IN THIS SECTION', 'QUALITY CONTROL', 'NETWORK SECURITY', 'PROJECT SUMMARY',
    'COPYRIGHT', 'PRODUCT CODE', 'QUICK GUIDE', 'CHECKLIST', 'QUICK BROWN FOX',
    'KEYWORD', 'KEYWORDS', 'GROUP ID',
]);

test('짧은 문구가 다른 대문자로 밀려 읽힌 채 반복되면 읽을 수 없는 PDF로 본다', function (string $shifted) {
    $lines = implode(' ', array_map(static fn (int $number): string => "{$shifted} {$number}", range(1, 80)));

    expect(PdfConverter::is_unreadable_text(pdffonts_output('AB+TTF', 'Custom'), font_xml('AB+TTF', $lines)))->toBeTrue();
})->with([
    'product code' => ['SURGXFW FRGH'],
    'the' => ['WKH'],
]);

test('읽을 수 있는 문서는 거절하지 않는다', function (string $fonts, string $text) {
    expect(PdfConverter::is_unreadable_text($fonts, font_xml('AB+TTF', $text)))->toBeFalse();
})->with([
    '코드표는 없지만 한글이 읽힌다' => [pdffonts_output('AB+TTF'), str_repeat('읽을 수 있는 한글 본문 ', 40)],
    '코드표는 없지만 영문이 읽힌다' => [pdffonts_output('AB+TTF', 'Custom'), str_repeat('readable english text ', 40)],
    '코드표는 없지만 대문자로만 쓴 영문이 읽힌다' => [pdffonts_output('AB+TTF', 'Custom'), str_repeat('THE PUBLIC LIBRARY LENDS BOOKS AND MAPS TO EVERY VISITOR ', 20)],
    '코드표가 있는 글꼴의 기호' => [pdffonts_output('AB+TTF', uni: 'yes'), str_repeat('※▶◆■□ ', 60)],
    '글자가 몇 개 없다' => [pdffonts_output('AB+TTF'), '(46.6%)'],
    '숫자만 있다' => [pdffonts_output('AB+TTF'), str_repeat('123456 ', 60)],
]);

test('변환하면 단계별로 걸린 시간을 로거에 debug로 한 번 남긴다', function () {
    $logger = new class extends AbstractLogger
    {
        /** @var array<int, array{level: string, message: string, context: array<string, mixed>}> */
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
        }
    };

    (new PdfConverter(logger: $logger))->convert(fixture_path('example.pdf'));

    $timings = array_values(array_filter($logger->records, fn (array $record): bool => $record['message'] === 'PDF 변환 단계별 시간'));
    expect($timings)->toHaveCount(1)
        ->and($timings[0]['level'])->toBe('debug')
        ->and($timings[0]['context']['succeeded'])->toBeTrue()
        ->and($timings[0]['context']['pages'])->toBe(1)
        ->and($timings[0]['context']['stages_ms'])->toHaveKeys(['글자 추출', 'HTML 조립']);
})->skip(fn () => Executable::resolve('pdftohtml') === null, 'pdftohtml 실행 파일이 필요합니다.');

test('동시에 만드는 프로세스 수와 상관없이 결과가 같다', function () {
    expect((new PdfConverter(workers: 4))->convert(fixture_path('figure.pdf')))
        ->toBe((new PdfConverter(workers: 1))->convert(fixture_path('figure.pdf')));
})->skip(fn () => Executable::resolve('pdftocairo') === null || Executable::resolve('pdftoppm') === null || ! is_file(fixture_path('figure.pdf')), 'pdftocairo, pdftoppm과 그림이 든 PDF가 필요합니다.');

test('글자 정보가 없는 글꼴의 PDF는 변환하지 않고 예외를 던진다', function () {
    $directory = converter_temp_dir();
    $pdffonts = $directory.DIRECTORY_SEPARATOR.'pdffonts';
    file_put_contents($pdffonts, "#!/bin/sh\ncat <<'EOF'\n".pdffonts_output('AB+TTF')."EOF\n");
    chmod($pdffonts, 0755);
    $pdftohtml = $directory.DIRECTORY_SEPARATOR.'pdftohtml';
    $xml = '<?xml version="1.0" encoding="UTF-8"?><pdf2xml><page number="1" height="900" width="600">'.font_xml('AB+TTF', str_repeat('㜄ᚫ]WS`^_G ', 40)).'</page></pdf2xml>';
    file_put_contents($pdftohtml, "#!/bin/sh\nfor last; do :; done\ncat > \"\$last\" <<'EOF'\n{$xml}\nEOF\n");
    chmod($pdftohtml, 0755);

    expect(fn () => (new PdfConverter(pdftohtml: $pdftohtml, pdftocairo: null, pdftoppm: null, pdffonts: $pdffonts))->convert(fixture_path('example.pdf')))
        ->toThrow(UnreadablePdfTextException::class);
});
