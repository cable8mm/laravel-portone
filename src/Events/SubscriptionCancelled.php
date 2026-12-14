<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

/**
 * 구독의 ends_at이 정해졌다(그날 구독이 끝난다).
 */
final class SubscriptionCancelled extends SubscriptionEvent {}
