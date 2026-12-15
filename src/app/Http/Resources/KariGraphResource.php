<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Only receives the projector's public DTO; never a DB model. */
class KariGraphResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string,mixed> $data */
        $data = $this->resource;

        return array_intersect_key($data, array_flip(['status', 'error_message', 'snapshot', 'center', 'nodes', 'edges', 'link', 'coverage', 'truncated']));
    }
}
