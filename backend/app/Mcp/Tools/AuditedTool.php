<?php

namespace App\Mcp\Tools;

use App\Models\SecurityAuditEvent;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/** Read-only tools run as the signed-in user (role + campuses from AttachAuthUser, never from arguments); each call writes one audit row (argument names only). */
abstract class AuditedTool extends Tool
{
    /** Argument names this tool declares; only these are ever logged (a client can send any other key). @var list<string> */
    protected array $args = [];

    /** @return array<string, mixed> */
    abstract protected function run(Request $request, HttpRequest $http): array;

    final public function handle(Request $request): Response
    {
        $http = request();
        $outcome = 'failure';
        $size = 0;
        try {
            $data = $this->run($request, $http);
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $size = strlen($json);
            $outcome = 'success';

            return Response::text($json);
        } finally {
            SecurityAuditEvent::append('mcp.call', $outcome, [
                'actor_type' => 'user', 'actor_id' => $http->attributes->get('auth_user')?->id,
            ], [
                'tool' => $this->name(), 'arg_keys' => implode(',', array_intersect(array_keys($request->all()), $this->args)), 'result_bytes' => $size,
            ]);
        }
    }
}
