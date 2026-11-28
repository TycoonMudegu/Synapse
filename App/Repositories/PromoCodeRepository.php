<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\HttpException;

final class PromoCodeRepository extends Repository
{
    public function forAdmin(): array
    {
        return $this->rows(
            "SELECT p.id, p.label, p.enabled, p.expires_at, p.max_redemptions, p.created_at,
                (SELECT COUNT(*) FROM promo_redemptions r WHERE r.promo_code_id = p.id) AS redemption_count,
                CASE WHEN p.enabled = 0 THEN 'Disabled'
                    WHEN p.expires_at <= NOW() THEN 'Expired'
                    WHEN p.max_redemptions IS NOT NULL AND
                        (SELECT COUNT(*) FROM promo_redemptions r WHERE r.promo_code_id = p.id) >= p.max_redemptions
                        THEN 'Fully redeemed'
                    ELSE 'Active' END AS status
             FROM promo_codes p ORDER BY p.created_at DESC, p.id DESC",
        );
    }

    public function get(int $id): array
    {
        return $this->one(
            'SELECT id, label, enabled, expires_at, max_redemptions FROM promo_codes WHERE id = ?',
            [$id],
        ) ?? throw new HttpException('This promo code could not be found.', 404);
    }

    public function save(
        ?int $id,
        ?string $codeHash,
        string $label,
        bool $enabled,
        ?string $expiresAt,
        ?int $maxRedemptions,
    ): int {
        if ($id === null) {
            $this->query(
                'INSERT INTO promo_codes (code_hash, label, enabled, expires_at, max_redemptions) VALUES (?, ?, ?, ?, ?)',
                [$codeHash, $label, (int) $enabled, $expiresAt, $maxRedemptions],
            );
            return (int) $this->db->lastInsertId();
        }
        Database::transaction(function () use (
            $id,
            $label,
            $enabled,
            $expiresAt,
            $maxRedemptions,
        ): void {
            if (!$this->one('SELECT id FROM promo_codes WHERE id = ? FOR UPDATE', [$id])) {
                throw new HttpException('This promo code could not be found.', 404);
            }
            $this->query(
                'UPDATE promo_codes SET label = ?, enabled = ?, expires_at = ?, max_redemptions = ? WHERE id = ?',
                [$label, (int) $enabled, $expiresAt, $maxRedemptions, $id],
            );
        });
        return $id;
    }

    public function setEnabled(int $id, bool $enabled): void
    {
        $this->query('UPDATE promo_codes SET enabled = ? WHERE id = ?', [(int) $enabled, $id]);
        $this->get($id);
    }

    public function redeemLifetime(int $userId, string $codeHash): void
    {
        Database::transaction(function () use ($userId, $codeHash): void {
            // Use the same user lock as M-Pesa settlement to preserve lifetime access.
            $this->lockUser($userId);
            $promo = $this->one(
                'SELECT * FROM promo_codes WHERE code_hash = ? AND enabled = 1 AND (expires_at IS NULL OR expires_at > NOW()) FOR UPDATE',
                [$codeHash],
            );
            if (!$promo) {
                throw new HttpException('This promo code is invalid or is no longer available.');
            }
            $existing = $this->one(
                'SELECT user_id FROM promo_redemptions WHERE promo_code_id = ? AND user_id = ?',
                [$promo['id'], $userId],
            );
            if (!$existing && $promo['max_redemptions'] !== null) {
                $count = (int) $this->query(
                    'SELECT COUNT(*) FROM promo_redemptions WHERE promo_code_id = ?',
                    [$promo['id']],
                )->fetchColumn();
                if ($count >= (int) $promo['max_redemptions']) {
                    throw new HttpException(
                        'This promo code is invalid or is no longer available.',
                    );
                }
            }
            $this->query(
                "INSERT INTO memberships (user_id, plan, expires_at) VALUES (?, 'lifetime', NULL) ON DUPLICATE KEY UPDATE plan = 'lifetime', expires_at = NULL",
                [$userId],
            );
            if ($existing) {
                return;
            }
            $this->query('INSERT INTO promo_redemptions (promo_code_id, user_id) VALUES (?, ?)', [
                $promo['id'],
                $userId,
            ]);
            (new ActivityRepository())->log(
                $userId,
                'billing.promo_redeemed',
                'Lifetime Synapse Plus activated with a promo code. No payment required.',
            );
        });
    }
}
