<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Migrations\AiMigration;

return new class extends AiMigration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $table = config('ai.conversations.tables.messages', 'agent_conversation_messages');

        Schema::connection($this->getConnection())->table($table, function (Blueprint $blueprint) {
            $blueprint->longText('steps')->nullable();
            $blueprint->string('status', 25)->default(MessageStatus::Completed->value);
        });

        $this->query($table)->where('role', 'user')->update(['steps' => '[]']);

        $this->query($table)
            ->select('conversation_id')
            ->distinct()
            ->orderBy('conversation_id')
            ->chunk(100, function (Collection $conversations) use ($table) {
                foreach ($conversations as $conversation) {
                    $this->backfill($table, $conversation->conversation_id);
                }
            });

        Schema::connection($this->getConnection())->table($table, function (Blueprint $blueprint) {
            $blueprint->longText('steps')->nullable(false)->change();
            $blueprint->dropColumn(['tool_calls', 'tool_results', 'approval_state']);
            $blueprint->dropIndex('participant_index');
            $blueprint->index(['participant_type', 'participant_id', 'agent'], 'participant_index');
        });
    }

    /**
     * Reverse the migrations.
     *
     * The laravel/ai 1.0 upgrade guide publishes this change without a down().
     * Rolling it back restores the columns and index that up() removed so the
     * migration can run again.
     */
    public function down(): void
    {
        $table = config('ai.conversations.tables.messages', 'agent_conversation_messages');

        Schema::connection($this->getConnection())->table($table, function (Blueprint $blueprint) {
            $blueprint->text('tool_calls')->nullable();
            $blueprint->text('tool_results')->nullable();
            $blueprint->text('approval_state')->nullable();
        });

        $this->restoreLegacyColumns($table);

        Schema::connection($this->getConnection())->table($table, function (Blueprint $blueprint) {
            $blueprint->text('tool_calls')->nullable(false)->change();
            $blueprint->text('tool_results')->nullable(false)->change();
            $blueprint->dropColumn(['steps', 'status']);
            $blueprint->dropIndex('participant_index');
            $blueprint->index(['participant_type', 'participant_id'], 'participant_index');
        });
    }

    /**
     * Put tool calls and results back from the steps JSON before those columns become required again.
     */
    protected function restoreLegacyColumns(string $table): void
    {
        $this->query($table)
            ->orderBy('id')
            ->chunkById(100, function (Collection $rows) use ($table): void {
                foreach ($rows as $row) {
                    [$calls, $results] = $this->legacyToolPayload($row->steps ?? null);

                    $this->query($table)->where('id', $row->id)->update([
                        'tool_calls' => json_encode($calls),
                        'tool_results' => json_encode($results),
                    ]);
                }
            });

        $this->query($table)->whereNull('tool_calls')->update(['tool_calls' => '[]']);
        $this->query($table)->whereNull('tool_results')->update(['tool_results' => '[]']);
    }

    /**
     * Split a stored steps payload into the tool_calls and tool_results columns up() removed.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    protected function legacyToolPayload(?string $stepsJson): array
    {
        $calls = [];
        $results = [];

        foreach ($this->decoded($stepsJson) as $step) {
            if (! is_array($step)) {
                continue;
            }

            foreach ($step['tool_calls'] ?? [] as $call) {
                if (! is_array($call)) {
                    continue;
                }

                $result = ['id' => $call['id'] ?? null];
                $hasResult = false;

                foreach (['result', 'denied', 'failed'] as $key) {
                    if (! array_key_exists($key, $call)) {
                        continue;
                    }

                    $result[$key] = $call[$key];
                    unset($call[$key]);
                    $hasResult = true;
                }

                if ($hasResult && ($result['id'] ?? null) !== null) {
                    $results[] = $result;
                }

                $calls[] = $call;
            }
        }

        return [$calls, $results];
    }

    /**
     * Rewrite one conversation's assistant rows as steps, each result landing on the call that made it.
     */
    protected function backfill(string $table, string $conversationId): void
    {
        $rows = $this->query($table)
            ->where('conversation_id', $conversationId)
            ->where('role', 'assistant')
            ->orderBy('id')
            ->get();

        // A result was recorded on the row of the request that produced it, which may be a later row than its call...
        $results = $rows->flatMap(fn (object $row) => $this->decoded($row->tool_results))->keyBy('id');

        foreach ($rows as $row) {
            $meta = $this->decoded($row->meta);

            $calls = collect($this->decoded($row->tool_calls))
                ->filter(fn (array $call) => $results->has($call['id'] ?? ''))
                ->map(fn (array $call) => [
                    ...$call,
                    'result' => $results[$call['id']]['result'] ?? null,
                    ...array_filter([
                        'denied' => $results[$call['id']]['denied'] ?? false,
                        'failed' => $results[$call['id']]['failed'] ?? false,
                    ]),
                ])
                ->values()
                ->all();

            $content = (string) $row->content;

            $steps = $calls !== [] && $content !== ''
                ? [$this->step('', $calls), $this->step($content, [], $meta['reasoning'] ?? '')]
                : [$this->step($content, $calls, $meta['reasoning'] ?? '')];

            unset($meta['provider_steps'], $meta['provider_content_blocks'], $meta['reasoning']);

            $this->query($table)->where('id', $row->id)->update([
                'steps' => json_encode($steps),
                'meta' => json_encode($meta),
            ]);
        }
    }

    /**
     * Build a conversation step from its content, tool calls, and reasoning.
     *
     * @param  list<array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    protected function step(string $content, array $calls = [], string $reasoning = ''): array
    {
        return [
            'content' => $content,
            'tool_calls' => $calls,
            'reasoning' => $reasoning,
            'replay_blocks' => [],
            'provider_tool_calls' => [],
        ];
    }

    /**
     * Decode a JSON value into an array, returning an empty array for invalid or empty input.
     *
     * @return array<string, mixed>
     */
    protected function decoded(?string $json): array
    {
        return is_array($decoded = json_decode($json ?? '', true)) ? $decoded : [];
    }

    /**
     * Create a query builder for the conversation messages table.
     */
    protected function query(string $table): Builder
    {
        return DB::connection($this->getConnection())->table($table);
    }
};
