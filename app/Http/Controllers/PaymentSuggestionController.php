<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\InvoiceDraftBuilder;
use App\Services\PaymentService;
use App\Services\PaymentSuggester;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Ai\Exceptions\AiException;

class PaymentSuggestionController extends Controller
{
    /**
     * Read a pasted message or an uploaded statement, remittance or payment
     * screenshot and say what to put in this invoice's Record Payment form.
     * Nothing is saved: the person checks the form and presses Record Payment,
     * which is still the only way a payment is recorded.
     */
    public function store(Request $request, Invoice $invoice, PaymentService $payments, PaymentSuggester $suggester): JsonResponse
    {
        $this->authorize('update', $invoice);

        abort_unless(InvoiceDraftBuilder::isAvailableFor($invoice->organization), 403);

        try {
            $payments->assertPayable($invoice);
        } catch (InvalidArgumentException $exception) {
            return $this->refusal($exception->getMessage());
        }

        // Anthropic takes an image of up to 10 MB once base64 grows it by a
        // third, so images stop at 7 MB; PDFs only count toward the 32 MB request.
        $isImage = str_starts_with((string) $request->file('file')?->getMimeType(), 'image/');

        $validated = $request->validate([
            'text' => ['nullable', 'string', 'max:20000', 'required_without:file'],
            'file' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg,webp', $isImage ? 'max:7168' : 'max:10240', 'required_without:text'],
        ]);

        try {
            $suggestion = $suggester->suggest($invoice, $validated['text'] ?? null, $request->file('file'));
        } catch (AiException|ConnectionException|RequestException $exception) {
            report($exception);

            return $this->refusal(__('messages.payment_suggestion.failed'));
        }

        return response()->json(['suggestion' => $suggestion->toArray()]);
    }

    private function refusal(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['suggestion' => [$message]]], 422);
    }
}
