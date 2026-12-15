<?php

namespace App\Mcp\Tools;

use App\Models\SecurityAuditEvent;
use App\Services\StaffReads\ReadOperation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchema as Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
final class AuditedTool extends Tool
{
    public function __construct(string $id, private readonly ReadOperation $operation, string $title, string $description)
    {
        $this->name = $id;
        $this->title = $title;
        $this->description = $description;
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->operation->input($schema);
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return $this->operation->output($schema);
    }

    public function toArray(): array
    {
        $descriptor = parent::toArray();
        $descriptor['inputSchema']['additionalProperties'] = false;

        return $descriptor;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $start = hrtime(true);
        $http = request();
        $outcome = 'failure';
        $reason = 'read_failed';
        $size = 0;
        $keys = [];
        try {
            $input = Schema::object($this->schema(...));
            $keys = array_keys((array) ($input->toArray()['properties'] ?? []));
            try {
                // Validator returns only declared keys. Dropping a filter would answer a broader question.
                if (array_diff(array_keys($request->all()), $keys) !== []) {
                    throw ValidationException::withMessages(['arguments' => 'Unsupported condition']);
                }
                // JSON Schema excludes booleans and numeric strings even when PHP can cast them.
                $rules = Schema::rules($input);
                foreach ($rules as $key => $constraints) {
                    $rules[$key] = array_map(static fn ($rule) => $rule === 'integer' ? 'integer:strict' : $rule, $constraints);
                }
                $args = $request->validate($rules);
            } catch (ValidationException) {
                $reason = 'invalid_input';

                return Response::error('查詢條件不符合工具的欄位或範圍。請先釐清條件，不要省略條件改查全部。');
            }
            $data = $this->operation->read($http, $args);
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $result = Response::make(Response::text($json))->withStructuredContent($data);
            $size = strlen($json);
            $outcome = 'success';
            $reason = 'ok';

            return $result;
        } catch (\Throwable) {
            // A transport-level error or an empty success would both hide an unavailable business source.
            return Response::error('暫時無法查詢，請稍後再試，或回到 AllTrue 原畫面確認。');
        } finally {
            SecurityAuditEvent::append('mcp.call', $outcome, [
                'actor_type' => 'user', 'actor_id' => $http->attributes->get('auth_user')?->id,
                'correlation_id' => $http->attributes->get('request_id'),
            ], [
                'duration_ms' => (int) ceil((hrtime(true) - $start) / 1_000_000), 'reason_code' => $reason,
                'tool' => $this->name(), 'arg_keys' => implode(',', array_intersect(array_keys($request->all()), $keys)), 'result_bytes' => $size,
            ]);
        }
    }
}
