<?php

namespace Drunkencure\Pdf2Html;

use Drunkencure\Pdf2Html\Exceptions\ConversionFailedException;
use Drunkencure\Pdf2Html\Exceptions\ExecutableNotFoundException;
use Drunkencure\Pdf2Html\Exceptions\UnreadablePdfTextException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * PDF 파일을 HTML로 바꾸는 전체 순서를 맡는다.
 *
 * 1. pdftohtml로 글자 좌표가 담긴 XML을 만든다.
 * 2. pdftocairo로 페이지를 SVG로 그려 박스·표·그림·글리프 위치(PdfPageHints)를 찾는다.
 * 3. 그림 영역을 pdftoppm으로 이미지로 만든다.
 * 4. PdfXml2Html이 XML과 부가 정보로 HTML을 조립한다.
 *
 * pdftocairo·pdftoppm·pdffonts·MeCab은 없어도 된다. 없으면 표·박스·그림, 읽을 수 없는 글꼴 검사, 줄바꿈 자리 띄어쓰기 판단을 빼고 변환한다.
 */
class PdfConverter
{
    /** 읽을 수 없는 글자가 전체의 이 비율 이상이고 이 수 이상이면 변환하지 않는다 */
    private const UNREADABLE_SHARE = 0.5;

    private const UNREADABLE_MIN_CHARS = 200;

    /** 글꼴의 글자 가운데 한글·영문이 이 비율보다 적으면 읽을 수 없는 글꼴이다 */
    private const READABLE_FONT_SHARE = 0.2;

    /** 대문자 가운데 모음과 영어에 흔한 글자가 이 비율 이상이어야 제대로 읽힌 영어로 본다 */
    private const ENGLISH_VOWEL_SHARE = 0.25;

    private const ENGLISH_COMMON_SHARE = 0.5;

    /** 서로 다른 대문자 낱말의 글자를 모두 합쳐 이 수보다 적으면 비율만으로 판단하지 않는다 */
    private const ENGLISH_MIN_SAMPLE = 60;

    /** @var array<string, float> 단계별로 걸린 시간(초) */
    private array $timings = [];

    private int $page_count = 0;

    /**
     * @param  string  $pdftohtml  pdftohtml 실행 파일 이름이나 경로
     * @param  string|null  $pdftocairo  pdftocairo 실행 파일. null이면 표·박스·그림을 찾지 않는다
     * @param  string|null  $pdftoppm  pdftoppm 실행 파일. null이면 그림을 넣지 않는다
     * @param  HangulBoundaryJudge|null  $boundary_judge  줄바꿈 자리의 한글 띄어쓰기 판단기. null이면 판단 없이 띄운다
     * @param  LoggerInterface|null  $logger  그림이 용량 상한을 넘어 빠질 때 경고를, 변환마다 단계별 걸린 시간을 debug로 남긴다
     * @param  string|null  $temp_dir  작업 폴더를 만들 곳. null이면 시스템 임시 폴더
     * @param  int|null  $image_size_limit  그림 하나의 상한(data URI 글자 수). 넘으면 해상도를 낮춘다. null이면 제한 없음
     * @param  int|null  $total_image_size_limit  문서 전체 그림의 상한(data URI 글자 수 합계). 넘으면 해상도를 낮추고 그래도 넘으면 큰 그림부터 뺀다. null이면 제한 없음
     * @param  string|null  $pdffonts  pdffonts 실행 파일. 글꼴에 글자 정보가 없는 PDF를 가려낸다. null이면 검사하지 않는다
     * @param  bool  $renumber_footnotes  각주와 후주의 표시(*, †, i 등)를 본문에 나오는 순서의 숫자로 바꾼다
     * @param  int  $workers  쪽 SVG와 그림을 동시에 만들 Poppler 프로세스 수. 1이면 하나씩 실행한다. CPU 코어가 적으면 낮게 둔다
     */
    public function __construct(
        private string $pdftohtml = 'pdftohtml',
        private ?string $pdftocairo = 'pdftocairo',
        private ?string $pdftoppm = 'pdftoppm',
        private ?HangulBoundaryJudge $boundary_judge = new HangulBoundaryJudge,
        private ?LoggerInterface $logger = null,
        private ?string $temp_dir = null,
        private ?int $image_size_limit = null,
        private ?int $total_image_size_limit = null,
        private ?string $pdffonts = 'pdffonts',
        private int $workers = 1,
        private bool $renumber_footnotes = false,
    ) {}

