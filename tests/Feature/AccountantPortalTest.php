<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Program;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountantPortalTest extends TestCase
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

    private function feeData(): array
    {
        return [
            'name' => 'Library',
            'type' => 'direct',
            'applicable_semester' => 'both',
            'semester_1_amount' => 1000,
            'semester_2_amount' => 1000,
            'currency' => 'TSH',
        ];
    }

    public function test_accountant_can_manage_fees_but_not_other_settings(): void
    {
        $this->actingAs($this->user('accountant'), 'sanctum');

        $id = $this->postJson('/api/fees', $this->feeData())->assertStatus(201)->json('id');
        $this->putJson("/api/fees/{$id}", $this->feeData())->assertStatus(200);
        $this->deleteJson("/api/fees/{$id}")->assertStatus(200);
        $this->getJson('/api/credits')->assertStatus(403);
    }

    public function test_student_cannot_create_fees_or_read_accountant_stats(): void
    {
        $this->actingAs($this->user('student'), 'sanctum');

        $this->postJson('/api/fees', $this->feeData())->assertStatus(403);
        $this->getJson('/api/dashboard/accountant-stats')->assertStatus(403);
    }

    public function test_accountant_stats_count_students(): void
    {
        $this->actingAs($this->user('accountant'), 'sanctum')
            ->getJson('/api/dashboard/accountant-stats')
            ->assertStatus(200)
            ->assertJson(['totalStudents' => User::where('role', 'student')->count()]);
    }

    public function test_payment_is_approved_once_and_does_not_reopen_a_registration(): void
    {
        $student = $this->user('student');
        $program = Program::firstOrFail();

        $registration = Registration::create([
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
            'status' => 'approved',
            'submitted_at' => now(),
        ]);

        $payment = Payment::create([
            'registration_id' => $registration->id,
            'student_id' => $student->id,
            'fee_type' => 'registration_fee',
            'description' => 'Registration Fee',
            'amount' => 5000,
            'currency' => 'TSH',
            'control_number' => 'CN2026000001',
            'method' => 'cash',
            'status' => 'pending',
        ]);

        $this->actingAs($this->user('accountant'), 'sanctum');

        $this->postJson("/api/payments/{$payment->id}/verify-cash")->assertStatus(200);
        $this->postJson("/api/payments/{$payment->id}/verify-cash")->assertStatus(422);

        $this->assertSame('completed', $payment->fresh()->status);
        $this->assertSame('approved', $registration->fresh()->status);
    }
}
