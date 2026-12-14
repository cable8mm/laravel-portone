<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Exceptions;

use RuntimeException;
use Throwable;

/**
 * 쿠폰의 PortOne 구독 할인이 없거나, 보관되었거나, 사용 기한(redeemBy)이 지났을 때 발생하는 예외(ERR-030).
 *
 * 그 쿠폰을 쓰는 요청을 보내지 않고 기록을 바꾸지 않는다.
 */
class InvalidCouponException extends RuntimeException
{
    /**
     * @param  string  $discountId  거절한 쿠폰의 할인 ID
     * @param  string  $message  예외 메시지
     * @param  Throwable|null  $previous  할인이 없다고 답한 PortOne 예외
     */
    public function __construct(
        private readonly string $discountId,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * 거절한 쿠폰의 할인 ID를 반환한다.
     */
    public function discountId(): string
    {
        return $this->discountId;
    }
}
