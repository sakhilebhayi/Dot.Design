<?php

namespace Tests\Support;

use App\Models\AiGenerationLog;
use App\Models\DesignAsset;
use App\Models\DesignProject;
use App\Models\User;

/**
 * EA-6b: the v1 mock image generator is gone, but the placeholder rows it wrote are still data in live workspaces and must
 * still be drawn and labelled honestly. This writes one exactly as that generator did (a log row and an asset with no
 * stored file whose meta says "placeholder").
 */
trait LegacyPlaceholders
{
    protected function legacyPlaceholder(User $user, ?DesignProject $project = null, string $prompt = 'a fox'): DesignAsset
    {
        $this->actingAs($user);

        $log = AiGenerationLog::create([
            'user_id' => $user->id,
            'design_project_id' => $project?->id,
            'prompt' => $prompt,
            'result_url' => 'https://placehold.co/600x400/abcdef/ffffff?text=a%20fox',
            'provider' => 'mock',
            'tokens_used' => 0,
        ]);

        return DesignAsset::create([
            'user_id' => $user->id,
            'design_project_id' => $project?->id,
            'name' => $prompt,
            'type' => 'image',
            'file_path' => $log->result_url,
            'mime_type' => 'image/svg+xml',
            'file_size' => null,
            'meta' => ['ai_generation_log_id' => $log->id, 'prompt' => $prompt, 'placeholder' => true],
        ]);
    }
}
