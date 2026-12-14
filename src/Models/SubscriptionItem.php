<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 구독 항목 기록 Eloquent 모델. PortOne 구독 항목 1건(상품과 수량)을 거울처럼 담는다.
 *
 * removed_at이 null이면 지금 구독 중인 항목이고, 값이 있으면 그 시각에 PortOne 구독에서 빠진 항목이다.
 * 패키지는 구독 항목 기록을 지우지 않는다(FR-144).
 *
 * @property int $id
 * @property int $subscription_id
 * @property string $product_id
 * @property int $quantity
 * @property CarbonInterface|null $removed_at
 */
class SubscriptionItem extends Model
{
    protected $table = 'portone_subscription_items';

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'removed_at' => 'datetime'];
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
