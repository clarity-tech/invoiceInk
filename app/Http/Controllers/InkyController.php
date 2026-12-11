<?php

namespace App\Http\Controllers;

use App\Ai\Agents\Inky;
use App\Ai\Inky\AliasBook;
use App\Ai\Inky\FigureCollector;
use App\Ai\Inky\InkyRun;
use App\Ai\Inky\Masker;
use App\Models\Customer;
use App\Models\InkyConversation;
use App\Models\InkyMessage;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Streaming\Events\Error as StreamError;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Inky, the assistant panel. Four routes: the list of a person's
 * conversations, one conversation, deleting one, and asking a question, which
 * answers as a stream of server-sent events (see stream()).
 *
 * A conversation belongs to one person in one organization and is never
 * reachable by another; every lookup below names both.
 */
class InkyController extends Controller
{
    private const PAGES = [
        'Dashboard' => 'the dashboard',
        'Invoices/Index' => 'the list of invoices',
        'Invoices/Show' => 'an invoice',
        'Invoices/Edit' => 'the form for editing an invoice',
        'Invoices/Create' => 'the form for a new invoice',
        'Customers/Index' => 'the list of customers',
        'Customers/Show' => 'a customer',
    ];

    public function index(Request $request): JsonResponse
    {
        [$user, $organization] = $this->actor($request);

        if (! Inky::isAvailableFor($organization)) {
            return $this->error('unavailable', 403);
        }

        $names = $this->customerNames($organization);

        $conversations = InkyConversation::query()
            ->ownedBy($user, $organization)
            ->latest('updated_at')
            ->limit(30)
            ->get()
            ->map(fn (InkyConversation $conversation): array => $this->summary($conversation, $organization, $names));

        return response()->json(['conversations' => $conversations]);
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        [$user, $organization] = $this->actor($request);

        if (! Inky::isAvailableFor($organization)) {
            return $this->error('unavailable', 403);
        }

        $conversation = InkyConversation::query()->ownedBy($user, $organization)->find($conversation);

        if ($conversation === null) {
            return $this->error('not_found', 404);
        }

        $masker = $this->maskerFor($organization, $conversation);

        return response()->json([
            'conversation' => $this->summary($conversation, $organization, null, $masker),
            'messages' => $conversation->messages->map(fn (InkyMessage $message): array => [
                'id' => $message->id,
                'role' => $message->role,
                'content' => $masker->unmask($message->content),
                'figures' => $message->figures ?? [],
                'created_at' => $message->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function destroy(Request $request, string $conversation): JsonResponse|Response
    {
        [$user, $organization] = $this->actor($request);

        if (! Inky::isAvailableFor($organization)) {
            return $this->error('unavailable', 403);
        }

        $conversation = InkyConversation::query()->ownedBy($user, $organization)->find($conversation);

        if ($conversation === null) {
            return $this->error('not_found', 404);
        }

        $conversation->delete();

        return response()->noContent();
    }

    /**
     * Ask Inky something. Anything wrong before the answer starts comes back as
     * JSON with a `message`; once it starts, the response is a stream of
     * server-sent events, each `event: <name>` and a one-line JSON `data:`:
     *
     *  conversation {id, title}   first, so a new conversation has its id
     *  status       {tool, label} a lookup began
     *  figure       {figure}      a table, chart or set of figures, with real names
     *  text         {delta}       the answer so far, real names in place
     *  done         {message_id}  the end, or
     *  error        {message}     the end, with what went wrong
     */
    public function store(Request $request): JsonResponse|StreamedResponse
    {
        [$user, $organization] = $this->actor($request);

        if (! Inky::isAvailableFor($organization)) {
            return $this->error('unavailable', 403);
        }

        $validator = Validator::make($request->all(), [
            'message' => ['required', 'string', 'max:'.(int) config('services.inky.max_message_length')],
            'conversation_id' => ['nullable', 'string', 'size:26'],
            'context' => ['nullable', 'array'],
            'context.page' => ['nullable', 'string', 'max:60'],
            'context.invoice_id' => ['nullable', 'integer'],
            'context.customer_id' => ['nullable', 'integer'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        $conversation = null;

        if (filled($id = $request->input('conversation_id'))) {
            $conversation = InkyConversation::query()->ownedBy($user, $organization)->find($id);

            if ($conversation === null) {
                return $this->error('not_found', 404);
            }
        }

        $invoice = null;
        $customer = null;

        if (filled($invoiceId = $request->input('context.invoice_id'))) {
            $invoice = Invoice::query()->forOrganization($organization->id)->with('customer')->find($invoiceId);

            if ($invoice === null) {
                return $this->error('not_found', 404);
            }
        }

        if (filled($customerId = $request->input('context.customer_id'))) {
            // An archived customer still has pages and invoices, and is masked like any other.
            $customer = Customer::withTrashed()->forOrganization($organization->id)->find($customerId);

            if ($customer === null) {
                return $this->error('not_found', 404);
            }
        }

        $masker = $this->maskerFor($organization, $conversation);
        $question = $masker->mask((string) $request->input('message'));

        if ($conversation === null) {
            $conversation = InkyConversation::create([
                'user_id' => $user->id,
                'organization_id' => $organization->id,
                'title' => Str::limit($question, 60),
            ]);
        }

        $history = $this->history($conversation);
        $where = $this->where($masker, (string) $request->input('context.page'), $invoice, $customer);

        InkyMessage::create([
            'inky_conversation_id' => $conversation->id,
            'role' => InkyMessage::ROLE_USER,
            'content' => $question,
        ]);

        // The alias numbers in the question and the context are now spoken for.
        $this->saveAliases($conversation, $masker);

        $run = new InkyRun($organization, $user, $masker, new FigureCollector, Carbon::now());
        $agent = new Inky($run, $where, $history);

        return response()->stream(
            fn () => $this->stream($agent, $run, $conversation, $question),
            200,
            [
                'Content-Type' => 'text/event-stream; charset=UTF-8',
                'Cache-Control' => 'no-cache, no-transform',
                // Tells nginx-style proxies not to hold the stream back.
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    private function stream(Inky $agent, InkyRun $run, InkyConversation $conversation, string $question): void
    {
        $this->frame('conversation', [
            'id' => $conversation->id,
            'title' => $run->masker->unmask($conversation->title),
        ]);

        $labels = $agent->toolLabels();
        $unmasker = $run->masker->streamUnmasker();
        $answer = '';
        $figures = [];
        $breakBeforeText = false;

        try {
            $response = $agent->stream(
                $question,
                provider: Lab::Anthropic,
                model: config('services.inky.model'),
                timeout: (int) config('services.inky.timeout'),
            );

            foreach ($response as $event) {
                if ($event instanceof StreamError) {
                    throw new \RuntimeException("The AI service reported {$event->type}.");
                }

                if ($event instanceof ToolCall) {
                    $this->frame('status', [
                        'tool' => $event->toolCall->name,
                        'label' => $labels[$event->toolCall->name] ?? __('messages.inky.working'),
                    ]);
                } elseif ($event instanceof ToolResult) {
                    // The model got a masked summary; the person gets the figure.
                    foreach ($run->figures->drain() as $figure) {
                        $figures[] = $figure;
                        $this->frame('figure', ['figure' => $figure]);
                    }

                    $breakBeforeText = true;
                } elseif ($event instanceof TextDelta) {
                    $delta = $event->delta;

                    // A new paragraph where text resumes after a lookup, decided by
                    // the first text that follows it and never by a later chunk.
                    if ($breakBeforeText && trim($delta) !== '') {
                        $breakBeforeText = false;

                        if ($answer !== '') {
                            $delta = "\n\n".ltrim($delta);
                        }
                    }

                    $answer .= $delta;
                    $visible = $unmasker->push($delta);

                    if ($visible !== '') {
                        $this->frame('text', ['delta' => $visible]);
                    }
                }
            }

            $tail = $unmasker->flush();

            if ($tail !== '') {
                $this->frame('text', ['delta' => $tail]);
            }

            // A model that ends without a word would leave the panel blank.
            if (trim($answer) === '') {
                $answer = __('messages.inky.empty');
                $this->frame('text', ['delta' => $answer]);
            }

            $message = InkyMessage::create([
                'inky_conversation_id' => $conversation->id,
                'role' => InkyMessage::ROLE_ASSISTANT,
                'content' => trim($answer),
                'figures' => $figures === [] ? null : $figures,
            ]);

            $this->saveAliases($conversation, $run->masker);
            $conversation->touch();

            $this->frame('done', ['message_id' => $message->id]);
        } catch (Throwable $exception) {
            report($exception);

            $this->frame('error', ['message' => __('messages.inky.failed')]);
        }
    }

    /**
     * One server-sent event, pushed out at once.
     *
     * @param  array<string, mixed>  $data
     */
    private function frame(string $event, array $data): void
    {
        echo "event: {$event}\ndata: ".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n\n";

        // The browser-test server takes the whole body from an output buffer of
        // its own, so flushing past that buffer would leave it an empty answer.
        // There the answer arrives in one piece. Elsewhere each event is flushed
        // as it is written, the way Laravel's own event streams do it; that has
        // not been tried through Octane, Cloud Run or the Cloudflare Worker.
        if (ob_get_level() > 0 && ! app()->runningUnitTests()) {
            ob_flush();
        }

        flush();
    }

    /**
     * What the person is looking at, in words with no customer's name in them.
     */
    private function where(Masker $masker, string $page, ?Invoice $invoice, ?Customer $customer): string
    {
        $parts = [];

        if ($page !== '') {
            $parts[] = 'They are on '.(self::PAGES[$page] ?? 'another page of the app').'.';
        }

        if ($invoice !== null) {
            $alias = $invoice->customer ? $masker->aliasFor($invoice->customer) : 'no customer';
            $parts[] = "The invoice on screen is {$invoice->invoice_number} for {$alias}: {$invoice->status->label()}, total {$invoice->formatMoney($invoice->total)}, "
                ."still owed {$invoice->formatMoney($invoice->remaining_balance)}, due {$invoice->due_at?->toDateString()}.";
        }

        $customer ??= $invoice?->customer;

        if ($customer !== null) {
            $parts[] = 'The customer on screen is '.$masker->aliasFor($customer).'.';
        }

        if ($invoice !== null || $customer !== null) {
            $parts[] = 'When they say "this invoice", "this customer", "they" or "them", they mean these.';
        }

        return implode(' ', $parts);
    }

    /**
     * The conversation so far for the model, as it saw it: the latest messages,
     * whole question-and-answer pairs only. A question that was never answered
     * (the connection dropped) is left out rather than sent twice in a row.
     *
     * @return list<Message>
     */
    private function history(InkyConversation $conversation): array
    {
        $stored = $conversation->messages()
            ->reorder()
            ->latest('created_at')->latest('id')
            ->limit((int) config('services.inky.history_messages'))
            ->get()
            ->reverse()
            ->values();

        $messages = [];

        foreach ($stored as $index => $message) {
            $next = $stored[$index + 1] ?? null;

            if ($message->role === InkyMessage::ROLE_USER && $next?->role === InkyMessage::ROLE_ASSISTANT) {
                $messages[] = new UserMessage($message->content);
            } elseif ($message->role === InkyMessage::ROLE_ASSISTANT && ($messages[count($messages) - 1] ?? null) instanceof UserMessage) {
                $messages[] = new AssistantMessage($message->content);
            }
        }

        return $messages;
    }

    /**
     * @return array{0: User, 1: Organization|null}
     */
    private function actor(Request $request): array
    {
        $user = $request->user();

        return [$user, $user->currentTeam];
    }

    private function maskerFor(Organization $organization, ?InkyConversation $conversation, ?array $names = null): Masker
    {
        return new Masker($organization, AliasBook::fromArray($conversation?->aliases), $names);
    }

    private function saveAliases(InkyConversation $conversation, Masker $masker): void
    {
        if ($masker->book()->changed()) {
            $conversation->update(['aliases' => $masker->book()->toArray()]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function customerNames(Organization $organization): array
    {
        return Customer::withTrashed()->withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @param  array<int, string>|null  $names
     * @return array{id: string, title: string, updated_at: string|null}
     */
    private function summary(InkyConversation $conversation, Organization $organization, ?array $names = null, ?Masker $masker = null): array
    {
        $masker ??= $this->maskerFor($organization, $conversation, $names);

        return [
            'id' => $conversation->id,
            'title' => $masker->unmask($conversation->title),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    private function error(string $key, int $status): JsonResponse
    {
        return response()->json(['message' => __("messages.inky.{$key}")], $status);
    }
}
