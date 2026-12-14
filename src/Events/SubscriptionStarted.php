<?php

declare(strict_types=1);

namespace Cable8mm\LaravelPortone\Events;

/**
 * 구독 기록이 ACTIVE로 만들어졌거나 INCOMPLETE에서 ACTIVE가 되었다.
 */
final class SubscriptionStarted extends SubscriptionEvent {}
