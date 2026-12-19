<?php

namespace App\Services\TopUp;

interface ProvidesTopUpIdentity
{
    public function providerName(): string;
}