    /**
     * PDF 파일을 본문 HTML로 바꾼다. 작업 파일은 따로 만든 임시 폴더에 두고 끝나면 지운다.
     *
     * @throws ExecutableNotFoundException pdftohtml이 없을 때
     * @throws ConversionFailedException 변환에 실패했을 때
     * @throws UnreadablePdfTextException 글꼴에 글자 정보가 없어 글자를 읽을 수 없을 때
     */
    public function convert(string $pdf_file): string
    {
        $workspace = $this->make_workspace();

        try {
            return $this->convert_with_timing($pdf_file, $workspace);
        } finally {
            $this->remove_directory($workspace);
        }
    }

    /**
     * PDF 내용(바이트)을 받아 본문 HTML로 바꾼다.
     *
     * @throws ExecutableNotFoundException pdftohtml이 없을 때
     * @throws ConversionFailedException PDF를 작업 폴더에 저장하지 못했거나 변환에 실패했을 때
     * @throws UnreadablePdfTextException 글꼴에 글자 정보가 없어 글자를 읽을 수 없을 때
     */
    public function convertContent(string $content): string
    {
        $workspace = $this->make_workspace();

        try {
            $pdf_file = $workspace.DIRECTORY_SEPARATOR.'document.pdf';
            if (@file_put_contents($pdf_file, $content) !== strlen($content)) {
                throw new ConversionFailedException('Failed to write pdf to workspace', 0, '', "PDF를 작업 폴더에 저장하지 못했습니다. 디스크 공간과 쓰기 권한을 확인하세요: {$pdf_file}");
            }

            return $this->convert_with_timing($pdf_file, $workspace);
        } finally {
            $this->remove_directory($workspace);
        }
    }

    /**
     * 변환하고, 단계별로 걸린 시간을 로거에 debug로 남긴다.
     */
    private function convert_with_timing(string $pdf_file, string $workspace): string
    {
        $this->timings = [];
        $this->page_count = 0;
        $started_at = microtime(true);
        $succeeded = false;

        try {
            $html = $this->convert_in($pdf_file, $workspace);
            $succeeded = true;

            return $html;
        } finally {
            $this->logger?->debug('PDF 변환 단계별 시간', [
                'succeeded' => $succeeded,
                'pages' => $this->page_count,
                'bytes' => is_file($pdf_file) ? filesize($pdf_file) : 0,
                'total_ms' => (int) round((microtime(true) - $started_at) * 1000),
                'stages_ms' => array_map(static fn (float $seconds): int => (int) round($seconds * 1000), $this->timings),
            ]);
        }
    }

    /**
     * 걸린 시간을 단계 이름에 더하며 실행한다.
     */
    private function timed(string $stage, callable $work): mixed
    {
        $started_at = microtime(true);
        try {
            return $work();
        } finally {
            $this->timings[$stage] = ($this->timings[$stage] ?? 0) + microtime(true) - $started_at;
        }
    }

