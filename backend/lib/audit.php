<?php
declare(strict_types=1);

/**
 * Append-only audit trail. Audit rows deliberately have no foreign keys so
 * they survive deletions. Every mutating action calls this inside its
 * transaction.
 */
function aa_audit(string $action, array $opts = [], ?array $actor = null): void
{
    $user = $actor ?? (function () {
        try {
            return aa_user();
        } catch (Throwable $e) {
            return null;
        }
    })();
    $actorId = $opts['actorId'] ?? ($user['id'] ?? null);
    $changes = $opts['changes'] ?? null;
    aa_exec(
        'INSERT INTO audit_log (at, actor_id, action, community_id, entity, target_id, detail, changes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [
            aa_now(),
            $actorId === null ? null : (int) $actorId,
            $action,
            isset($opts['communityId']) && $opts['communityId'] !== null ? (int) $opts['communityId'] : null,
            $opts['entity'] ?? null,
            isset($opts['targetId']) && $opts['targetId'] !== null ? (int) $opts['targetId'] : null,
            mb_substr((string) ($opts['detail'] ?? ''), 0, 500),
            $changes === null ? null : json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]
    );
}
