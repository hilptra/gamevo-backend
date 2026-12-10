<?php

namespace App\Services\Midtrans;

use Midtrans\Config;
use Midtrans\Snap;

class MidtransSnapClient
{
    public function getSnapToken(array $params): string
    {
        Config::$serverKey = (string) config('services.midtrans.server_key');
        Config::$isProduction = (bool) config('services.midtrans.is_production', false);
        Config::$isSanitized = true;
        Config::$is3ds = true;

        return Snap::getSnapToken($params);
    }
}
