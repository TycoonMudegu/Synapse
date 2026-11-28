<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Core\HttpException;
use App\Repositories\PromoCodeRepository;
use App\Services\Security\Validator;

final class PromoCodeService
{
    public function redeem(int $userId, string $code): void
    {
        $code = $this->normaliseCode($code);
        (new PromoCodeRepository())->redeemLifetime($userId, hash('sha256', $code));
    }

    public function save(?int $id, array $input): int
    {
        $label = Validator::text($input['label'] ?? '', 'label', 150, true);
        $enabled = Validator::choice($input['enabled'] ?? '0', 'availability', ['0', '1']);
        $expiry = Validator::text($input['expires_at'] ?? '', 'expiry date', 16);
        if ($expiry !== '') {
            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d\TH:i',
                $expiry,
                new \DateTimeZone('Africa/Nairobi'),
            );
            if (
                !$date ||
                $date->format('Y-m-d\TH:i') !== $expiry ||
                (int) $date->format('Y') < 1000
            ) {
                throw new HttpException('Enter a valid expiry date and time.');
            }
            $expiry = $date->format('Y-m-d H:i:s');
        }
        $limit = Validator::text($input['max_redemptions'] ?? '', 'redemption limit', 10);
        if (
            $limit !== '' &&
            (!preg_match('/^[0-9]+$/D', $limit) || (int) $limit < 1 || (int) $limit > 4294967295)
        ) {
            throw new HttpException(
                'Redemption limit must be a whole number between 1 and 4294967295.',
            );
        }
        $codeHash =
            $id === null
                ? hash(
                    'sha256',
                    $this->normaliseCode(
                        Validator::text($input['code'] ?? '', 'promo code', 64, true),
                    ),
                )
                : null;
        try {
            return (new PromoCodeRepository())->save(
                $id,
                $codeHash,
                $label,
                $enabled === '1',
                $expiry !== '' ? $expiry : null,
                $limit !== '' ? (int) $limit : null,
            );
        } catch (\PDOException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new HttpException(
                    'That promo code already exists. Choose another code.',
                    409,
                );
            }
            throw $error;
        }
    }

    private function normaliseCode(string $code): string
    {
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Z0-9-]{4,64}$/D', $code)) {
            throw new HttpException('Enter a valid promo code.');
        }
        return $code;
    }
}
