<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use PhpParser\Error as PhpParserError;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Domain-agnostic index of scalar entries declared in `config/*.php` return arrays.
 *
 * Never assumes specific business keys or directory conventions beyond PHP files
 * returning an associative array literal.
 */
final class ConfigValueCatalog
{
    /**
     * @var array<string, array{
     *     file: string,
     *     key: string,
     *     value: ?string,
     *     start_line: int,
     *     end_line: int,
     *     start_offset: int,
     *     end_offset: int,
     *     content_sha256: string,
     * }>
     */
    private array $byConfigKey = [];

    /**
     * @var array<string, list<array{
     *     file: string,
     *     key: string,
     *     value: ?string,
     *     start_line: int,
     *     end_line: int,
     *     start_offset: int,
     *     end_offset: int,
     *     content_sha256: string,
     * }>>
     */
    private array $byLeafKey = [];

    /**
     * @param  array<string, string>  $configSourcesByRelativePath
     */
    public static function fromSources(array $configSourcesByRelativePath, ?Parser $parser = null): self
    {
        $parser ??= (new ParserFactory)->createForNewestSupportedVersion();
        $catalog = new self;

        foreach ($configSourcesByRelativePath as $relativePath => $source) {
            $normalizedPath = str_replace('\\', '/', $relativePath);
            if (! str_ends_with(strtolower($normalizedPath), '.php')) {
                continue;
            }
            $catalog->indexFile($normalizedPath, $source, $parser);
        }

        return $catalog;
    }

    /**
     * Lookup by explicit Laravel-style dot key (e.g. `booking.cancel_deadline_days`).
     *
     * @return array{
     *     status: 'resolved_in_config'|'unresolved',
     *     reason: ?string,
     *     entry: ?array{
     *         file: string,
     *         key: string,
     *         value: ?string,
     *         start_line: int,
     *         end_line: int,
     *         start_offset: int,
     *         end_offset: int,
     *         content_sha256: string,
     *     },
     * }
     */
    public function lookupQualified(string $dotKey): array
    {
        if (isset($this->byConfigKey[$dotKey])) {
            return [
                'status' => 'resolved_in_config',
                'reason' => null,
                'entry' => $this->byConfigKey[$dotKey],
            ];
        }

        return [
            'status' => 'unresolved',
            'reason' => 'config_origin_not_found',
            'entry' => null,
        ];
    }

    /**
     * Lookup by unqualified array key (e.g. `$this->config['some_key']`).
     * Resolves only when exactly one config file defines the key unambiguously.
     *
     * @return array{
     *     status: 'resolved_in_config'|'unresolved',
     *     reason: ?string,
     *     entry: ?array{
     *         file: string,
     *         key: string,
     *         value: ?string,
     *         start_line: int,
     *         end_line: int,
     *         start_offset: int,
     *         end_offset: int,
     *         content_sha256: string,
     *     },
     * }
     */
    public function lookupByLeafKey(string $leafKey): array
    {
        $hits = $this->byLeafKey[$leafKey] ?? [];
        if (count($hits) === 1) {
            return [
                'status' => 'resolved_in_config',
                'reason' => null,
                'entry' => $hits[0],
            ];
        }

        if (count($hits) > 1) {
            return [
                'status' => 'unresolved',
                'reason' => 'ambiguous_config_key',
                'entry' => null,
            ];
        }

        return [
            'status' => 'unresolved',
            'reason' => 'config_origin_not_found',
            'entry' => null,
        ];
    }

    private function indexFile(string $relativePath, string $source, Parser $parser): void
    {
        try {
            $ast = $parser->parse($source);
        } catch (PhpParserError) {
            return;
        }

        if ($ast === null) {
            return;
        }

        $namespacePrefix = $this->namespacePrefix($relativePath);
        $sha256 = hash('sha256', $source);

        foreach ($ast as $stmt) {
            if (! $stmt instanceof Return_ || ! $stmt->expr instanceof Array_) {
                continue;
            }
            $this->indexArray($stmt->expr, $relativePath, $namespacePrefix, '', $sha256);
        }
    }

    private function indexArray(
        Array_ $arrayNode,
        string $relativePath,
        string $namespacePrefix,
        string $parentKey,
        string $sha256,
    ): void {
        foreach ($arrayNode->items as $item) {
            if (! $item->key instanceof String_) {
                continue;
            }

            $keySegment = $item->key->value;
            $fullKey = $parentKey === '' ? $keySegment : $parentKey.'.'.$keySegment;
            $valueExpr = $item->value;

            if ($valueExpr instanceof Array_) {
                $this->indexArray($valueExpr, $relativePath, $namespacePrefix, $fullKey, $sha256);

                continue;
            }

            $startOffset = $item->getStartFilePos();
            $endFilePos = $item->getEndFilePos();
            if ($startOffset < 0 || $endFilePos < $startOffset) {
                continue;
            }

            $entry = [
                'file' => $relativePath,
                'key' => $namespacePrefix !== '' ? $namespacePrefix.'.'.$fullKey : $fullKey,
                'value' => $this->scalarPreview($valueExpr),
                'start_line' => max(1, $item->getStartLine()),
                'end_line' => max(1, $item->getEndLine()),
                'start_offset' => $startOffset,
                'end_offset' => $endFilePos + 1,
                'content_sha256' => $sha256,
            ];

            if ($namespacePrefix !== '') {
                $this->byConfigKey[$entry['key']] = $entry;
            }
            $this->byLeafKey[$keySegment][] = $entry;
        }
    }

    private function namespacePrefix(string $relativePath): string
    {
        if (str_starts_with($relativePath, 'config/')) {
            $trimmed = substr($relativePath, strlen('config/'));
        } else {
            $trimmed = basename($relativePath);
        }

        if (str_ends_with(strtolower($trimmed), '.php')) {
            $trimmed = substr($trimmed, 0, -4);
        }

        return str_replace('/', '.', $trimmed);
    }

    private function scalarPreview(Expr $expr): ?string
    {
        if ($expr instanceof Int_) {
            return (string) $expr->value;
        }

        if ($expr instanceof Float_) {
            return (string) $expr->value;
        }

        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof UnaryMinus && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
            return '-'.$expr->expr->value;
        }

        if ($expr instanceof UnaryPlus && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
            return '+'.$expr->expr->value;
        }

        if ($expr instanceof ConstFetch && ($expr->name->isUnqualified() || $expr->name->isFullyQualified())) {
            $lower = strtolower($expr->name->toString());
            if ($lower === 'true' || $lower === 'false' || $lower === 'null') {
                return $lower;
            }
        }

        return null;
    }
}
