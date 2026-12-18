<?php

namespace App\Ai\Inky;

use Closure;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * The last check before a request leaves for Anthropic: whatever is about to be
 * sent, the instructions and every message, is masked again. The earlier
 * stages should already have done it; this catches what they did not, such as
 * a name that came back inside a tool result.
 */
final class MaskOutgoing
{
    public function __construct(private readonly Masker $masker) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $step = $step
            ->withInstructions($step->instructions === null ? null : $this->masker->mask($step->instructions))
            ->withMessages(array_map($this->maskMessage(...), $step->messages));

        return $next($step);
    }

    private function maskMessage(Message $message): Message
    {
        return match (true) {
            $message instanceof ToolResultMessage => new ToolResultMessage(
                $message->toolResults->map(fn (ToolResult $result): ToolResult => new ToolResult(
                    id: $result->id,
                    name: $result->name,
                    arguments: $result->arguments,
                    result: is_string($result->result) ? $this->masker->mask($result->result) : $result->result,
                    resultId: $result->resultId,
                    denied: $result->denied,
                    failed: $result->failed,
                )),
            ),
            $message instanceof AssistantMessage => new AssistantMessage(
                $this->masker->mask((string) $message->content),
                $message->toolCalls,
                $message->replayBlocks,
                $message->replayBlocksProvider,
            ),
            $message instanceof UserMessage => new UserMessage($this->masker->mask((string) $message->content), $message->attachments),
            default => $message,
        };
    }
}
