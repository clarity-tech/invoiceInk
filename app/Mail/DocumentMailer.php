<?php

namespace App\Mail;

use App\Contracts\Services\PdfServiceInterface;
use App\Enums\EmailTemplateType;
use App\Mail\Concerns\AppendsBrandSubjectTag;
use App\Mail\Concerns\BuildsInvoiceMarkup;
use App\Mail\Concerns\EmbedsBrandLogo;
use App\Mail\Templates\EmailBodyFormatter;
use App\Mail\Templates\EmailTemplateService;
use App\Models\Invoice;
use App\ValueObjects\ContactCollection;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Queueing is owned by SendDocumentEmail rather than this Mailable, so a single
 * place records whether the send succeeded. Sending this directly with
 * `Mail::send()` is synchronous and bypasses that record.
 */
class DocumentMailer extends Mailable
{
    use AppendsBrandSubjectTag, BuildsInvoiceMarkup, EmbedsBrandLogo, Queueable, SerializesModels;

    /**
     * @param  array<int, array{disk: string, path: string, name: string, mime: string}>  $extraAttachments
     */
    public function __construct(
        public Invoice $invoice,
        public ContactCollection $recipients,
        public ?string $customSubject = null,
        public array $ccEmails = [],
        public ?string $customBody = null,
        public bool $attachPdf = false,
        public array $extraAttachments = [],
        public bool $includeViewOnlineButton = true,
    ) {}

    public function envelope(): Envelope
    {
        $type = $this->invoice->isInvoice() ? 'Invoice' : 'Estimate';
        $subject = $this->customSubject ?? "{$type} #{$this->invoice->invoice_number}";
        $subject = $this->withBrandSubjectTag($subject);

        $envelope = new Envelope(
            to: $this->recipients->getEmails(),
            replyTo: $this->resolveReplyTo(),
            subject: $subject,
            using: [fn (Email $message) => $this->attachBrandLogo($message)],
        );

        if (! empty($this->ccEmails)) {
            $envelope->cc($this->ccEmails);
        }

        return $envelope;
    }

    /**
     * Set the organization's primary contact as the Reply-To address so that
     * customer replies reach the business rather than the SES "from" sender.
     *
     * @return array<int, Address>
     */
    private function resolveReplyTo(): array
    {
        $contact = $this->invoice->organization?->emails?->first();

        if (empty($contact['email'])) {
            return [];
        }

        return [new Address($contact['email'], $contact['name'] ?? null)];
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->renderHtml());
    }

    /**
     * Render the email template and inline its CSS.
     *
     * Email clients such as Gmail strip <style> blocks and <head> styles, so
     * the rendered HTML is passed through a CSS inliner that rewrites the
     * stylesheet rules as inline style="" attributes on each element.
     */
    public function renderHtml(): string
    {
        $body = EmailBodyFormatter::format($this->customBody ?? $this->resolveDefaultBody());
        $shareLink = $this->invoice->shareLink();

        $html = view('emails.custom-document', [
            'customBody' => $body,
            'invoice' => $this->invoice,
            'shareLink' => $shareLink,
            'includeViewOnlineButton' => $this->includeViewOnlineButton,
            'preheader' => $this->preheader(),
            'structuredData' => $this->invoiceMarkup(
                $this->invoice,
                $this->includeViewOnlineButton ? $shareLink->url : null,
            ),
        ])->render();

        return (new CssToInlineStyles)->convert($html);
    }

    /**
     * The inbox preview line: what the document is for and how much, not the
     * brand slogan. The subject already names the document and the sender, so
     * this adds the amount and the date it matters. An invoice shows what is
     * still owed, falling back to the total once it is settled.
     */
    private function preheader(): string
    {
        $invoice = $this->invoice;
        $isInvoice = $invoice->isInvoice();
        $amount = $isInvoice && $invoice->remaining_balance > 0
            ? $invoice->formatted_remaining_balance
            : $invoice->formatted_total;

        $key = match (true) {
            $isInvoice && $invoice->due_at !== null => 'preheader_invoice_due',
            $isInvoice => 'preheader_invoice',
            $invoice->due_at !== null => 'preheader_estimate_valid',
            default => 'preheader_estimate',
        };

        return __("messages.email.{$key}", [
            'number' => $invoice->invoice_number,
            'amount' => $amount,
            'date' => $invoice->due_at?->format('j M Y'),
        ]);
    }

    public function attachments(): array
    {
        $attachments = [];

        if ($this->attachPdf) {
            $pdfService = app(PdfServiceInterface::class);
            $invoice = $this->invoice;

            $pdf = $invoice->isInvoice()
                ? $pdfService->generateInvoicePdf($invoice)
                : $pdfService->generateEstimatePdf($invoice);

            $attachments[] = Attachment::fromData(fn () => $pdf, "{$invoice->invoice_number}.pdf")
                ->withMime('application/pdf');
        }

        foreach ($this->extraAttachments as $file) {
            $attachments[] = Attachment::fromStorageDisk($file['disk'], $file['path'])
                ->as($file['name'])
                ->withMime($file['mime']);
        }

        return $attachments;
    }

    private function resolveDefaultBody(): string
    {
        $type = $this->invoice->isInvoice()
            ? EmailTemplateType::InvoiceInitial
            : EmailTemplateType::EstimateInitial;

        return app(EmailTemplateService::class)
            ->render($this->invoice, $type)['body'];
    }
}
