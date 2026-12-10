<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One turn of a conversation. `content` is what the model saw or said, with
 * customers as aliases; `figures` is what the person saw beside the answer,
 * built from the database and never shown to the model.
 */
class InkyMessage extends Model
{
    use HasFactory, HasUlids;

    public const ROLE_USER = 'user';

    public const ROLE_ASSISTANT = 'assistant';

    protected $fillable = ['inky_conversation_id', 'role', 'content', 'figures'];

    protected function casts(): array
    {
        return ['figures' => 'array'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InkyConversation::class, 'inky_conversation_id');
    }
}
