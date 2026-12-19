<?php

namespace App\Enums;

enum ProductType: string
{
    case CURRENCY = 'currency';
    case MEMBERSHIP = 'membership';
    case WALLET_BALANCE = 'wallet_balance';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::CURRENCY => 'In-Game Currency',
            self::MEMBERSHIP => 'Membership & Pass',
            self::WALLET_BALANCE => 'Wallet Balance',
        };
    }
}
