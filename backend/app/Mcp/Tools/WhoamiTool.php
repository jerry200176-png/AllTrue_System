<?php

namespace App\Mcp\Tools;

use App\Models\Campus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('whoami')]
#[Description('使用者自己的角色，以及可以看的分校（編號與名稱）。')]
#[IsReadOnly]
class WhoamiTool extends AuditedTool
{
    protected function run(Request $request, HttpRequest $http): array
    {
        $role = (string) $http->attributes->get('auth_role');
        $campuses = Campus::query()->when($role !== 'super_admin', fn ($q) => $q->whereIn('id', (array) $http->attributes->get('auth_campus_ids', [])))
            ->orderBy('id')->get(['id', 'name']);

        return ['role' => $role, 'all_campuses' => $role === 'super_admin',
            'campuses' => $campuses->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->all()];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