    private function convert_in(string $pdf_file, string $workspace): string
    {
        $pdftohtml = Executable::resolve($this->pdftohtml);
        if ($pdftohtml === null) {
            throw new ExecutableNotFoundException("pdftohtml executable is not found: {$this->pdftohtml}");
        }

        $out_file = $workspace.DIRECTORY_SEPARATOR.'document.xml';

        $process = new Process([$pdftohtml, '-xml', '-i', '-hidden', '-enc', 'UTF-8', $pdf_file, $out_file]);
        $process->setTimeout(null);
        $cmd = $process->getCommandLine();
        $output = [];
        $exit_code = -1;
        $this->timed('글자 추출', function () use ($process, &$output, &$exit_code): void {
            try {
                $process->run();
                $exit_code = $process->getExitCode() ?? -1;
                $output = preg_split('/\R/u', trim($process->getOutput().$process->getErrorOutput())) ?: [];
            } catch (RuntimeException $e) {
                $output = [$e->getMessage()];
            }
        });

        $has_output_file = is_file($out_file);
        if (! $has_output_file) {
            $output[] = 'PDF 변환 파일이 생성되지 않았습니다.';
        }

        if (! $has_output_file || $exit_code !== 0) {
            throw new ConversionFailedException('Failed to extract text from pdf', $exit_code, $cmd, $output);
        }

        $xml = self::strip_invalid_xml_chars(self::to_utf8((string) file_get_contents($out_file)));
        if (PdfFontSizeRestorer::is_needed($xml)) {
            $xml = $this->timed('글자 크기 복원', fn (): string => PdfFontSizeRestorer::restore($xml, $this->doubled_xml($pdftohtml, $pdf_file, $workspace)));
        }
        $this->page_count = substr_count($xml, '<page ');

        $pdffonts = $this->pdffonts === null ? null : Executable::resolve($this->pdffonts);
        if ($pdffonts !== null) {
            $unreadable = $this->timed('글자 정보 확인', function () use ($pdffonts, $pdf_file, $xml): bool {
                $process = new Process([$pdffonts, $pdf_file]);
                $process->setTimeout(null);
                try {
                    $process->run();
                } catch (RuntimeException) {
                    return false;
                }

                return self::is_unreadable_text($process->getOutput(), $xml);
            });
            if ($unreadable) {
                throw new UnreadablePdfTextException;
            }
        }

        try {
            $converter = new PdfXml2Html($this->boundary_judge, $this->renumber_footnotes);
            $hints = $this->inspect_pages($pdf_file, $xml, $workspace, $converter->pages_with_hidden_layers($xml));

            return $this->timed('HTML 조립', fn (): string => $converter->convert($xml, $hints));
        } catch (RuntimeException $e) {
            $output[] = $e->getMessage();

            throw new ConversionFailedException('Failed to parse pdf xml', $exit_code, $cmd, $output);
        }
    }

    /**
     * 기본 배율(1.5)의 두 배로 확대한 XML. 글자 크기를 되살리는 데만 쓰므로 실패하면 빈 값을 돌려주고 변환은 계속한다.
     */
    private function doubled_xml(string $pdftohtml, string $pdf_file, string $workspace): string
    {
        $out_file = $workspace.DIRECTORY_SEPARATOR.'doubled.xml';
        $process = new Process([$pdftohtml, '-xml', '-i', '-hidden', '-enc', 'UTF-8', '-zoom', '3', $pdf_file, $out_file]);
        $process->setTimeout(null);
        try {
            $succeeded = $process->run() === 0;
        } catch (RuntimeException) {
            return '';
        }

        return $succeeded && is_file($out_file)
            ? self::strip_invalid_xml_chars(self::to_utf8((string) file_get_contents($out_file)))
            : '';
    }

    /**
     * 글자 코드표(ToUnicode)가 없는 글꼴은 글꼴 안의 번호가 글자로 읽혀 화면과 다른 값이 나온다.
     * 코드표가 없어도 글자 이름으로 읽히는 글꼴이 많아, 읽힌 값에 한글·영문이 거의 없는 글꼴만 센다.
     *
     * @param  string  $fonts  pdffonts의 출력
     * @param  string  $xml  pdftohtml -xml의 출력
     */
    public static function is_unreadable_text(string $fonts, string $xml): bool
    {
        $unmapped = [];
        foreach (explode("\n", $fonts) as $line) {
            $columns = preg_split('/\s+/', trim($line)) ?: [];
            $count = count($columns);
            if ($count >= 8 && $columns[$count - 3] === 'no' && in_array($columns[$count - 6], ['Custom', 'Identity-H'], true)) {
                $unmapped[$columns[0]] = true;
            }
        }
        if ($unmapped === []) {
            return false;
        }

        preg_match_all('/<fontspec id="(\d+)"[^>]*family="([^"]*)"/', $xml, $specs);
        $families = array_combine($specs[1], $specs[2]);
        preg_match_all('/<text [^>]*font="(\d+)">(.*?)<\/text>/s', $xml, $texts, PREG_SET_ORDER);

        $total = 0;
        $counts = [];
        foreach ($texts as [, $font, $text]) {
            $source = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $text = preg_replace('/[\s\d]+/u', '', $source) ?? '';
            $length = mb_strlen($text);
            $total += $length;

            $family = $families[$font] ?? '';
            if (isset($unmapped[$family])) {
                $counts[$family] ??= [0, 0, []];
                $counts[$family][0] += $length;
                $counts[$family][1] += preg_match_all('/[가-힣a-z]/u', $text);
                preg_match_all('/[A-Z]+/', $source, $words);
                foreach ($words[0] as $word) {
                    $counts[$family][2][$word] = ($counts[$family][2][$word] ?? 0) + 1;
                }
            }
        }

        $unreadable = 0;
        foreach ($counts as [$length, $readable, $words]) {
            $capitals = implode('', array_map(str_repeat(...), array_keys($words), $words));
            $readable += self::is_english_capitals($capitals, implode('', array_keys($words)), $length) ? strlen($capitals) : 0;
            if ($readable < $length * self::READABLE_FONT_SHARE) {
                $unreadable += $length;
            }
        }

        return $unreadable >= self::UNREADABLE_MIN_CHARS && $unreadable >= $total * self::UNREADABLE_SHARE;
    }

