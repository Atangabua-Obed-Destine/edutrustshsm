<?php

namespace App\Mail;

use App\Models\Payroll;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A paid payslip, with its PDF attached, sent to the member of staff. */
class PayslipMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Payroll $payroll,
        public string $pdf,
        public string $schoolName,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('Your payslip for :month', ['month' => \Illuminate\Support\Carbon::parse($this->payroll->salary_month.'-01')->translatedFormat('F Y')]),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.payslip');
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->pdf, 'payslip-'.$this->payroll->salary_month.'.pdf')->withMime('application/pdf'),
        ];
    }
}
