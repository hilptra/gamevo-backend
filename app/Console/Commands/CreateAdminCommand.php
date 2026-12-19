<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateAdminCommand extends Command
{
    private const ALLOWED_ENVIRONMENTS = ['local', 'staging'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:create-admin';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Membuat akun admin pertama secara interaktif pada environment local atau staging';

    public function handle(): int
    {
        if (! $this->laravel->environment(self::ALLOWED_ENVIRONMENTS)) {
            $this->error('Perintah ini hanya diizinkan pada environment local atau staging.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Nama admin'));
        $rawEmail = (string) $this->ask('Email admin');
        $password = (string) $this->secret('Password admin');
        $passwordConfirmation = (string) $this->secret('Konfirmasi password admin');

        $email = User::normalizeEmail($rawEmail);

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        return DB::transaction(function () use ($name, $email, $password): int {
            $existingUser = User::query()
                ->where('email', $email)
                ->lockForUpdate()
                ->first();

            if ($existingUser !== null) {
                if ($existingUser->role === 'admin') {
                    $this->info("Akun admin dengan email {$existingUser->email} sudah tersedia.");

                    return self::SUCCESS;
                }

                $this->error("Email {$existingUser->email} sudah terdaftar sebagai customer. Proses dibatalkan.");

                return self::FAILURE;
            }

            $admin = new User;
            $admin->name = $name;
            $admin->email = $email;
            $admin->password = Hash::make($password);
            $admin->role = 'admin';
            $admin->email_verified_at = now();
            $admin->save();

            $this->info("Akun admin berhasil dibuat untuk {$admin->email} (ID: {$admin->id}).");

            return self::SUCCESS;
        });
    }
}
