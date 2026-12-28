<?php

namespace Drunkencure\Pdf2Html\Exceptions;

use RuntimeException;

/**
 * 꼭 필요한 실행 파일(pdftohtml)을 찾지 못했을 때 던진다.
 */
class ExecutableNotFoundException extends RuntimeException {}
