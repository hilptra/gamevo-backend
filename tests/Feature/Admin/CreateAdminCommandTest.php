<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

function forceAppEnv(string $env): void
{
    app()->detectEnvironment(static fn (): string => $env);
}

it('menolak menjalankan app:create-admin pada environment non-local', function () {
    forceAppEnv('production');

    $this->artisan('app:create-admin')
        ->expectsOutput('Perintah ini hanya diizinkan pada environment local.')
        ->assertExitCode(1);

    expect(User::count())->toBe(0);
});

it('berhasil membuat akun admin dengan password ter-hash dan tanpa menampilkan password', function () {
    forceAppEnv('local');

    $plainPassword = 'AdminSecret123!';

    $this->artisan('app:create-admin')
        ->expectsQuestion('Nama admin', 'Super Admin')
        ->expectsQuestion('Email admin', '  Admin@Example.com  ')
        ->expectsQuestion('Password admin', $plainPassword)
        ->expectsQuestion('Konfirmasi password admin', $plainPassword)
        ->doesntExpectOutputToContain($plainPassword)
        ->expectsOutputToContain('Akun admin berhasil dibuat untuk admin@example.com')
        ->assertExitCode(0);

    $admin = User::where('email', 'admin@example.com')->first();

    expect($admin)->not->toBeNull();
    expect($admin->role)->toBe('admin');
    expect($admin->password)->not->toBe($plainPassword);
    expect(Hash::check($plainPassword, $admin->password))->toBeTrue();
});

it('tidak membuat duplikasi jika email sudah terdaftar sebagai admin', function () {
    forceAppEnv('local');

    User::factory()->admin()->create([
        'email' => 'admin@example.com',
    ]);

    $this->artisan('app:create-admin')
        ->expectsQuestion('Nama admin', 'Admin Baru')
        ->expectsQuestion('Email admin', 'ADMIN@example.com')
        ->expectsQuestion('Password admin', 'AdminSecret123!')
        ->expectsQuestion('Konfirmasi password admin', 'AdminSecret123!')
        ->expectsOutput('Akun admin dengan email admin@example.com sudah tersedia.')
        ->assertExitCode(0);

    expect(User::where('email', 'admin@example.com')->count())->toBe(1);
});

it('membatalkan proses dan tidak menaikkan role jika email sudah digunakan customer', function () {
    forceAppEnv('local');

    $customer = User::factory()->create([
        'email' => 'customer@example.com',
        'role' => 'customer',
    ]);

    $this->artisan('app:create-admin')
        ->expectsQuestion('Nama admin', 'Fake Admin')
        ->expectsQuestion('Email admin', 'customer@example.com')
        ->expectsQuestion('Password admin', 'AdminSecret123!')
        ->expectsQuestion('Konfirmasi password admin', 'AdminSecret123!')
        ->expectsOutput('Email customer@example.com sudah terdaftar sebagai customer. Proses dibatalkan.')
        ->assertExitCode(1);

    expect($customer->fresh()->role)->toBe('customer');
    expect(User::where('role', 'admin')->count())->toBe(0);
});

it('menolak input email atau password yang tidak valid', function () {
    forceAppEnv('local');

    $this->artisan('app:create-admin')
        ->expectsQuestion('Nama admin', '')
        ->expectsQuestion('Email admin', 'bukan-email')
        ->expectsQuestion('Password admin', 'short')
        ->expectsQuestion('Konfirmasi password admin', 'mismatch')
        ->assertExitCode(1);

    expect(User::count())->toBe(0);
});
