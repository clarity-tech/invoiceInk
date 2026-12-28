<?php

namespace App\Services;

use App\Ai\Agents\PaymentReader;
use App\Models\Invoice;
use App\ValueObjects\PaymentSuggestion;
use Illuminate\Http\UploadedFile;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;

/**
 * Reads a statement, remittance or message and says what to record on an
 * invoice. The reading is the AI's and the matching is PaymentMatcher's;
 * nothing is saved.
 */
class PaymentSuggester
{
    public function __construct(private readonly PaymentMatcher $matcher) {}

    public function suggest(Invoice $invoice, ?string $text, ?UploadedFile $file): PaymentSuggestion
    {
        $invoice->loadMissing('organization');

        $attachments = match (true) {
            $file === null => [],
            str_starts_with((string) $file->getMimeType(), 'image/') => [Image::fromUpload($file)],
            default => [Document::fromUpload($file)],
        };

        $prompt = match (true) {
            $file === null => "List the payments received from this:\n\n<document>\n{$text}\n</document>",
            blank($text) => 'List the payments received from the attached document.',
            default => "List the payments received from the attached document. The person recording the payment added this note about it:\n\n<note>\n{$text}\n</note>",
        };

        $response = (new PaymentReader($invoice->organization))->prompt(
            $prompt,
            attachments: $attachments,
            provider: Lab::Anthropic,
            model: config('services.payment_suggestions.model'),
            timeout: config('services.payment_suggestions.timeout'),
        );

        return $this->matcher->match(
            $invoice,
            $response->toArray()['payments'] ?? [],
            $file?->getClientOriginalName() ?? __('messages.payment_suggestion.pasted_text'),
        );
    }
}
