<?php

use Drunkencure\Pdf2Html\CommandPool;

test('동시 개수와 상관없이 모든 명령을 실행하고 명령마다 종료 코드를 돌려준다', function (int $workers) {
    $commands = ['a' => ['true'], 'b' => ['false'], 'c' => ['sh', '-c', 'exit 3'], 'd' => ['true']];

    expect(CommandPool::run($commands, $workers))->toBe(['a' => 0, 'b' => 1, 'c' => 3, 'd' => 0]);
})->with([0, 1, 2, 8]);

test('정한 개수만큼 동시에 실행한다', function () {
    $commands = array_fill(0, 4, ['sleep', '0.3']);
    $started_at = microtime(true);

    CommandPool::run($commands, 4);

    expect(microtime(true) - $started_at)->toBeLessThan(0.9);
});

test('출력을 버릴 장치는 Windows에서 NUL이고 그 밖에는 /dev/null이다', function (string $os_family, string $device) {
    expect(CommandPool::null_device($os_family))->toBe($device);
})->with([
    'Windows' => ['Windows', 'NUL'],
    'Linux' => ['Linux', '/dev/null'],
    'macOS' => ['Darwin', '/dev/null'],
]);
