<?php

namespace App\Events;

use App\Models\DesignAsset;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Dispatched whenever a new DesignAsset row is created: by a real upload
 * (AssetUploader; not for a duplicate that resolves to an existing row). The retired v1 image generator (removed in
 * EA-6b) also dispatched it for its placeholders; existing placeholder rows are still data and are still handled.
 */
class AssetUploaded
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly DesignAsset $asset) {}
}
