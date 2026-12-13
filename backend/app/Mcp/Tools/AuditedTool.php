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

    public function handle(Request $request): Response|ResponseFactory
    {
        $http = request();
        $outcome = 'failure';
        $size = 0;
        $keys = [];
        try {
            $input = Schema::object($this->schema(...));
            $keys = array_keys((array) ($input->toArray()['properties'] ?? []));
            try {
                // JSON Schema excludes booleans and numeric strings even when PHP can cast them.
                $rules = Schema::rules($input);
                foreach ($rules as $key => $constraints) {
                    $rules[$key] = array_map(static fn ($rule) => $rule === 'integer' ? 'integer:strict' : $rule, $constraints);
                }
                $args = $request->validate($rules);
            } catch (ValidationException) {
                return Response::error('請依工具的欄位與範圍修正輸入後再查詢。');
            }
            $data = $this->operation->read($http, $args);
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $result = Response::make(Response::text($json))->withStructuredContent($data);
            $size = strlen($json);
            $outcome = 'success';

            return $result;
        } finally {
            SecurityAuditEvent::append('mcp.call', $outcome, [
                'actor_type' => 'user', 'actor_id' => $http->attributes->get('auth_user')?->id,
            ], [
                'tool' => $this->name(), 'arg_keys' => implode(',', array_intersect(array_keys($request->all()), $keys)), 'result_bytes' => $size,
            ]);
        }
    }
}
