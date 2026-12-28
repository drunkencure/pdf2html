<?php

namespace Drunkencure\Pdf2Html;

/**
 * 실행 파일 이름이나 경로를 실제로 실행할 수 있는 경로로 바꾼다.
 */
final class Executable
{
    /** Windows에서 확장자 없이 이름만 주었을 때 붙여 보는 확장자. 셸 없이 바로 실행할 수 있는 것만 쓴다 */
    private const WINDOWS_EXTENSIONS = ['.exe', '.com'];

    /**
     * 경로가 주어지면 실행 가능한지 보고, 이름만 주어지면 PATH에서 찾는다. 찾지 못하면 null이다.
     * Windows에서는 `/`와 `\`를 모두 경로 구분자로 보고, 확장자가 없으면 `.exe`를 붙여 찾는다.
     */
    public static function resolve(string $command): ?string
    {
        if (trim($command) === '') {
            return null;
        }

        $windows = PHP_OS_FAMILY === 'Windows';
        $candidates = self::candidates($command, $windows);

        if (preg_match($windows ? '#[\\\\/]#' : '#/#', $command) === 1) {
            foreach ($candidates as $candidate) {
                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }

            return null;
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $directory = $windows ? trim($directory, '"') : $directory;
            if ($directory === '') {
                continue;
            }

            foreach ($candidates as $candidate) {
                $path = $directory.DIRECTORY_SEPARATOR.$candidate;
                if (is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * 찾아 볼 파일 이름들. Windows에서 확장자가 없으면 이름 뒤에 확장자를 붙인 것도 포함한다.
     *
     * @return array<int, string>
     */
    public static function candidates(string $command, bool $windows): array
    {
        if (! $windows) {
            return [$command];
        }

        $lower = strtolower($command);
        foreach (self::WINDOWS_EXTENSIONS as $extension) {
            if (str_ends_with($lower, $extension)) {
                return [$command];
            }
        }

        return [$command, ...array_map(static fn (string $extension): string => $command.$extension, self::WINDOWS_EXTENSIONS)];
    }
}
