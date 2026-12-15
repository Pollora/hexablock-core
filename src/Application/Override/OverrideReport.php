<?php

declare(strict_types=1);

namespace Pollora\HexaBlock\Core\Application\Override;

use Pollora\HexaBlock\Core\Domain\Override\ResolvedFile;

/**
 * Which file won each layer of each block, and where it comes from: a debugging aid, built by
 * {@see OverrideResolver::report()}.
 */
final readonly class OverrideReport
{
    /**
     * @param  list<OverrideReportEntry>  $entries
     */
    public function __construct(public array $entries) {}

    /**
     * @return list<array{block: string, layer: string, file: string|null, source: string|null, shadowed: list<string>}>
     */
    public function toArray(): array
    {
        return array_map(static fn (OverrideReportEntry $entry): array => [
            'block' => $entry->block,
            'layer' => $entry->layer->value,
            'file' => $entry->winner?->path,
            'source' => $entry->winner?->source->value,
            'shadowed' => array_map(static fn (ResolvedFile $file): string => $file->path, $entry->shadowed),
        ], $this->entries);
    }

    /**
     * One line per layer: `hexablock/card  view  child-theme  /path/render.php  (hides 1)`.
     */
    public function toText(): string
    {
        $rows = array_map(static fn (array $row): array => [
            $row['block'],
            $row['layer'],
            $row['source'] ?? '-',
            ($row['file'] ?? '(none)').($row['shadowed'] === [] ? '' : sprintf('  (hides %d)', count($row['shadowed']))),
        ], $this->toArray());

        $widths = [0, 0, 0];

        foreach ($rows as $row) {
            foreach ($widths as $column => $width) {
                $widths[$column] = max($width, strlen($row[$column]));
            }
        }

        $lines = array_map(
            static fn (array $row): string => sprintf('%s  %s  %s  %s', str_pad($row[0], $widths[0]), str_pad($row[1], $widths[1]), str_pad($row[2], $widths[2]), $row[3]),
            $rows,
        );

        return implode("\n", $lines);
    }
}
