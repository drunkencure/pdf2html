<?php

namespace Drunkencure\Pdf2Html\Exceptions;

use RuntimeException;

/**
 * 글꼴에 글자 정보(ToUnicode 코드표)가 없어, 화면에는 보여도 글자를 읽을 수 없는 PDF일 때 던진다.
 * 읽으면 알아볼 수 없는 문자열이 되므로 변환하지 않는다.
 */
class UnreadablePdfTextException extends RuntimeException
{
    public function __construct(string $message = 'The PDF fonts have no character information, so the text cannot be read.')
    {
        parent::__construct($message);
    }
}
