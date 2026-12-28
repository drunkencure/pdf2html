<?php

/**
 * 테스트용 자료 파일의 절대 경로.
 */
function fixture_path(string $name): string
{
    return __DIR__.DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.$name;
}
