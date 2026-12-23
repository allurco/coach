<?php

use App\Agent\Agents\CoachAgent;
use App\Agent\Filament\Pages\Coach;
use App\Agent\Models\AgentConversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\AiManager;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Livewire\Livewire;

it('persists and replays conversations through laravel/ai v1 DatabaseConversationStore', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    /** @var ConversationStore $store */
    $store = resolve(ConversationStore::class);

    $conversationId = $store->storeConversation(
        $user->getMorphClass(),
        $user->getKey(),
        'Budget check-in',
    );

    $store->storeUserMessage(
        $conversationId,
        $user->getMorphClass(),
        $user->getKey(),
        CoachAgent::class,
        new UserMessage('How is my budget looking?'),
    );

    $coach = (new CoachAgent)->continue($conversationId, as: $user);
    $prompt = new AgentPrompt(
        agent: $coach,
        prompt: 'How is my budget looking?',
        attachments: [],
        provider: app(AiManager::class)->textProvider('gemini'),
        model: 'gemini-2.5-pro',
    );
    $response = new AgentResponse(
        invocationId: (string) Str::uuid7(),
        text: 'You have R$ 500 remaining this month.',
        usage: new TextUsage(10, 12),
        meta: new Meta('gemini', 'gemini-2.5-pro'),
    );

    $store->storeAssistantMessage(
        $conversationId,
        $user->getMorphClass(),
        $user->getKey(),
        $prompt,
        $response,
    );

    expect($store->conversationBelongsTo($conversationId, $user->getMorphClass(), $user->getKey()))->toBeTrue();

    $messages = $store->getLatestConversationMessages($conversationId, 10);

    expect($messages)->toHaveCount(2)
        ->and($messages[0]->content)->toBe('How is my budget looking?')
        ->and($messages[1]->content)->toBe('You have R$ 500 remaining this month.');
});

it('isolates v1 conversations across tenants in AgentConversation scope and Coach::loadConversation', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    /** @var ConversationStore $store */
    $store = resolve(ConversationStore::class);

    $aliceConv = $store->storeConversation($alice->getMorphClass(), $alice->getKey(), 'Alice thread');
    $bobConv = $store->storeConversation($bob->getMorphClass(), $bob->getKey(), 'Bob private thread');

    $store->storeUserMessage($aliceConv, $alice->getMorphClass(), $alice->getKey(), CoachAgent::class, new UserMessage('Alice note'));
    $store->storeUserMessage($bobConv, $bob->getMorphClass(), $bob->getKey(), CoachAgent::class, new UserMessage('Bob secret'));

    $this->actingAs($alice);

    expect(AgentConversation::pluck('id')->all())->toBe([$aliceConv])
        ->and(AgentConversation::first()->user->id)->toBe($alice->id);

    $blocked = Livewire::test(Coach::class)->call('loadConversation', $bobConv);
    expect($blocked->get('conversationId'))->toBeNull()
        ->and($blocked->get('messages'))->toBe([]);

    $allowed = Livewire::test(Coach::class)->call('loadConversation', $aliceConv);
    expect($allowed->get('conversationId'))->toBe($aliceConv)
        ->and($allowed->get('messages'))->toHaveCount(1)
        ->and($allowed->get('messages')[0]['content'])->toBe('Alice note');
});

it('resolves the conversation participant in CoachAgent even when unauthenticated', function () {
    $user = User::factory()->create(['name' => 'Maria Test']);
    auth()->logout();

    $coach = (new CoachAgent)->forUser($user);

    expect((string) $coach->instructions())->not->toBeEmpty();
});

it('supports CoachAgent::fake() with forUser and continue across turns', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    CoachAgent::fake([
        'First reply',
        'Second reply',
    ]);

    $first = (new CoachAgent)->forUser($user)->prompt('Hello');
    expect($first->text)->toBe('First reply')
        ->and($first->conversationId)->not->toBeNull();

    $second = (new CoachAgent)->continue($first->conversationId, as: $user)->prompt('Follow-up');
    expect($second->text)->toBe('Second reply');

    CoachAgent::assertPrompted('Hello');
    CoachAgent::assertPrompted('Follow-up');
});

it('migrates legacy v0.6 conversation rows to v1 schema without losing assistant replay history', function () {
    $user = User::factory()->create();
    $migration = require database_path('migrations/2026_12_22_212608_upgrade_agent_conversations_for_laravel_ai_v1.php');

    // Roll back to the v0.6 schema, seed legacy rows, and migrate forward.
    $migration->down();

    expect(Schema::hasColumn('agent_conversations', 'user_id'))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversation_messages', 'tool_calls'))->toBeTrue();

    $convId = (string) Str::uuid7();
    DB::table('agent_conversations')->insert([
        'id' => $convId,
        'user_id' => $user->id,
        'title' => 'Legacy thread',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('agent_conversation_messages')->insert([
        [
            'id' => (string) Str::uuid7(),
            'conversation_id' => $convId,
            'user_id' => $user->id,
            'agent' => CoachAgent::class,
            'role' => 'user',
            'content' => 'Legacy user message',
            'attachments' => '[]',
            'tool_calls' => '[]',
            'tool_results' => '[]',
            'usage' => '[]',
            'meta' => '[]',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'id' => (string) Str::uuid7(),
            'conversation_id' => $convId,
            'user_id' => $user->id,
            'agent' => CoachAgent::class,
            'role' => 'assistant',
            'content' => 'Legacy assistant answer',
            'attachments' => '[]',
            'tool_calls' => '[]',
            'tool_results' => '[]',
            'usage' => '[]',
            'meta' => '[]',
            'created_at' => now()->addSecond(),
            'updated_at' => now()->addSecond(),
        ],
    ]);

    $migration->up();

    expect(Schema::hasColumns('agent_conversations', ['participant_type', 'participant_id', 'goal_id']))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversations', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumns('agent_conversation_messages', ['participant_type', 'participant_id', 'steps', 'status', 'content_html']))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversation_messages', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumn('agent_conversation_messages', 'tool_calls'))->toBeFalse()
        ->and(Schema::hasColumn('agent_conversation_messages', 'tool_results'))->toBeFalse();

    /** @var ConversationStore $store */
    $store = resolve(ConversationStore::class);

    expect($store->conversationBelongsTo($convId, $user->getMorphClass(), $user->getKey()))->toBeTrue();

    $replayed = $store->getLatestConversationMessages($convId, 10);

    expect($replayed)->toHaveCount(2)
        ->and($replayed[0]->content)->toBe('Legacy user message')
        ->and($replayed[1]->content)->toBe('Legacy assistant answer');
});
