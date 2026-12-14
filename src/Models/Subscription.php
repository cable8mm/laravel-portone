<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Models;

use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\Exceptions\InvalidSubscriptionStatusException;
use Cable8mm\LaravelPortone\SubscriptionOperations;
use Carbon\CarbonInterface;
use DateTimeInterface;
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

    /**
     * EL-081: 현재 기간이 끝날 때 구독을 끝내도록 예약한다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function cancel(): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->cancel($this));
    }

    /**
     * EL-082: EL-081의 예약을 기간이 끝나기 전에 취소한다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function resume(): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->resume($this));
    }

    /**
     * EL-094: 구독을 바로 끝낸다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function cancelNow(): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->cancelNow($this));
    }

    /**
     * EL-095: 청구와 결제를 멈춘다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function pause(): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->pause($this));
    }

    /**
     * EL-096: EL-095를 되돌린다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function unpause(): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->unpause($this));
    }

    /**
     * EL-083: 같은 Billable 모델의 다른 ISSUED 빌링키로 다음 결제부터 이 모델의 모든 구독을 결제한다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function changeBillingKey(string $issueId): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->changeBillingKey($this, $issueId));
    }

    /**
     * EL-105: 구독 항목을 통째로 바꾼다. $items는 subscribe()의 모양이다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @param  array<array-key, mixed>  $items  상품 ID => 수량, 또는 수량 1인 상품 ID 목록
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function swap(array $items): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->swap($this, $items));
    }

    /**
     * EL-106: 한 상품의 수량을 바꾼다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function updateQuantity(string $productId, int $quantity): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->updateQuantity($this, $productId, $quantity));
    }

    /**
     * EL-107: 항목을 더한다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function addProduct(string $productId, int $quantity = 1): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->addProduct($this, $productId, $quantity));
    }

    /**
     * EL-108: 항목을 뺀다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function removeProduct(string $productId): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->removeProduct($this, $productId));
    }

    /**
     * EL-098: 쿠폰을 붙인다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function applyCoupon(Coupon $coupon): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->applyCoupon($this, $coupon));
    }

    /**
     * EL-099: 할인의 모든 적용을 뗀다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function removeCoupon(string $discountId): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->removeCoupon($this, $discountId));
    }

    /**
     * EL-109: 다음 청구일을 옮긴다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function changeBillingDate(DateTimeInterface $date): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->changeBillingDate($this, $date));
    }

    /**
     * EL-110: PortOne 청구서 메일을 켜거나 끈다. PortOne에 요청한 뒤 이 기록을 PortOne 상태로 다시 채운다(SF-20).
     *
     * @throws InvalidSubscriptionStatusException 기록 상태가 받아들이지 않을 때(요청 없음)
     */
    public function sendInvoiceEmails(bool $send): self
    {
        return $this->refreshFrom(app(SubscriptionOperations::class)->sendInvoiceEmails($this, $send));
    }

    /**
     * EL-104: 브라우저 구독 등록 SDK(requestSubscriptionRegistration)에 넘길 storeId, channelKey, subscriptionId,
     * registrationSecret을 요청 없이 돌려준다. registrationSecret은 URL이 아닌 응답 본문으로 브라우저에 전달한다.
     *
     * @return array{storeId: string, channelKey: string, subscriptionId: string, registrationSecret: string}
     *
     * @throws InvalidSubscriptionStatusException EL-103으로 만든 INCOMPLETE 기록이 아닐 때
     */
    public function registrationParameters(): array
    {
        return app(SubscriptionOperations::class)->registrationParameters($this);
    }

    private function refreshFrom(self $synced): self
    {
        $this->setRawAttributes($synced->getAttributes(), true);
        $this->unsetRelation('items');

        return $this;
    }
}
