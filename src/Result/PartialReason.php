<?php

declare(strict_types=1);

namespace QaImpact\Result;

/**
 * Why a result is partial: something the analysis needed and could not read or finish.
 */
final readonly class PartialReason implements \JsonSerializable
{
    public const string PARSE_ERROR = 'parse_error';
    public const string VENDOR_SIDE_UNAVAILABLE = 'vendor_side_unavailable';
    public const string VENDOR_NOT_INDEXED = 'vendor_not_indexed';
    public const string VENDOR_PACKAGES_SKIPPED = 'vendor_packages_skipped';
    public const string TRUNCATED = 'truncated';
    public const string MODULE_CONFIG_UNREADABLE = 'module_config_unreadable';
    public const string UNOWNED_PATH = 'unowned_path';
    public const string UNTRACED_VIEW_FILE = 'untraced_view_file';
    /** A changed file the trace does not follow (configuration, migrations, translations); result schema 1.2 */
    public const string UNTRACED_FILE = 'untraced_file';

    public function __construct(
        public string $code,
        public string $message,
        public ?string $path = null,
        public ?string $rev = null,
        public ?int $line = null,
    ) {}

    public function sortKey(): string
    {
        return implode("\0", [$this->code, $this->path ?? '', str_pad((string) ($this->line ?? 0), 8, '0', \STR_PAD_LEFT), $this->message]);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'message' => $this->message, 'path' => $this->path, 'rev' => $this->rev, 'line' => $this->line];
    }
}
