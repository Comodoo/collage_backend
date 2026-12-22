<?php

namespace App\Services;

use App\Models\Fee;
use App\Models\Payment;
use App\Models\Registration;

/** Generates the bills a student owes for one term (year + semester) from the Fees table. */
class TermBilling
{
    /** Map a configured fee onto the payments.fee_type enum. */
    public static function feeType(Fee $fee): string
    {
        $type = strtolower((string) $fee->type);
        $name = strtolower((string) $fee->name);

        if (str_contains($type, 'tuition') || str_contains($name, 'tuition')) return 'tuition_fee';
        if (str_contains($name, 'registration')) return 'registration_fee';
        if (str_contains($type, 'accommodation') || str_contains($type, 'hostel') || str_contains($name, 'accomodation')) return 'hostel_fee';
        if (str_contains($type, 'examination') || str_contains($name, 'examination')) return 'examination_fee';

        return 'other';
    }

    /**
     * Create pending bills for the given term. Safe to call twice: a bill with the
     * same description for the same registration is never created again.
     * One-off registration fees are only billed in year 1.
     *
     * @return int number of bills created
     */
    public static function generate(Registration $registration, int $year, int $semester): int
    {
        $created = 0;

        $fees = Fee::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('program_id')->orWhere('program_id', $registration->program_id))
            ->get();

        foreach ($fees as $fee) {
            if (!in_array($fee->applicable_semester, ['both', "semester_{$semester}"], true)) {
                continue;
            }

            $amount = (float) ($semester === 1 ? $fee->semester_1_amount : $fee->semester_2_amount);
            if ($amount <= 0) {
                continue;
            }

            $feeType = self::feeType($fee);
            if ($feeType === 'registration_fee' && $year > 1) {
                continue;
            }

            $description = "{$fee->name} (Year {$year} Semester {$semester})";

            $exists = Payment::where('registration_id', $registration->id)
                ->where('description', $description)
                ->exists();
            if ($exists) {
                continue;
            }

            do {
                $controlNumber = 'CN' . now()->year . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
            } while (Payment::where('control_number', $controlNumber)->exists());

            Payment::create([
                'registration_id' => $registration->id,
                'student_id' => $registration->user_id,
                'fee_type' => $feeType,
                'description' => $description,
                'amount' => $amount,
                'currency' => $fee->currency ?? 'TSH',
                'control_number' => $controlNumber,
                'method' => 'bank_transfer',
                'status' => 'pending',
            ]);

            $created++;
        }

        return $created;
    }
}
