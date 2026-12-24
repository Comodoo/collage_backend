<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PaymentReceipt;
use App\Models\Payment;
use App\Models\Registration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = Payment::with('registration');

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('registration_id')) {
            $query->where('registration_id', $request->registration_id);
        }

        if ($request->user()->isStudent()) {
            $query->whereHas('registration', function ($q) use ($request) {
                $q->where('user_id', $request->user()->id);
            });
        }

        // Accountants and admins can see all payments
        if ($request->user()->isAccountant() || $request->user()->isAdmin()) {
            $query->with(['registration', 'student', 'processor']);
        }

        $perPage = min((int) $request->input('per_page', 100), 500);

        return response()->json($query->orderBy('created_at', 'desc')->paginate($perPage));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'registration_id' => 'required|exists:registrations,id',
            'fee_type' => 'required|in:registration_fee,tuition_fee,library_fee,laboratory_fee,examination_fee,hostel_fee,other',
            'method' => 'required|in:mpesa,card,bank_transfer,cash',
            'phone_number' => 'nullable|string|min:10',
        ]);

        $registration = Registration::findOrFail($validated['registration_id']);

        // Check authorization
        if ($request->user()->isStudent() && $registration->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $feeConfig = [
            'registration_fee' => ['label' => 'Registration Fee', 'amount' => 5000],
            'tuition_fee' => ['label' => 'Tuition Fee', 'amount' => 150000],
            'library_fee' => ['label' => 'Library Fee', 'amount' => 2000],
            'laboratory_fee' => ['label' => 'Laboratory Fee', 'amount' => 3000],
            'examination_fee' => ['label' => 'Examination Fee', 'amount' => 1500],
            'hostel_fee' => ['label' => 'Hostel Fee', 'amount' => 10000],
            'other' => ['label' => 'Other Fee', 'amount' => 1000],
        ];

        $fee = $feeConfig[$validated['fee_type']] ?? ['label' => 'Other Fee', 'amount' => 1000];

        // Nothing here is proof of payment, so the result is always pending until
        // someone with payments.verify confirms the money was received.
        [$payment, $created] = DB::transaction(function () use ($validated, $registration, $fee) {
            // Pay the existing bill if there is one, instead of adding a second record.
            $bill = Payment::where('registration_id', $registration->id)
                ->where('fee_type', $validated['fee_type'])
                ->where('status', 'pending')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($bill) {
                $bill->update(['method' => $validated['method']]);

                return [$bill, false];
            }

            return [Payment::create([
                'registration_id' => $registration->id,
                'student_id' => $registration->user_id,
                'fee_type' => $validated['fee_type'],
                'description' => $fee['label'],
                'amount' => $fee['amount'],
                'currency' => 'TSH',
                'control_number' => 'CN' . now()->year . str_pad(random_int(1, 999999), 6, '0', STR_PAD_LEFT),
                'method' => $validated['method'],
                'status' => 'pending',
            ]), true];
        });

        return response()->json([
            'message' => 'Payment submitted and awaiting verification',
            'payment' => $payment,
        ], $created ? 201 : 200);
    }

    public function show(Request $request, $id)
    {
        $payment = Payment::with('registration')->findOrFail($id);

        // Check authorization
        if ($request->user()->isStudent() && $payment->registration->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        return response()->json($payment);
    }

    public function verifyCashPayment(Request $request, $id)
    {
        $payment = Payment::findOrFail($id);

        // Conditional update, so a payment can only be approved once, even if
        // two requests arrive at the same time.
        $approved = Payment::whereKey($payment->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'completed',
                'paid_at' => now(),
                'processed_by' => $request->user()->id,
            ]);

        if (!$approved) {
            return response()->json(['message' => 'Only pending payments can be approved'], 422);
        }

        $payment->refresh();

        return response()->json([
            'message' => 'Cash payment verified successfully',
            'payment' => $payment,
        ]);
    }

    // Undo an approval (e.g. the wrong student was approved): the payment goes back to pending.
    public function unverifyPayment(Request $request, $id)
    {
        $request->validate(['reason' => 'nullable|string|max:255']);

        $payment = Payment::findOrFail($id);

        $reversed = Payment::whereKey($payment->id)
            ->where('status', 'completed')
            ->update([
                'status' => 'pending',
                'paid_at' => null,
                'processed_by' => null,
            ]);

        if (!$reversed) {
            return response()->json(['message' => 'Only approved payments can be disapproved'], 422);
        }

        $payment->refresh();
        $note = 'Approval reversed by ' . trim($request->user()->first_name . ' ' . $request->user()->last_name)
            . ' on ' . now()->format('Y-m-d H:i')
            . ($request->filled('reason') ? ': ' . $request->input('reason') : '');
        $payment->update(['notes' => trim(($payment->notes ? $payment->notes . "\n" : '') . $note)]);

        return response()->json([
            'message' => 'Approval reversed. The payment is pending again.',
            'payment' => $payment->fresh(),
        ]);
    }

    public function sendReceipt($id)
    {
        $payment = Payment::with('registration')->findOrFail($id);

        if ($payment->status !== 'completed') {
            return response()->json(['message' => 'A receipt can only be sent for a completed payment'], 422);
        }

        $email = $payment->registration?->email;

        if (!$email) {
            return response()->json(['message' => 'This student has no email address'], 422);
        }

        try {
            Mail::to($email)->send(new PaymentReceipt($payment));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'The receipt could not be sent. Check the mail server settings.'], 502);
        }

        return response()->json(['message' => "Receipt sent to {$email}"]);
    }

    public function getPaymentsByRegistration(Request $request, $registrationId)
    {
        $registration = Registration::findOrFail($registrationId);

        // Check authorization
        if ($request->user()->isStudent() && $registration->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $payments = Payment::where('registration_id', $registrationId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($payments);
    }
}
