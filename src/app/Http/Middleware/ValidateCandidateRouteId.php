<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 候補 ID のルートパラメータを整数変換前に文字列のまま検証する。
 * PHP の int で表現できない巨大な数値や過長文字列を 404 にし、
 * コントローラの int 引数注入による 500 TypeError と誤変換を防ぐ。
 */
final class ValidateCandidateRouteId
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = $request->route('candidate');

        if (! is_string($raw) || ! ctype_digit($raw)) {
            abort(404);
        }

        $max = (string) PHP_INT_MAX;
        $rawLength = strlen($raw);
        $maxLength = strlen($max);

        if ($rawLength > $maxLength || ($rawLength === $maxLength && strcmp($raw, $max) > 0)) {
            abort(404);
        }

        return $next($request);
    }
}
