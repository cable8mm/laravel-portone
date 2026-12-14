<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

/**
 * 구독 항목, EL-109로 옮긴 다음 청구 시각, 또는 청구서 이메일 발송 여부가 바뀌었다.
 */
final class SubscriptionUpdated extends SubscriptionEvent {}
