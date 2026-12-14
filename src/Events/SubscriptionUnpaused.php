<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

/**
 * PAUSED였던 구독이 ACTIVE로 돌아왔다.
 */
final class SubscriptionUnpaused extends SubscriptionEvent {}
