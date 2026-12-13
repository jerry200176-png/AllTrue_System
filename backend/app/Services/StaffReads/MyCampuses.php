<?php

namespace App\Services\StaffReads;

use App\Models\Campus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;

final class MyCampuses implements ReadOperation
{
    public function read(Request $actor, array $input): array
    {
        $role = (string) $actor->attributes->get('auth_role');
        $campuses = Campus::query()->when($role !== 'super_admin', fn ($q) => $q->whereIn('id', (array) $actor->attributes->get('auth_campus_ids', [])))
            ->orderBy('id')->get(['id', 'name']);

        return ['role' => $role, 'all_campuses' => $role === 'super_admin',
            'campuses' => $campuses->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name])->all()];
    }

    public function input(JsonSchema $schema): array
    {
        return [];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'role' => $schema->string()->required(),
            'all_campuses' => $schema->boolean()->required(),
            'campuses' => $schema->array()->items($schema->object([
                'id' => $schema->integer()->required(),
                'name' => $schema->string()->required(),
            ])->withoutAdditionalProperties())->required(),
        ];
    }
}
