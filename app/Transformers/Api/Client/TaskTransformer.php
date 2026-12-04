<?php

namespace Pterodactyl\Transformers\Api\Client;

use Pterodactyl\Models\Task;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;

class TaskTransformer extends BaseClientTransformer
{
    public function getResourceName(): string
    {
        return Task::RESOURCE_NAME;
    }

    /**
     * Transforms a schedule's task into a client viewable format.
     */
    public function transform(Task $model): array
    {
        return [
            'id' => $model->id,
            'sequence_id' => $model->sequence_id,
            'action' => $model->action,
            // A command task's payload is a console command, which can carry a password
            // (an RCON or an op command, say), so a read-only OAuth token is withheld it
            // the way it is withheld the console itself.
            'payload' => $model->action === Task::ACTION_COMMAND && OAuthScopeAcl::withholdsServerSecrets()
                ? '[hidden]'
                : $model->payload,
            'time_offset' => $model->time_offset,
            'is_queued' => $model->is_queued,
            'continue_on_failure' => $model->continue_on_failure,
            'created_at' => $model->created_at->toAtomString(),
            'updated_at' => $model->updated_at->toAtomString(),
        ];
    }
}
