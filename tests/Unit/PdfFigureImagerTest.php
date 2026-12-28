<?php

use Drunkencure\Pdf2Html\Executable;
use Drunkencure\Pdf2Html\PdfFigureImager;
use Psr\Log\AbstractLogger;

function imager_executable(): ?string
{
    return Executable::resolve('pdftoppm');
}

function imager_workspace(): string
{
    $workspace = sys_get_temp_dir().DIRECTORY_SEPARATOR.'figure-imager-'.uniqid();
    mkdir($workspace);

    return $workspace;
}

/** @return array<int, array<int, array{box: array<int, float>, width: float, height: float}>> */
function imager_figures(): array
{
    return [0 => [['box' => [0.1, 0.1, 0.9, 0.4], 'width' => 595.0, 'height' => 842.0]]];
}

test('페이지의 영역을 잘라 JPEG 이미지 주소로 만든다', function () {
    $result = (new PdfFigureImager(imager_executable(), imager_workspace()))->render(fixture_path('example.pdf'), imager_figures());

    expect($result[0])->toHaveCount(1)
        ->and($result[0][0]['box'])->toBe([0.1, 0.1, 0.9, 0.4])
        ->and($result[0][0]['src'])->toStartWith('data:image/jpeg;base64,/9j/');
})->skip(fn () => imager_executable() === null, 'pdftoppm 실행 파일이 필요합니다.');

test('문서 전체 용량 상한을 넘으면 해상도를 낮추고, 그래도 넘으면 가장 큰 그림부터 뺀다', function () {
    $logger = new class extends AbstractLogger
    {
        /** @var array<int, string> */
        public array $messages = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->messages[] = "{$level}: {$message}";
        }
    };

    $result = (new PdfFigureImager(imager_executable(), imager_workspace(), document_limit: 200, logger: $logger))->render(fixture_path('example.pdf'), imager_figures());

    expect($result)->toBe([])
        ->and($logger->messages)->not->toBeEmpty()
        ->and($logger->messages[0])->toStartWith('warning: ');
})->skip(fn () => imager_executable() === null, 'pdftoppm 실행 파일이 필요합니다.');

test('이미지 하나가 상한을 넘으면 해상도를 낮춰 상한 안에 넣는다', function () {
    $normal = (new PdfFigureImager(imager_executable(), imager_workspace()))->render(fixture_path('example.pdf'), imager_figures());
    $limited = (new PdfFigureImager(imager_executable(), imager_workspace(), image_limit: 3000))->render(fixture_path('example.pdf'), imager_figures());

    expect(strlen($limited[0][0]['src']))->toBeLessThan(strlen($normal[0][0]['src']));
})->skip(fn () => imager_executable() === null, 'pdftoppm 실행 파일이 필요합니다.');

test('상한을 주지 않으면 해상도를 낮추거나 그림을 빼지 않는다', function () {
    $unlimited = (new PdfFigureImager(imager_executable(), imager_workspace()))->render(fixture_path('example.pdf'), imager_figures());
    $roomy = (new PdfFigureImager(imager_executable(), imager_workspace(), PHP_INT_MAX, PHP_INT_MAX))->render(fixture_path('example.pdf'), imager_figures());

    expect($unlimited)->toBe($roomy)->and($unlimited[0])->toHaveCount(1);
})->skip(fn () => imager_executable() === null, 'pdftoppm 실행 파일이 필요합니다.');

test('실행 파일이 없으면 그림을 만들지 않는다', function () {
    expect((new PdfFigureImager(null, imager_workspace()))->render(fixture_path('example.pdf'), imager_figures()))->toBe([]);
});