    /**
     * 대문자만 모은 글이 제대로 읽힌 영어인지 본다.
     * 코드표가 없는 글꼴은 "the"가 "WKH"처럼 다른 대문자로 읽히기도 해서, 대문자라는 것만으로는 읽힌 글로 볼 수 없다.
     * 짧은 목록은 같은 낱말을 한 번씩만 세고, 글꼴 번호를 되돌렸을 때 영어의 특징이 뚜렷해지는지 비교한다.
     * 기호 사이에 대문자가 일부 섞인 깨진 글에는 이 예외를 적용하지 않는다.
     *
     * @param  string  $sample  같은 낱말을 한 번씩만 모은 글
     * @param  int  $font_length  이 글꼴로 쓴 글자 수(공백과 숫자 제외). 대문자가 절반을 넘는지 볼 때 쓴다
     */
    private static function is_english_capitals(string $capitals, string $sample, int $font_length): bool
    {
        $length = strlen($capitals);
        if ($length === 0) {
            return false;
        }

        if (preg_match_all('/[AEIOU]/', $capitals) >= $length * self::ENGLISH_VOWEL_SHARE
            && preg_match_all('/[ETAOINSRHL]/', $capitals) >= $length * self::ENGLISH_COMMON_SHARE) {
            return true;
        }

        if (strlen($sample) >= self::ENGLISH_MIN_SAMPLE || $length <= $font_length / 2) {
            return false;
        }

        // 소문자 a~w가 D~Z로 밀리는 글꼴에서는 A~C가 나올 수 없다.
        if (strpbrk($sample, 'ABC') !== false) {
            return true;
        }

        $restored = strtr($sample, 'DEFGHIJKLMNOPQRSTUVWXYZ', 'ABCDEFGHIJKLMNOPQRSTUVW');
        $vowels = preg_match_all('/[AEIOU]/', $restored);
        $looks_shifted = $vowels >= strlen($sample) * self::ENGLISH_VOWEL_SHARE
            && $vowels > preg_match_all('/[AEIOU]/', $sample)
            && preg_match_all('/[ETAOINSRHL]/', $restored) > preg_match_all('/[ETAOINSRHL]/', $sample);

        return ! $looks_shifted;
    }

    /**
     * pdftohtml은 옛 한글 글꼴의 이름을 CP949 바이트 그대로 XML에 적는다.
     * 인코딩이 섞인 XML은 문자 걸러내기에서 통째로 빈 값이 되므로 먼저 UTF-8로 맞춘다.
     */
    public static function to_utf8(string $xml): string
    {
        if (mb_check_encoding($xml, 'UTF-8')) {
            return $xml;
        }

        return implode("\n", array_map(static function (string $line): string {
            if (mb_check_encoding($line, 'UTF-8')) {
                return $line;
            }

            return str_contains($line, '<fontspec') && mb_check_encoding($line, 'CP949')
                ? mb_convert_encoding($line, 'UTF-8', 'CP949')
                : mb_scrub($line, 'UTF-8');
        }, explode("\n", $xml)));
    }

