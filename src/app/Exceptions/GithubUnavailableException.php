<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * GitHub に問い合わせられなかった（障害・回数の上限・つながらない・返事の形が違う）。
 * 呼ぶ側は、何も変えずに 503 で返す（Issue #90）。
 */
class GithubUnavailableException extends RuntimeException {}
