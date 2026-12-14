<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 구독 항목 기록 Eloquent 모델. PortOne 구독 항목 1건(상품과 수량)을 거울처럼 담는다.
 *
 * @property int $id
 * @property int $subscription_id
 * @property string $product_id
 * @property int $quantity
 */
class SubscriptionItem extends Model
{
    protected $table = 'portone_subscription_items';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    /**
     * 이 항목이 속한 구독 기록.
     *
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