    /**
     * XML 1.0에서 쓸 수 없는 문자를 지운다. PDF 글자에 섞인 제어 문자 때문에 XML 해석이 실패하는 것을 막는다.
     * 글머리 기호에 쓰인 사용자 정의 영역 문자(U+F0000 이후)도 지운다. 화면에서 네모로 보이기만 하고 글자가 아니다. 이모지 같은 다른 보조 평면 문자는 남긴다.
     */
    public static function strip_invalid_xml_chars(string $content): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{EFFFF}]/u', '', $content);
    }

    private function make_workspace(): string
    {
        $base = $this->temp_dir ?? sys_get_temp_dir();
        $workspace = $base.DIRECTORY_SEPARATOR.'pdf2html-'.bin2hex(random_bytes(8));
        if (! mkdir($workspace, 0700, true) && ! is_dir($workspace)) {
            throw new RuntimeException("Failed to create workspace: {$workspace}");
        }

        return $workspace;
    }

    /**
     * 폴더를 안의 파일까지 지운다. 경로의 대괄호를 패턴으로 읽는 glob()은 쓰지 않고, 링크는 따라가지 않고 링크만 지운다.
     */
    private function remove_directory(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $file = $directory.DIRECTORY_SEPARATOR.$name;
            is_dir($file) && ! is_link($file) ? $this->remove_directory($file) : unlink($file);
        }
        rmdir($directory);
    }

    /**
     * 박스 테두리, 표의 칸 구조, 그림 영역, 실제로 보이는 글리프는 pdftohtml 결과에 없어서 페이지를 SVG로 바꿔 찾는다.
     * 부가 정보이므로 실패한 페이지는 이 정보 없이 변환한다.
     *
     * 그림 영역은 래스터 이미지와 도형으로 그린 그래프를 함께 찾는다.
     *
     * @param  array<int, int>  $glyph_pages  겹친 사본이 있어 글리프 위치가 필요한 페이지 순번
     */
    private function inspect_pages(string $pdf_file, string $xml, string $workspace, array $glyph_pages): PdfPageHints
    {
        $pdftocairo = $this->pdftocairo === null ? null : Executable::resolve($this->pdftocairo);
        if ($pdftocairo === null) {
            return new PdfPageHints;
        }

        $page_count = substr_count($xml, '<page ');

        $extractor = new PdfBoxExtractor;
        $table_extractor = new PdfTableExtractor;
        $figure_extractor = new PdfFigureExtractor;
        $vector_extractor = new PdfVectorFigureExtractor;
        $figure_regions = [];
        $visible_glyphs = [];
        $label_glyphs = [];
        $covered_glyphs = [];
        $decorations = [];
        $decoration_extractor = new PdfTextDecorationExtractor;
        $tables = [];
        $svg_file = static fn (int $page): string => $workspace.DIRECTORY_SEPARATOR.'page-'.$page.'.svg';
        $boxes = [];
        $footnote_rules = [];
        $pdftoppm = $this->pdftoppm === null ? null : Executable::resolve($this->pdftoppm);
        $invisible_finder = $pdftoppm === null ? null : new PdfInvisibleText($xml);
        $candidates = [];

        $workers = max(1, $this->workers);

        // SVG는 동시에 만들고 분석은 쪽 순서대로 한다. 디스크에는 동시에 만든 만큼만 남는다.
        foreach (array_chunk($page_count > 0 ? range(1, $page_count) : [], $workers) as $pages) {
            $commands = [];
            foreach ($pages as $page) {
                $commands[$page] = [$pdftocairo, '-svg', '-nocrop', '-f', (string) $page, '-l', (string) $page, $pdf_file, $svg_file($page)];
                if (is_file($svg_file($page))) {
                    unlink($svg_file($page));
                }
            }
            $exit_codes = $this->timed('SVG 생성', fn (): array => CommandPool::run($commands, $workers));

            foreach ($pages as $page) {
                $file = $svg_file($page);

                if ($exit_codes[$page] === 0 && is_file($file)) {
                    $svg = PdfSvgPage::unwrap((string) file_get_contents($file));
                    $has_hidden_layers = in_array($page - 1, $glyph_pages, true);
                    $tables[$page - 1] = $this->timed('표 찾기', fn (): array => $table_extractor->extract($svg));
                    $raster_regions = $this->timed('이미지 찾기', fn (): array => $figure_extractor->extract($svg));
                    $figure_regions[$page - 1] = $this->timed('그래프 찾기', fn (): array => $vector_extractor->combine($raster_regions, $vector_extractor->extract($svg)));
                    $boxes[$page - 1] = $this->timed('상자 찾기', fn (): array => $extractor->extract($svg, $has_hidden_layers));
                    $rule = $this->timed('각주 구분선 찾기', fn (): ?float => $extractor->footnote_rule($svg));
                    if ($rule !== null) {
                        $footnote_rules[$page - 1] = $rule;
                    }
                    $decoration = $this->timed('글자 서식 찾기', fn (): ?array => $decoration_extractor->extract($svg));
                    if ($decoration !== null) {
                        $decorations[$page - 1] = $decoration;
                    }
                    $covered = $this->timed('덮인 글자 찾기', fn (): ?array => $extractor->covered_glyphs($svg));
                    if ($covered !== null) {
                        $covered_glyphs[$page - 1] = $covered;
                    }

                    // 겹친 사본이 있는 문서는 모든 쪽에, 나머지는 그림이나 표가 있는 쪽에만 그려지지 않은 글자 제거를 적용한다.
                    // 글리프가 잡히지 않는 글꼴(목차 등)도 있어서 아무 쪽에나 적용하면 정상 글이 지워진다.
                    if ($has_hidden_layers) {
                        $visible_glyphs[$page - 1] = $this->timed('글자 위치 찾기', fn (): array => $extractor->glyph_positions($svg));
                        $label_glyphs[$page - 1] = $visible_glyphs[$page - 1];
                    } elseif ($figure_regions[$page - 1] !== [] || $tables[$page - 1] !== []) {
                        $label_glyphs[$page - 1] = $this->timed('글자 위치 찾기', fn (): array => $extractor->glyph_positions($svg));
                    }

                    if ($invisible_finder !== null) {
                        $glyphs = $label_glyphs[$page - 1] ?? $this->timed('글자 위치 찾기', fn (): array => $extractor->glyph_positions($svg));
                        $found = $this->timed('안 보이는 글 찾기', fn (): array => $invisible_finder->candidates($page - 1, $glyphs));
                        if ($found !== []) {
                            $candidates[$page - 1] = $found;
                        }
                    }
                }

                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        $figure_regions = (new PdfFigureLabels)->extend($xml, $figure_regions);

        $invisible_text = $invisible_finder === null ? [] : $this->timed('안 보이는 글 확인', fn (): array => $this->confirm_invisible_text($pdftoppm, $pdf_file, $workspace, $invisible_finder, $candidates));

        $figures = $this->timed('그림 만들기', fn (): array => (new PdfFigureImager($pdftoppm, $workspace, $this->image_size_limit, $this->total_image_size_limit, $this->logger, $workers))
            ->render($pdf_file, array_filter($figure_regions)));

        return new PdfPageHints(
            boxes: $boxes,
            visible_glyphs: $visible_glyphs,
            tables: $tables,
            figures: $figures,
            covered_glyphs: $covered_glyphs,
            label_glyphs: $label_glyphs,
            decorations: $decorations,
            footnote_rules: $footnote_rules,
            invisible_text: $invisible_text,
        );
    }

    /**
     * 후보가 있는 쪽만 그려, 그 자리가 비어 있는 글을 고른다.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $candidates  페이지 순번별 후보
     * @return array<int, array<string, true>>
     */
    private function confirm_invisible_text(string $pdftoppm, string $pdf_file, string $workspace, PdfInvisibleText $finder, array $candidates): array
    {
        $invisible = [];
        $prefix = static fn (int $index): string => $workspace.DIRECTORY_SEPARATOR.'blank-'.$index;

        foreach (array_chunk(array_keys($candidates), max(1, $this->workers)) as $indexes) {
            $commands = [];
            foreach ($indexes as $index) {
                $page = (string) ($index + 1);
                $commands[$index] = [$pdftoppm, '-gray', '-r', (string) PdfInvisibleText::DPI, '-f', $page, '-l', $page, '-singlefile', $pdf_file, $prefix($index)];
            }
            $exit_codes = CommandPool::run($commands, max(1, $this->workers));

            foreach ($indexes as $index) {
                $file = $prefix($index).'.pgm';
                if ($exit_codes[$index] === 0 && is_file($file)) {
                    $blank = $finder->confirm((string) file_get_contents($file), $candidates[$index]);
                    if ($blank !== []) {
                        $invisible[$index] = $blank;
                    }
                }
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }

        return $invisible;
    }
}
