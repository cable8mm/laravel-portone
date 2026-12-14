<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

/**
 * 구독에 붙일 할인 1건(EL-115). PortOne 구독 할인 ID, 적용 기간, 적용 상품으로 이루어진다.
 *
 * 상품 ID 목록이 null이면 구독 전체에 적용하고, 목록이면 그 상품들에만 적용한다.
 */
final class Coupon
{
    /**
     * @param  string  $discountId  PortOne 구독 할인 ID(애플리케이션이 쿠폰 코드로 쓰는 값)
     * @param  DiscountDuration  $duration  적용 기간
     * @param  list<string>|null  $productIds  적용할 상품 ID 목록, null이면 구독 전체
     *
     * @throws \InvalidArgumentException 할인 ID가 비었을 때
     */
    public function __construct(
        public readonly string $discountId,
        public readonly DiscountDuration $duration,
        public readonly ?array $productIds = null,
    ) {
        if ($discountId === '') {
            throw new \InvalidArgumentException('A coupon must name a discount.');
        }
    }

    /**
     * PortOne 요청의 할인 적용 값(discountId, appliesTo, duration).
     *
     * @return array{discountId: string, appliesTo: array{type: string, productIds?: list<string>}, duration: array{type: string, count?: int}}
     */
    public function toPortOne(): array
    {
        return [
            'discountId' => $this->discountId,
            'appliesTo' => $this->productIds === null ? ['type' => 'SUBSCRIPTION'] : ['type' => 'PRODUCTS', 'productIds' => $this->productIds],
            'duration' => $this->duration->toPortOne(),
        ];
    }
}
