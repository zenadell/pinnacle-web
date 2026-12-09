<?php

namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

class BootstrapAdmin extends Command
{
    protected $signature = 'admin:bootstrap {--force : Reset the admin password from the environment secret}';

    protected $description = 'Initialize the admin account from deployment environment variables';

    public function handle(): int
    {
        $password = (string) env('ADMIN_INITIAL_PASSWORD', '');
        if ($password === '') {
            $this->line('ADMIN_INITIAL_PASSWORD is not set; admin bootstrap skipped.');
            return self::SUCCESS;
        }

        if (strlen($password) < 24) {
            $this->error('ADMIN_INITIAL_PASSWORD must be at least 24 characters.');
            return self::FAILURE;
        }

        $username = trim((string) env('ADMIN_USERNAME', 'admin'));
        if ($username === '' || strlen($username) > 50) {
            $this->error('ADMIN_USERNAME must be between 1 and 50 characters.');
            return self::FAILURE;
        }

        $email = trim((string) env('ADMIN_EMAIL', ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('ADMIN_EMAIL must be a valid email address when provided.');
            return self::FAILURE;
        }

        if (!Schema::hasTable('admin_bootstrap_states')) {
            Schema::create('admin_bootstrap_states', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->timestamp('completed_at')->nullable();
            });
        }

        $stateKey = 'initial-admin';
        if (!$this->option('force') && DB::table('admin_bootstrap_states')->where('key', $stateKey)->exists()) {
            $this->info('Admin bootstrap is already complete; no changes made.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($username, $email, $password, $stateKey) {
            $admin = Admin::query()->where('username', $username)->first();
            if (!$admin) {
                $admin = new Admin();
                $admin->name = (string) env('ADMIN_NAME', 'Pinnacle Administrator');
                $admin->username = $username;
            }

            if ($email !== '') {
                $admin->email = $email;
            }

            $admin->password = Hash::make($password);
            $admin->status = 1;
            $admin->save();

            DB::table('admin_bootstrap_states')->updateOrInsert(
                ['key' => $stateKey],
                ['completed_at' => now()]
            );
        });

        $this->info("Admin account initialized for username '{$username}'.");
        return self::SUCCESS;
    }
}
