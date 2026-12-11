<?php

use App\Ai\Agents\Inky;
use App\Models\InkyConversation;
use App\Models\InkyMessage;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

it('streams the answer and keeps the conversation', function () {
    Inky::fake(['Nothing is overdue. **All clear.**']);
    $user = inkyUser();

    $response = $this->actingAs($user)->post('/inky/messages', ['message' => 'Is anything overdue?']);

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/event-stream');

    $frames = sseFrames($response->streamedContent());
    $names = array_column($frames, 0);

    expect($names[0])->toBe('conversation')
        ->and(end($names))->toBe('done')
        ->and(collect($frames)->where(0, 'text')->map(fn ($frame) => $frame[1]['delta'])->implode(''))->toBe('Nothing is overdue. **All clear.**');

    $conversation = InkyConversation::sole();
    expect($conversation->user_id)->toBe($user->id)
        ->and($conversation->organization_id)->toBe($user->currentTeam->id)
        ->and($conversation->title)->toBe('Is anything overdue?')
        ->and($conversation->messages->pluck('role')->all())->toBe(['user', 'assistant'])
        ->and($conversation->messages->last()->content)->toBe('Nothing is overdue. **All clear.**');
});

it('says so, rather than showing nothing, when the model ends without a word', function () {
    Inky::fake(['']);
    $user = inkyUser();

    $stream = $this->actingAs($user)->post('/inky/messages', ['message' => 'Hello?'])->streamedContent();

    expect(collect(sseFrames($stream))->where(0, 'text')->map(fn ($frame) => $frame[1]['delta'])->implode(''))->toBe(__('messages.inky.empty'))
        ->and(InkyMessage::where('role', 'assistant')->sole()->content)->toBe(__('messages.inky.empty'));
});

it('is protected against forged requests, and accepts the token a page carries in its XSRF cookie', function () {
    // The framework skips this check while tests run; the panel sends the cookie's
    // token the way Inertia does, so prove that is enough when the check is on.
    $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });

    Inky::fake(['Nothing is overdue.']);
    $user = inkyUser();
    $session = ['_token' => 'a-known-session-token'];

    $page = $this->actingAs($user)->withSession($session)->get('/dashboard');
    $cookie = collect($page->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'XSRF-TOKEN');

    expect($cookie)->not->toBeNull();

    $this->actingAs($user)->withSession($session)
        ->postJson('/inky/messages', ['message' => 'Is anything overdue?'])
        ->assertStatus(419);

    $this->actingAs($user)->withSession($session)
        ->withHeader('X-XSRF-TOKEN', $cookie->getValue())
        ->post('/inky/messages', ['message' => 'Is anything overdue?'])
        ->assertOk();
});
