<?php

declare(strict_types=1);

namespace App\Ai;

interface QuestionDraftTransport
{
    /**
     * @param  array{description: string, snippet: string}  $input
     *
     * @throws \RuntimeException Transport failure; do not include secrets in errors.
     */
    public function request(array $input): string;
}
