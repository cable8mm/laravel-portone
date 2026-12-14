<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone;

/**
 * 쿠폰이 적용되는 기간(EL-100). PortOne 구독 할인의 duration이다.
 */
final class DiscountDuration
{
    /**
     * @param  string  $type  ONCE, CYCLES, FOREVER 중 하나
     * @param  int|null  $count  CYCLES의 청구 횟수
     */
    private function __construct(
        public readonly string $type,
        public readonly ?int $count = null,
    ) {}

    /**
     * 다음 청구 1회에만 적용한다.
     */
    public static function once(): self
    {
        return new self('ONCE');
    }

    /**
     * 청구 $count회에 적용한다.
     *
     * @param  int  $count  적용할 청구 횟수(1 이상)
     *
     * @throws \InvalidArgumentException $count가 1보다 작을 때
     */
    public static function cycles(int $count): self
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('A discount duration must last at least one cycle.');
        }

        return new self('CYCLES', $count);
    }

    /**
     * 구독이 끝날 때까지 적용한다.
     */
    public static function forever(): self
    {
        return new self('FOREVER');
    }

    /**
     * PortOne 요청의 duration 값.
     *
     * @return array{type: string, count?: int}
     */
    public function toPortOne(): array
    {
        return $this->count === null ? ['type' => $this->type] : ['type' => $this->type, 'count' => $this->count];
    }
}
