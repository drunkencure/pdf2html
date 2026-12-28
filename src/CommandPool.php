<?php

namespace Drunkencure\Pdf2Html;

/**
 * 서로 간섭하지 않는 외부 명령을 정해진 개수만큼 동시에 실행한다. 출력은 버리므로 결과는 명령이 만든 파일로 받는다.
 */
class CommandPool
{
    /** 끝난 명령이 있는지 다시 확인하기까지 쉬는 시간(마이크로초) */
    private const POLL_MICROSECONDS = 2000;

    /**
     * @param  array<int|string, array<int, string>>  $commands  실행 파일과 인자
     * @return array<int|string, int> 명령마다의 종료 코드. 시작하지 못하면 -1
     */
    public static function run(array $commands, int $workers): array
    {
        $exit_codes = array_fill_keys(array_keys($commands), -1);
        $running = [];
        $device = self::null_device();
        $null = [['file', $device, 'r'], ['file', $device, 'w'], ['file', $device, 'w']];

        while ($commands !== [] || $running !== []) {
            while ($commands !== [] && count($running) < max(1, $workers)) {
                $key = array_key_first($commands);
                $process = proc_open($commands[$key], $null, $pipes);
                unset($commands[$key]);
                if (is_resource($process)) {
                    $running[$key] = $process;
                }
            }

            usleep(self::POLL_MICROSECONDS);
            foreach ($running as $key => $process) {
                $status = proc_get_status($process);
                if (! $status['running']) {
                    $exit_codes[$key] = $status['exitcode'];
                    proc_close($process);
                    unset($running[$key]);
                }
            }
        }

        return $exit_codes;
    }

    /** 출력을 버릴 장치 파일. Windows는 NUL, 그 밖에는 /dev/null이다 */
    public static function null_device(?string $os_family = null): string
    {
        return ($os_family ?? PHP_OS_FAMILY) === 'Windows' ? 'NUL' : '/dev/null';
    }
}
