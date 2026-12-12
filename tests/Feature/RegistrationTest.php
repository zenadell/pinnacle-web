<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\BasicControl;
use App\Models\NotificationTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private array $serverValues = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'Pinnacle registration test',
            'REMOTE_ADDR' => '127.0.0.1',
        ] as $key => $value) {
            $this->serverValues[$key] = $_SERVER[$key] ?? null;
            $_SERVER[$key] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->serverValues as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        parent::tearDown();
    }

    public function test_registration_succeeds_when_postmark_credentials_are_missing(): void
    {
        BasicControl::create([
            'registration' => true,
            'strong_password' => false,
            'email_notification' => true,
            'in_app_notification' => false,
            'push_notification' => false,
            'email_verification' => false,
            'sms_notification' => false,
            'sms_verification' => false,
            'email_description' => '[[message]]',
            'sender_email' => 'support@example.test',
        ]);

        Admin::create([
            'name' => 'Test Admin',
            'username' => 'test-admin',
            'email' => 'admin@example.test',
            'password' => 'not-used-in-this-test',
            'status' => 1,
        ]);

        NotificationTemplate::create([
            'language_id' => 1,
            'template_key' => 'REGISTER_NEW_USER_NOTIFY_TO_ADMIN',
            'subject' => 'New user registered',
            'email' => 'A user registered.',
            'status' => ['mail' => true, 'sms' => false, 'in_app' => false, 'push' => false],
            'notify_for' => 1,
        ]);

        config([
            'mail.default' => 'postmark',
            'mail.mailers.postmark' => ['transport' => 'postmark'],
            'services.postmark.token' => null,
        ]);
        Mail::purge();

        $response = $this->post('/register', [
            'first_name' => 'Test',
            'last_name' => 'Account',
            'username' => 'registration-test',
            'email' => 'registration-test@example.test',
            'password' => 'test-password-123',
            'password_confirmation' => 'test-password-123',
        ]);

        $response->assertRedirect('/user/dashboard');
        $this->assertDatabaseHas('users', [
            'username' => 'registration-test',
            'email' => 'registration-test@example.test',
        ]);
        $this->assertAuthenticated();
        $this->assertSame(1, User::where('email', 'registration-test@example.test')->count());
    }
}
