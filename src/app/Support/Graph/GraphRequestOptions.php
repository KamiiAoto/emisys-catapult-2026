<?php

declare(strict_types=1);

namespace App\Support\Graph;

/** Raw query parser: avoid PHP's silent duplicate-key / bracket / dot normalization. */
final class GraphRequestOptions
{
    /** @return array{location_id:int, options:array<string,mixed>} */
    public static function parse(string $raw): array
    {
        if (strlen($raw) > 2048) {
            throw new GraphInputException('query', 'クエリが長すぎます。');
        }
        $values = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $part) {
            if (! str_contains($part, '=') || preg_match('/%(?![0-9a-fA-F]{2})/', $part)) {
                throw new GraphInputException('query', 'クエリの形式が正しくありません。');
            }
            [$key, $value] = array_map('urldecode', explode('=', $part, 2));
            if (! in_array($key, ['location_id', 'direction', 'edge_types', 'depth', 'max_nodes', 'max_edges'], true) || array_key_exists($key, $values)) {
                throw new GraphInputException('query', '未知または重複する項目があります。');
            }
            $values[$key] = $value;
        }
        if (! isset($values['location_id'])) {
            throw new GraphInputException('location_id', '場所を指定してください。');
        }
        foreach (['location_id' => [1, 9007199254740991], 'depth' => [0, 3], 'max_nodes' => [1, 50], 'max_edges' => [1, 100]] as $key => [$min, $max]) {
            if (! isset($values[$key])) {
                continue;
            }
            $v = $values[$key];
            if (! preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/D', $v) || (int) $v < $min || (int) $v > $max) {
                throw new GraphInputException($key, '整数の範囲が正しくありません。');
            }
            $values[$key] = (int) $v;
        }
        if (isset($values['direction']) && ! in_array($values['direction'], ['incoming', 'outgoing', 'both'], true)) {
            throw new GraphInputException('direction', '探索方向が正しくありません。');
        }
        if (isset($values['edge_types'])) {
            $types = explode(',', $values['edge_types']);
            if (count(array_unique($types)) !== count($types) || array_diff($types, ['CONTAINS', 'CALLS'])) {
                throw new GraphInputException('edge_types', '辺の型が正しくありません。');
            }
            $values['edge_types'] = $types;
        }
        $location = $values['location_id'];
        unset($values['location_id']);

        return ['location_id' => $location, 'options' => PartialGraphProjector::options($values)];
    }
}
