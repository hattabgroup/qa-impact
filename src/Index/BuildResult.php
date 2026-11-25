<?php

declare(strict_types=1);

namespace QaImpact\Index;

final readonly class BuildResult implements \JsonSerializable
{
    public function __construct(
        public Snapshot $snapshot,
        /** True when an identical complete snapshot already existed and was returned as is. */
        public bool $reusedSnapshot,
        public int $files,
        /** Files that have an extractor (PHP). */
        public int $extracted,
        /** Fact sets extracted during this build. */
        public int $parsed,
        /** Fact sets reused from earlier builds (same content, path and extractor). */
        public int $reused,
        public int $parseErrorFiles,
        /** PHP files larger than index.max_file_kb, recorded but not parsed. */
        public int $skippedFiles,
        public int $symbols,
        public int $edges,
        public int $unresolved,
        public float $seconds,
        public float $peakMemoryMb,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'snapshot' => $this->snapshot->id,
            'commit' => $this->snapshot->commit,
            'reused_snapshot' => $this->reusedSnapshot,
            'vendor' => $this->snapshot->vendorState,
            'files' => $this->files,
            'extracted' => $this->extracted,
            'parsed' => $this->parsed,
            'reused' => $this->reused,
            'parse_error_files' => $this->parseErrorFiles,
            'skipped_files' => $this->skippedFiles,
            'symbols' => $this->symbols,
            'edges' => $this->edges,
            'unresolved' => $this->unresolved,
            'seconds' => $this->seconds,
            'peak_memory_mb' => $this->peakMemoryMb,
        ];
    }
}
