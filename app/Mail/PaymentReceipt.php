<?php

namespace App\Mail;

use App\Models\Payment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PaymentReceipt extends Mailable
{
    public function __construct(public Payment $payment)
    {
    }

    public function receiptNumber(): string
    {
        return 'RCT-' . str_pad((string) $this->payment->id, 6, '0', STR_PAD_LEFT);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Payment receipt {$this->receiptNumber()}");
    }

    public function content(): Content
    {
        $payment = $this->payment;
        $registration = $payment->registration;

        $rows = [
            'Receipt number' => $this->receiptNumber(),
            'Student' => "{$registration->first_name} {$registration->last_name}",
            'Fee' => $payment->description ?: str_replace('_', ' ', $payment->fee_type),
            'Control number' => $payment->control_number,
            'Amount paid' => "{$payment->currency} " . number_format((float) $payment->amount, 2),
            'Payment method' => str_replace('_', ' ', $payment->method),
            'Date' => $payment->paid_at?->format('d M Y H:i') ?? '',
        ];

        $html = '<h2>Official Receipt</h2><p>' . e(config('app.name')) . '</p><table cellpadding="6">';

        foreach ($rows as $label => $value) {
            $html .= '<tr><td><strong>' . e($label) . '</strong></td><td>' . e($value) . '</td></tr>';
        }

        return new Content(htmlString: $html . '</table>');
    }
}
