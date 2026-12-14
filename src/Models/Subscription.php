<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * 구독 기록 Eloquent 모델. PortOne 구독 1건을 거울처럼 담으며, 한 Billable 모델이 소유한다.
 *
 * PortOne이 상태를 가진다. 패키지는 구독 동기화(SF-17)로만 거울 필드를 덮어쓰고, failed_invoice_id·failed_attempts·
 * next_retry_at만 스스로 정한다. registration_secret은 애플리케이션 키로 암호화해 저장하며 배열·JSON 변환에서 숨긴다.
 * 패키지는 구독 기록을 지우지 않는다.
 *
 * @property int $id
 * @property string $billable_type
 * @property string $billable_id
 * @property string $portone_subscription_id
 * @property string $name
 * @property string $status INCOMPLETE, ACTIVE, PAST_DUE, PAUSED, ENDED, EXPIRED 중 하나
 * @property string|null $interval PortOne 주기: <count> <unit>
 * @property CarbonInterface|null $ends_at PortOne endDate(Asia/Seoul 그날 0시)
 * @property CarbonInterface|null $next_billing_at
 * @property CarbonInterface|null $last_billed_at
 * @property bool $send_invoice_email
 * @property list<array{discountId: string, appliesTo: array<string, mixed>, duration: array<string, mixed>, status: string|null, remainingCount: int|null}> $discounts
 * @property string|null $failed_invoice_id
 * @property int $failed_attempts
 * @property CarbonInterface|null $next_retry_at
 * @property string|null $registration_secret 사전 등록 구독의 registrationSecret(평문, 저장은 암호화)
 * @property string|null $end_reason
 * @property CarbonInterface|null $ended_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 */
class Subscription extends Model
{
    protected $table = 'portone_subscriptions';

    protected $guarded = [];

    protected $hidden = ['registration_secret'];

    protected function casts(): array
    {
        return [
            'ends_at' => 'datetime',
            'next_billing_at' => 'datetime',
            'last_billed_at' => 'datetime',
            'send_invoice_email' => 'boolean',
            'discounts' => 'array',
            'failed_attempts' => 'integer',
            'next_retry_at' => 'datetime',
            'registration_secret' => 'encrypted',
            'ended_at' => 'datetime',
        ];
    }

    /**
     * 구독을 소유한 Billable 모델.
     *
     * @return MorphTo<Model, $this>
     */
    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * 지금 구독 중인 항목 기록(removed_at이 null).
     *
     * @return HasMany<SubscriptionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SubscriptionItem::class)->whereNull('removed_at')->orderBy('id');
    }

    /**
     * 구독에서 빠진 항목까지 포함한 모든 구독 항목 기록.
     *
     * @return HasMany<SubscriptionItem, $this>
     */
    public function itemHistory(): HasMany
    {
        return $this->hasMany(SubscriptionItem::class)->orderBy('id');
    }
}
