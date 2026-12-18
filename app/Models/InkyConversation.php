<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One conversation with Inky, owned by one person in one organization. It is
 * never scoped globally: every query names the person and the organization, as
 * a conversation is private to the person who had it.
 */
class InkyConversation extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = ['user_id', 'organization_id', 'title', 'aliases'];

    protected function casts(): array
    {
        return ['aliases' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(InkyMessage::class)->orderBy('created_at')->orderBy('id');
    }

    /** @param Builder<InkyConversation> $query */
    public function scopeOwnedBy(Builder $query, User $user, Organization $organization): Builder
    {
        return $query->where('user_id', $user->id)->where('organization_id', $organization->id);
    }
}
