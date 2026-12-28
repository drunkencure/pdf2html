<?php

namespace Drunkencure\Pdf2Html\Exceptions;

use RuntimeException;
use Throwable;

/**
 * 파일 저장, 외부 명령 실행, XML 해석이 실패해 변환하지 못했을 때 던진다. 실행한 명령과 출력을 함께 담는다. 명령을 실행하기 전이면 명령은 빈 값이다.
 */
class ConversionFailedException extends RuntimeException
{
    public readonly string $output;

    /**
     * @param  array<int, string>|string  $output
     */
    public function __construct(string $message, int $code, public readonly string $command, array|string $output, ?Throwable $previous = null)
    {
        $this->output = is_array($output) ? implode("\n", $output) : $output;
        parent::__construct($message.($command === '' ? '' : "\nCommand: {$command}")."\nOutput:\n{$this->output}", $code, $previous);
    }
}
