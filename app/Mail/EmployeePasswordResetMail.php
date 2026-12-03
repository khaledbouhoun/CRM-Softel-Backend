<?php

namespace App\Mail;

use App\Models\Employee;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Sent synchronously so a delivery failure is reported to the employee. */
class EmployeePasswordResetMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Employee $employee,
        public readonly string $code,
        public readonly int $ttlMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'CRM Softel – Code de réinitialisation / Password reset code');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.employee-password-reset',
            text: 'emails.employee-password-reset-text',
        );
    }
}
