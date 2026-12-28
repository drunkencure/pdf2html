<?php

namespace Drunkencure\Pdf2Html;

use Psr\Log\LoggerInterface;

/**
 * PDF 페이지에서 그림 영역을 잘라 JPEG 이미지 주소(data URI)로 만든다.
 * PDF에는 원본 이미지 파일이 따로 없고 그래프는 도형이므로, 화면에 보이는 모습 그대로 잘라 쓴다.
 * 저장할 곳의 한도에 맞춰 용량 상한을 줄 수 있다. 상한을 넘으면 해상도를 낮추고, 그래도 넘으면 큰 그림부터 뺀다.
 */
class PdfFigureImager
{
    private const DEFAULT_DPI = 150;

    private const MIN_DPI = 72;

    /** 화면 폭(약 700px)의 두 배까지만 만든다 */
    private const MAX_WIDTH_PX = 1400;

    private const JPEG_QUALITY = 85;

    /** 해상도를 한 번에 낮추는 비율 */
    private const DPI_STEP = 0.7;

    /**
     * @param  int|null  $image_limit  이미지 하나의 상한(data URI 글자 수). null이면 제한하지 않는다
     * @param  int|null  $document_limit  문서 전체 그림의 상한(data URI 글자 수 합계). null이면 제한하지 않는다
     * @param  int  $workers  그림을 동시에 만들 pdftoppm 프로세스 수. 1이면 하나씩 만든다
     */
    public function __construct(
        private ?string $pdftoppm,
        private string $workspace,
        private ?int $image_limit = null,
        private ?int $document_limit = null,
        private ?LoggerInterface $logger = null,
        private int $workers = 1,
    ) {}

    /**
     * @param  array<int, array<int, array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}>>  $figures  쪽 순번별 그림 영역
     * @return array<int, array<int, array{box: array<int, float>, src: string, vector: bool}>>
     */
    public function render(string $pdf_file, array $figures): array
    {
        if ($this->pdftoppm === null || ! is_executable($this->pdftoppm)) {
            return [];
        }

        $jobs = [];
        foreach ($figures as $page => $page_figures) {
            foreach ($page_figures as $index => $figure) {
                $jobs["{$page}:{$index}"] = ['page' => $page, 'figure' => $figure, 'dpi' => $this->initial_dpi($figure), 'data' => null];
            }
        }

        foreach ($this->render_all($pdf_file, $jobs) as $key => $job) {
            $jobs[$key] = $this->shrink_within_limit($pdf_file, $job, $this->image_limit);
        }

        $jobs = array_filter($jobs, static fn (array $job): bool => $job['data'] !== null);

        $jobs = $this->fit_document($pdf_file, $jobs);

        $result = [];
        foreach ($jobs as $job) {
            $result[$job['page']][] = ['box' => $job['figure']['box'], 'src' => $this->data_uri($job['data']), 'vector' => $job['figure']['vector'] ?? false];
        }

        return $result;
    }

    /**
     * 문서 전체가 상한을 넘으면 모든 그림의 해상도를 함께 낮추고, 최저 해상도에서도 넘으면 가장 큰 그림부터 뺀다.
     *
     * @param  array<string, array<string, mixed>>  $jobs
     * @return array<string, array<string, mixed>>
     */
    private function fit_document(string $pdf_file, array $jobs): array
    {
        $size = fn (array $all): int => array_sum(array_map(fn (array $job): int => strlen($this->data_uri($job['data'])), $all));

        while ($jobs !== [] && $this->document_limit !== null && $size($jobs) > $this->document_limit) {
            $lowered = false;
            foreach ($jobs as $key => $job) {
                $next_dpi = (int) floor($job['dpi'] * self::DPI_STEP);
                if ($next_dpi >= self::MIN_DPI) {
                    $jobs[$key] = $this->render_at($pdf_file, [...$job, 'dpi' => $next_dpi]);
                    $lowered = true;
                }
            }

            if (! $lowered) {
                uasort($jobs, static fn (array $a, array $b): int => strlen($b['data']) <=> strlen($a['data']));
                $dropped = array_key_first($jobs);
                $this->logger?->warning('PDF 그림이 문서 용량 상한을 넘어 일부를 넣지 않았습니다.', [
                    'page' => $jobs[$dropped]['page'] + 1,
                    'size' => strlen($jobs[$dropped]['data']),
                    'document_limit' => $this->document_limit,
                ]);
                unset($jobs[$dropped]);
            }

            $jobs = array_filter($jobs, static fn (array $job): bool => $job['data'] !== null);
        }

        return $jobs;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function shrink_within_limit(string $pdf_file, array $job, ?int $limit): array
    {
        while ($job['data'] !== null && $limit !== null && strlen($this->data_uri($job['data'])) > $limit && floor($job['dpi'] * self::DPI_STEP) >= self::MIN_DPI) {
            $job = $this->render_at($pdf_file, [...$job, 'dpi' => (int) floor($job['dpi'] * self::DPI_STEP)]);
        }

        return $job;
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function render_at(string $pdf_file, array $job): array
    {
        return $this->render_all($pdf_file, [$job])[0];
    }

    /**
     * 그림마다 파일 이름을 달리해 여러 개를 동시에 만든다.
     *
     * @param  array<int|string, array<string, mixed>>  $jobs
     * @return array<int|string, array<string, mixed>>
     */
    private function render_all(string $pdf_file, array $jobs): array
    {
        $commands = [];
        $files = [];
        $number = 0;
        foreach ($jobs as $key => $job) {
            $figure = $job['figure'];
            $scale = $job['dpi'] / 72;
            [$left, $top, $right, $bottom] = $figure['box'];

            $x = max(0, (int) floor($left * $figure['width'] * $scale) - 1);
            $y = max(0, (int) floor($top * $figure['height'] * $scale) - 1);
            $width = (int) ceil(($right - $left) * $figure['width'] * $scale) + 2;
            $height = (int) ceil(($bottom - $top) * $figure['height'] * $scale) + 2;

            $prefix = $this->workspace.DIRECTORY_SEPARATOR.'figure-'.$number++;
            $files[$key] = $prefix.'.jpg';
            if (is_file($files[$key])) {
                unlink($files[$key]);
            }

            $commands[$key] = [$this->pdftoppm,
                '-r', (string) $job['dpi'],
                '-f', (string) ($job['page'] + 1),
                '-l', (string) ($job['page'] + 1),
                '-x', (string) $x,
                '-y', (string) $y,
                '-W', (string) $width,
                '-H', (string) $height,
                '-jpeg', '-jpegopt', 'quality='.self::JPEG_QUALITY,
                '-singlefile', $pdf_file, $prefix,
            ];
        }

        $exit_codes = CommandPool::run($commands, $this->workers);

        foreach ($jobs as $key => $job) {
            $file = $files[$key];
            $jobs[$key]['data'] = $exit_codes[$key] === 0 && is_file($file) ? (string) file_get_contents($file) : null;
            if (is_file($file)) {
                unlink($file);
            }
        }

        return $jobs;
    }

    /**
     * @param  array{box: array{0: float, 1: float, 2: float, 3: float}, width: float, height: float}  $figure
     */
    private function initial_dpi(array $figure): int
    {
        $width_pt = ($figure['box'][2] - $figure['box'][0]) * $figure['width'];

        return (int) max(self::MIN_DPI, min(self::DEFAULT_DPI, floor(self::MAX_WIDTH_PX * 72 / max(1, $width_pt))));
    }

    private function data_uri(string $jpeg): string
    {
        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
