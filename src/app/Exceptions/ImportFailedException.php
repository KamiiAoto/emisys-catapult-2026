<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 取込みが失敗した。メッセージは画面にそのまま出す文（imports.error_message。docs/api.md 5-7）
 */
class ImportFailedException extends RuntimeException {}
