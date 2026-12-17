<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TopUpCallbackLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'provider',
        'ref_id',
        'provider_reference_id',
        'payload',
        'payload_fingerprint',
        'signature_valid',
        'source_ip',
        'processed',
        'outcome',
        'received_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'signature_valid' => 'boolean',
        'processed' => 'boolean',
        'received_at' => 'datetime',
    ];
}
