<?php

declare(strict_types=1);

namespace QaImpact\Ci;

/**
 * One merge request, merged branch or set of direct pushes inside a deployed range, with the files
 * it changed.
 */
final readonly class Delivery
{
    public const string DIRECT_PUSH = 'direct-push';

    /**
     * @param list<string> $commits first-parent commits, oldest first
     * @param list<string> $files   paths the commits changed (both paths of a rename), sorted
     */
    public function __construct(
        /** `mr:<project>!<iid>` (GitLab), `mr:#<number>` (GitHub), `branch:<name>` or `direct-push` */
        public string $id,
        /** `<project>!<iid>` from "See merge request …", `#<number>` from a GitHub pull request, or null */
        public ?string $mergeRequest,
        /** the merged branch from "Merge branch '…'" or "Merge pull request #N from owner/…", or null */
        public ?string $branch,
        public string $title,
        public array $commits,
        public array $files,
    ) {}
}
