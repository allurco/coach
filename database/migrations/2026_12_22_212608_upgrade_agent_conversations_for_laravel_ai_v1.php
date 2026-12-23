<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $userMorphClass = (new User)->getMorphClass();

        // 1. agent_conversations: user_id -> polymorphic participant_type + participant_id
        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->string('participant_type')->nullable()->after('id');
            $table->unsignedBigInteger('participant_id')->nullable()->after('participant_type');
        });

        DB::table('agent_conversations')
            ->whereNotNull('user_id')
            ->update([
                'participant_type' => $userMorphClass,
                'participant_id' => DB::raw('user_id'),
            ]);

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'updated_at']);
            $table->dropColumn('user_id');
        });

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->index(['participant_type', 'participant_id', 'updated_at'], 'participant_updated_at_index');
        });

        // 2. agent_conversation_messages: user_id -> participant_*, tool_calls/tool_results -> steps + status
        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->string('participant_type')->nullable()->after('conversation_id');
            $table->unsignedBigInteger('participant_id')->nullable()->after('participant_type');
            $table->longText('steps')->nullable()->after('attachments');
            $table->string('status', 25)->default('completed')->after('meta');
        });

        DB::table('agent_conversation_messages')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($userMorphClass) {
                foreach ($rows as $row) {
                    $steps = $row->role === 'assistant'
                        ? json_encode([[
                            'content' => (string) $row->content,
                            'tool_calls' => [],
                            'reasoning' => '',
                            'replay_blocks' => [],
                            'provider_tool_calls' => [],
                        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : '[]';

                    DB::table('agent_conversation_messages')
                        ->where('id', $row->id)
                        ->update([
                            'participant_type' => $row->user_id !== null ? $userMorphClass : null,
                            'participant_id' => $row->user_id,
                            'steps' => $steps,
                            'status' => 'completed',
                        ]);
                }
            });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropIndex('conversation_index');
            $table->dropIndex(['user_id']);
            $table->dropColumn(['user_id', 'tool_calls', 'tool_results']);
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'participant_type', 'participant_id', 'updated_at'], 'conversation_index');
            $table->index(['participant_type', 'participant_id', 'agent'], 'participant_index');
        });
    }

    public function down(): void
    {
        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('conversation_id');
            $table->text('tool_calls')->nullable()->after('attachments');
            $table->text('tool_results')->nullable()->after('tool_calls');
        });

        DB::table('agent_conversation_messages')->update([
            'user_id' => DB::raw('participant_id'),
            'tool_calls' => '[]',
            'tool_results' => '[]',
        ]);

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->dropIndex('conversation_index');
            $table->dropIndex('participant_index');
            $table->dropColumn(['participant_type', 'participant_id', 'steps', 'status']);
        });

        Schema::table('agent_conversation_messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'user_id', 'updated_at'], 'conversation_index');
            $table->index(['user_id']);
        });

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id');
        });

        DB::table('agent_conversations')->update([
            'user_id' => DB::raw('participant_id'),
        ]);

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->dropIndex('participant_updated_at_index');
            $table->dropColumn(['participant_type', 'participant_id']);
        });

        Schema::table('agent_conversations', function (Blueprint $table) {
            $table->index(['user_id', 'updated_at']);
        });
    }
};
