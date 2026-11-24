<?php

declare(strict_types=1);

namespace QaImpact\Php\Internal;

use PhpParser\Node;
use PhpParser\Token;

/**
 * Hashes the significant tokens of a node (whitespace and comments ignored), optionally
 * excluding the token spans of child nodes. Two spans with equal hashes differ at most in
 * formatting and comments.
 *
 * @internal
 */
final class TokenHasher
{
    /**
     * @param array<int, Token> $tokens
     */
    public function __construct(private readonly array $tokens) {}

    /**
     * @param list<Node> $excluded children whose tokens are left out (e.g. class members)
     */
    public function hashNode(Node $node, array $excluded = []): string
    {
        return $this->hashSpan($node->getStartTokenPos(), $node->getEndTokenPos(), $excluded);
    }

    /**
     * @param list<Node> $excluded
     */
    public function hashSpan(int $start, int $end, array $excluded = []): string
    {
        $spans = [];
        foreach ($excluded as $child) {
            $spans[] = [$child->getStartTokenPos(), $child->getEndTokenPos()];
        }
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $context = hash_init('sha1');
        $span = 0;
        $spanCount = \count($spans);
        for ($i = max(0, $start); $i <= $end && isset($this->tokens[$i]); ++$i) {
            while ($span < $spanCount && $spans[$span][1] < $i) {
                ++$span;
            }
            if ($span < $spanCount && $i >= $spans[$span][0]) {
                $i = $spans[$span][1];
                continue;
            }
            $token = $this->tokens[$i];
            if (\T_WHITESPACE === $token->id || \T_COMMENT === $token->id || \T_DOC_COMMENT === $token->id) {
                continue;
            }
            // T_OPEN_TAG carries trailing whitespace ("<?php\n"); separate tokens so "a b" ≠ "ab".
            hash_update($context, trim($token->text) . "\n");
        }

        return hash_final($context);
    }
}
