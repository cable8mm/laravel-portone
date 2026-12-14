<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

/**
 * 구독의 ends_at이 취소되어 구독이 계속된다.
 */
final class SubscriptionResumed extends SubscriptionEvent {}
