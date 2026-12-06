<?php

namespace Tests\Feature;

use App\Mail\PaymentReceipt;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PaymentAndAccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    private function user(string $name): User
    {
        return User::where('email', "{$name}@college.edu")->firstOrFail();
    }

    private function registration(): Registration
    {
        $student = $this->user('student');
        $program = Program::firstOrFail();

        return Registration::create([
            'user_id' => $student->id,
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'date_of_birth' => '2000-05-15',
            'gender' => 'female',
            'phone' => '0734567890',
            'email' => $student->email,
            'address' => 'Stone Town',
            'city' => 'Zanzibar',
            'country' => 'Tanzania',
            'national_id' => '12345678',
            'program_id' => $program->id,
            'program_name' => $program->name,
            'department' => 'N/A',
            'intake' => 'Main Intake',
            'study_mode' => 'full_time',
            'guardian_name' => 'Guardian',
            'guardian_phone' => '0700000000',
            'guardian_email' => 'guardian@example.com',
            'guardian_relationship' => 'Parent',
            'guardian_address' => 'Stone Town',
            'status' => 'pending',
            'submitted_at' => now(),
        ]);
    }

    private function bill(Registration $registration): Payment
    {
        return Payment::create([
            'registration_id' => $registration->id,
            'student_id' => $registration->user_id,
            'fee_type' => 'registration_fee',
            'description' => 'Registration Fee',
            'amount' => 7500,
            'currency' => 'TSH',
            'control_number' => 'CN2026000002',
            'method' => 'bank_transfer',
            'status' => 'pending',
        ]);
    }

    public function test_public_sign_up_cannot_choose_a_role(): void
    {
        $this->postJson('/api/auth/register', [
            'first_name' => 'Eve',
            'last_name' => 'Intruder',
            'email' => 'eve@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'admin',
        ])->assertStatus(201)->assertJsonPath('permissions', []);

        $this->assertSame('student', User::where('email', 'eve@example.com')->value('role'));
    }

    public function test_paying_settles_the_existing_bill_only_after_verification(): void
    {
        $registration = $this->registration();
        $bill = $this->bill($registration);

        $this->actingAs($this->user('student'), 'sanctum')
            ->postJson('/api/payments', [
                'registration_id' => $registration->id,
                'fee_type' => 'registration_fee',
                'method' => 'mpesa',
            ])
            ->assertStatus(200)
            ->assertJsonPath('payment.id', $bill->id)
            ->assertJsonPath('payment.status', 'pending');

        $this->assertSame(1, Payment::where('registration_id', $registration->id)->count());
        $this->assertSame('pending', $registration->fresh()->status);

        $this->actingAs($this->user('accountant'), 'sanctum')
            ->postJson("/api/payments/{$bill->id}/verify-cash")
            ->assertStatus(200);

        $this->assertSame('completed', $bill->fresh()->status);
        $this->assertSame('payment_completed', $registration->fresh()->status);
    }

    public function test_receipts_are_sent_only_for_completed_payments_by_verifiers(): void
    {
        Mail::fake();
        $bill = $this->bill($this->registration());

        $this->actingAs($this->user('accountant'), 'sanctum')
            ->postJson("/api/payments/{$bill->id}/send-receipt")
            ->assertStatus(422);

        $bill->update(['status' => 'completed', 'paid_at' => now()]);

        $this->actingAs($this->user('student'), 'sanctum')
            ->postJson("/api/payments/{$bill->id}/send-receipt")
            ->assertStatus(403);

        $this->actingAs($this->user('accountant'), 'sanctum')
            ->postJson("/api/payments/{$bill->id}/send-receipt")
            ->assertStatus(200);

        Mail::assertSent(PaymentReceipt::class, 1);
    }

    public function test_password_change_requires_the_current_password(): void
    {
        $user = $this->user('accountant');
        $token = $user->createToken('test')->plainTextToken;
        $new = ['password' => 'NewPassword123!', 'password_confirmation' => 'NewPassword123!'];

        $this->withToken($token)
            ->postJson('/api/auth/password', $new + ['current_password' => 'wrong-password'])
            ->assertStatus(422);

        $this->withToken($token)
            ->postJson('/api/auth/password', $new + ['current_password' => 'password123'])
            ->assertStatus(200);

        $this->assertTrue(Hash::check('NewPassword123!', $user->fresh()->password));
    }
}
