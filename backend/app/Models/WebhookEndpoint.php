<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Services\WebhookService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class WebhookEndpoint extends Model
{
    use BelongsToOrganization;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected static function booted(): void
    {
        $forget = fn (WebhookEndpoint $e) => Cache::forget(WebhookService::cacheKey($e->organization_id));
        static::saved($forget);
        static::deleted($forget);
    }

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean'];
    }

    public function deliveries()
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
