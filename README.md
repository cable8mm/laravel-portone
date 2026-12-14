# Laravel PortOne

[![CI](https://github.com/cable8mm/laravel-portone/actions/workflows/ci.yml/badge.svg)](https://github.com/cable8mm/laravel-portone/actions/workflows/ci.yml)
[![update-changelog](https://github.com/cable8mm/laravel-portone/actions/workflows/update-changelog.yml/badge.svg)](https://github.com/cable8mm/laravel-portone/actions/workflows/update-changelog.yml)
[![apidoc-to-github-pages](https://github.com/cable8mm/laravel-portone/actions/workflows/apidoc-to-github-page.yml/badge.svg)](https://github.com/cable8mm/laravel-portone/actions/workflows/apidoc-to-github-page.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/cable8mm/laravel-portone.svg)](https://packagist.org/packages/cable8mm/laravel-portone)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/cable8mm/laravel-portone.svg)](https://packagist.org/packages/cable8mm/laravel-portone)
[![License](https://img.shields.io/github/license/cable8mm/laravel-portone.svg)](https://github.com/cable8mm/laravel-portone/blob/main/LICENSE)

한국의 PG사 **포트원(PortOne) V2 단건 결제, 빌링키 결제와 구독**을 위한 Laravel 패키지입니다.
Laravel Cashier 스타일의 인터페이스로 어떤 Eloquent 모델에도 결제 기능을 붙일 수 있습니다.

> 포트원 관리자 콘솔에서 발급받은 **API Secret / Store ID / Channel Key / Webhook Secret**이 필요합니다.
> 빌링키 결제와 구독에는 빌링키 발급이 가능한 채널의 Channel Key가 필요합니다.

## 주요 기능

- `Billable` 트레이트로 어떤 모델에도 결제 기능 추가
- 결제 사전 생성 (`PENDING`), 브라우저 결제 후 검증·확정 (`PAID`), 웹훅용 결제 ID만으로 확정
- 실결제액이 준비 금액과 다르면 PortOne 결제를 자동 전액 취소 (`AMOUNT_MISMATCH_CANCELLED`)
- 주문처럼 한 번만 결제되는 모델은 두 번째로 결제된 건을 자동 전액 취소 (`DUPLICATE_CANCELLED`)
- 전액 / 부분 환불 (`PARTIALLY_CANCELLED` / `CANCELLED`), 콘솔 환불은 취소 웹훅·`syncByPaymentId()`로 레코드에 반영
- 모델별 결제 내역 조회, PortOne 영수증 URL 저장 (`receipt_url`)
- 빌링키 발급·확인·삭제와 빌링키로 바로 결제 (`prepareBillingKey()`·`completeBillingKey()`·`chargeBillingKey()`·`deleteBillingKey()`), 빌링키는 암호화해 저장
- PortOne 구독 (`subscribe()`·`preRegister()`): 상품·수량 변경, 할인(쿠폰), 일시정지·해지·재개, 결제 카드 변경, 실패한 청구서 재시도·만료, 구독 이벤트, 상품·할인·청구서 이메일 템플릿 관리 (`SubscriptionCatalog`, v0.9.0)
- 포트원 웹훅을 Laravel 이벤트로 수신 (`WebhookReceived`), 받은 웹훅을 `portone_webhooks`에 기록하고 같은 `webhook-id`는 한 번만 처리
- 결제 상태가 바뀔 때마다 무엇이 바꿨든 한 번만 발송되는 결제 이벤트 (`PaymentCompleted`·`PaymentPartiallyRefunded`·`PaymentRefunded`·`PaymentAmountMismatched`·`PaymentDuplicated`·`PaymentExpired`), 빌링키 이벤트 (`BillingKeyIssued`·`BillingKeyDeleted`)
- 버려진 결제 대기 건을 PortOne에 확인해 만료(`EXPIRED`)하고 결과를 이벤트로 알림, 보관 기간 뒤 정리
- 테스트용 가짜 게이트웨이(`FakePaymentGateway`)와 서명된 웹훅 도우미, 로컬 웹훅 재전송 명령(`portone:webhook-replay`)
- 수정 가능한 체크아웃·빌링키 등록 출발 파일(뷰·스크립트·컨트롤러·라우트) 발행 (빌링키 등록 화면은 v0.8.0)
- Laravel React 스타터 킷용 Inertia React 체크아웃·빌링키 등록 출발 파일(TSX 페이지·컨트롤러·라우트) 발행 (`portone-stubs-react`, v0.7.2, 빌링키 등록 페이지는 v0.8.0)
- 출발 파일의 결제·카드 등록 화면에서 카드와 간편결제(`EASY_PAY`)를 설정으로 고르기 ([결제 수단](#3-결제-수단), v0.10.0)

## 요구 사항

- PHP `^8.2`
- Laravel 컴포넌트(`illuminate/*`) `^12.0 || ^13.0`
- `cable8mm/portone-php: ^0.12.0` (모든 PortOne API 호출은 이 클라이언트를 통합니다)
- 구독: 웹훅 버전 `2024-04-25`, 원자적 잠금(`Cache::lock`)을 지원하는 기본 캐시 저장소, 큐 워커·스케줄러([구독](#구독))
- 프론트엔드 결제창: 애플리케이션에서 `@portone/browser-sdk` 설치 필요 (패키지가 대신 설치하지 않습니다)

## 설치

```bash
composer require cable8mm/laravel-portone
```

서비스 프로바이더는 자동 등록됩니다 (`composer.json`의 `extra.laravel.providers`).

## 설정

### 1. 환경 변수

`.env`에 아래 값을 설정합니다.

```dotenv
PORTONE_API_SECRET=
PORTONE_WEBHOOK_SECRET=
PORTONE_BASE_URL=
PORTONE_WEBHOOK_PATH=
PORTONE_STORE_ID=
PORTONE_CHANNEL_KEY=
PORTONE_BILLING_CHANNEL_KEY=
PORTONE_PENDING_EXPIRE_AFTER=
PORTONE_EXPIRED_RETENTION_DAYS=
PORTONE_WEBHOOK_RETENTION_DAYS=
PORTONE_AMOUNT_MISMATCH_CANCEL_REASON=
PORTONE_DUPLICATE_CANCEL_REASON=
PORTONE_SUBSCRIPTION_RETRY_AFTER=
```

| 변수                                    | 설명                                                                                                       | 기본값                         |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------- | ------------------------------ |
| `PORTONE_API_SECRET`                    | 포트원 API Secret (결제 조회·취소용)                                                                       | 없음 (필수)                    |
| `PORTONE_WEBHOOK_SECRET`                | 포트원 웹훅 Secret (웹훅 검증용)                                                                           | 없음 (필수)                    |
| `PORTONE_BASE_URL`                      | PortOne API 주소 재정의 (비우면 PortOne 기본값 사용)                                                       | 없음                           |
| `PORTONE_WEBHOOK_PATH`                  | 웹훅 수신 경로                                                                                             | `portone/webhook`              |
| `PORTONE_STORE_ID`                      | 포트원 상점 ID (브라우저 결제창용)                                                                         | 없음 (필수)                    |
| `PORTONE_CHANNEL_KEY`                   | 포트원 채널 키 (브라우저 결제창용)                                                                         | 없음 (필수)                    |
| `PORTONE_BILLING_CHANNEL_KEY`           | 빌링키 발급이 가능한 포트원 채널 키 (빌링키 등록 스텁, 구독 사전 등록용)                                   | 없음 (위 기능을 쓸 때 필수)    |
| `PORTONE_PENDING_EXPIRE_AFTER`          | 이 시간(분)보다 오래된 `PENDING` 결제를 만료 검사                                                          | `1440` (24시간)                |
| `PORTONE_EXPIRED_RETENTION_DAYS`        | `EXPIRED` 결제를 지우기 전까지 보관할 일수                                                                 | `90`                           |
| `PORTONE_WEBHOOK_RETENTION_DAYS`        | 처리된 웹훅 기록을 지우기 전까지 보관할 일수                                                               | `90`                           |
| `PORTONE_AMOUNT_MISMATCH_CANCEL_REASON` | 금액 불일치 자동 취소 때 PortOne에 보낼 취소 사유                                                          | `결제 금액 불일치로 자동 취소` |
| `PORTONE_DUPLICATE_CANCEL_REASON`       | 중복 결제 자동 취소 때 PortOne에 보낼 취소 사유                                                            | `중복 결제로 자동 취소`        |
| `PORTONE_SUBSCRIPTION_RETRY_AFTER`      | 실패한 구독 청구서를 다시 결제하기까지 기다릴 일수, 재시도마다 쉼표로 구분 (마지막 재시도도 실패하면 만료) | `1,3,5`                        |

### 2. 설정 / 마이그레이션 발행

```bash
php artisan vendor:publish --tag=portone-config
php artisan vendor:publish --tag=portone-migrations
php artisan migrate
```

발행되는 설정 파일: `config/portone.php`

생성되는 테이블:

- `portone_customers`: Billable 모델별 `customer_id` 1건 저장 (구독이 결제하는 빌링키 `subscription_billing_key_id`)
- `portone_payments`: 결제 기록 (`payment_id` 전역 유니크, 영수증 URL `receipt_url`, 빌링키 결제면 `billing_key_id`, 구독 청구서 결제면 `subscription_id`·`for_subscription`)
- `portone_webhooks`: 받은 웹훅 기록 (`webhook_id` 유니크, [웹훅 기록](#웹훅-기록))
- `portone_billing_keys`: 빌링키 발급 기록 (`issue_id` 유니크, [빌링키 결제](#빌링키-결제))
- `portone_subscriptions`·`portone_subscription_items`: PortOne 구독과 구독 항목의 기록 ([구독](#구독))

이미 설치한 앱을 새 버전으로 올릴 때는 [업그레이드](#업그레이드)를 보세요.

### 3. 결제 수단

출발 파일의 체크아웃 화면과 빌링키 등록 화면은 `config/portone.php`의 `pay_methods` 항목마다 버튼을 하나씩 보여 줍니다(v0.10.0).
환경 변수는 없으므로 설정 파일에서 바꿉니다.

```php
// config/portone.php
'pay_methods' => ['CARD', 'EASY_PAY:KAKAOPAY'],
'easy_pay_available_pay_methods' => [],
```

| 설정 키                          | 값                                                                                                                                 | 기본값     |
| -------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| `pay_methods`                    | `CARD`, `EASY_PAY`, `EASY_PAY:<provider>`. `<provider>`는 브라우저 SDK의 `EasyPayProvider` 값(`KAKAOPAY`·`NAVERPAY`·`PAYCO` 등)    | `['CARD']` |
| `easy_pay_available_pay_methods` | 비어 있지 않으면 간편결제 항목에 `easyPay.availablePayMethods`로 그대로 전달 (예: `['CARD']`). 적용 여부는 PG 채널에 달려 있습니다 | `[]`       |

- `prepare` 액션은 요청의 `payMethod`가 `pay_methods`에 있는 항목일 때만 받고, 그 밖의 값은 `422`(`error`)로 거절하며 기록을 만들지 않습니다.
- 항목이 둘 이상이면 버튼에 항목 이름이 붙습니다(`Start payment (EASY_PAY:KAKAOPAY)`). 문구는 발행된 뷰·페이지에서 바꾸세요.
- 패키지는 값을 브라우저 SDK에 넘기기만 합니다. **간편결제를 쓸 수 있는지, 어느 provider가 열리는지는 PG 채널의 계약·설정에 달려 있습니다.**
  예를 들어 NHN KCP 테스트 채널은 간편결제를 `DR02`로 거절하고, 카카오페이 테스트 채널(CID `TC0ONETIME`)에서는 결제가 됩니다.
- 화면은 결제에 `channel_key` 하나, 카드 등록에 `billing_channel_key` 하나만 씁니다. 카카오페이 직접 연동처럼 **별도 채널인 수단은
  다른 채널의 수단과 한 화면에 함께 둘 수 없습니다.**
- 빌링키 등록 화면도 같은 `pay_methods`를 씁니다. 간편결제 빌링키 발급은 지원하는 채널에서만 됩니다(NHN KCP 빌링키는 카드만 됩니다).

## 업그레이드

### v0.9.x에서 v0.10.0으로

호환성이 깨지는 변경은 없고 의존성과 마이그레이션도 그대로입니다. 이미 발행한 출발 파일은 예전처럼 카드만 제공하며 그대로 동작합니다.

[결제 수단](#3-결제-수단) 설정을 쓰려면 출발 파일을 다시 발행하거나 새 파일의 변경을 옮기세요. `--force`는 고친 파일을 덮어쓰므로 먼저
커밋해 두세요. 새 컨트롤러는 `payMethod`가 없는 요청을 `422`로 거절하므로 **컨트롤러와 뷰·스크립트(또는 React 페이지)를 함께** 바꿔야 합니다.

```bash
php artisan vendor:publish --tag=portone-stubs --force        # 또는 portone-stubs-react
```

### v0.8.x에서 v0.9.0으로

v0.9.0에는 **호환성이 깨지는 변경**이 있습니다. 패키지가 직접 결제하던 구독(`portone:charge-subscriptions`)이 **PortOne V2 구독**으로
바뀌었습니다. 결제 일정과 청구서는 PortOne이 관리하고, 패키지는 웹훅과 조회로 그 상태를 기록합니다([구독](#구독)).

> **기존 구독 데이터는 옮기지 않습니다.** 마이그레이션이 `portone_subscriptions` 테이블을 **삭제하고 새로 만들며**, 결제 레코드의
> `subscription_id`를 `null`로 비웁니다(`for_subscription`과 결제 내용은 그대로). v0.8.0의 구독을 쓰고 있다면 올리기 전에 필요한 데이터를
> 백업하고, PortOne 구독으로 다시 시작시키세요.

구독을 쓰지 않아도 1·2번은 해야 합니다.

1. **의존성:** `cable8mm/portone-php`가 `^0.8.0`에서 `^0.12.0`으로 올라갔습니다. `composer update cable8mm/laravel-portone cable8mm/portone-php`로 함께 올리세요.
   앱이 `cable8mm/portone-php`를 직접 `^0.8`로 고정했다면 `^0.12.0`으로 바꿔야 설치됩니다.
2. **마이그레이션 실행:** `recreate_portone_subscriptions_table`이 구독 테이블을 다시 만들고, `portone_subscription_items` 테이블과
   `portone_customers.subscription_billing_key_id`를 더합니다. `deleteBillingKey()`가 이 컬럼을 읽으므로 실행하지 않으면 SQL 오류가 납니다.

   ```bash
   php artisan vendor:publish --tag=portone-migrations
   php artisan migrate
   ```

3. **웹훅 버전 `2024-04-25`:** PortOne은 구독·청구서·고객 웹훅을 이 버전의 웹훅 URL에만 보냅니다. 콘솔의 웹훅 설정을 확인하세요([PortOne 준비](#portone-준비)).
4. **스케줄 교체:** `portone:charge-subscriptions`는 없어졌습니다. 스케줄에서 지우고 `portone:retry-subscriptions`와
   `portone:sync-subscriptions`를 등록하세요([재시도와 동기화 스케줄](#재시도와-동기화-스케줄)).
5. **삭제·이름 변경:** 아래를 쓰는 코드를 옮기세요.

   | v0.8.0                                                                       | v0.9.0                                                                                       |
   | ---------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------- |
   | `subscribe($issueId, $name, $amount, $orderName, $interval)`                 | `subscribe($issueId, $name, $items, $coupons, $sendInvoiceEmail)` (금액·주기는 PortOne 상품) |
   | `portone:charge-subscriptions`                                               | 삭제. PortOne이 결제합니다. `portone:retry-subscriptions`·`portone:sync-subscriptions`       |
   | `Jobs\ChargeSubscription`                                                    | 삭제. 재시도는 `Jobs\RetrySubscription`                                                      |
   | `Subscription::billingKey()` 관계, `billing_key_id`                          | 삭제. 빌링키는 구독이 아니라 고객(Billable 모델) 단위입니다                                  |
   | 컬럼 `amount`, `order_name`                                                  | 삭제. 금액은 PortOne 상품·할인이 정하고 청구서 결제 레코드에 남습니다                        |
   | 컬럼 `interval` (`1m` 형식)                                                  | 이름은 같고 PortOne 주기 `<count> <unit>` (예: `1 MONTH`)                                    |
   | 컬럼 `cancel_at_period_end`                                                  | `ends_at` (값이 있으면 해지 예약)                                                            |
   | 컬럼 `current_period_start`·`current_period_end`·`next_charge_at`            | `last_billed_at`·`next_billing_at`, 재시도 시각은 `next_retry_at`                            |
   | `SubscriptionRenewalFailed::$nextChargeAt`                                   | `$nextRetryAt`                                                                               |
   | `PaymentOperations::chargeBillingKey()`의 `subscriptionId`·`forSubscription` | 삭제                                                                                         |
   | `PaymentOperations::completeSubscriptionPeriod()`·`linkSubscription()`       | 삭제                                                                                         |

6. **동작이 바뀐 것:**
   - `cancel()`: `PAST_DUE` 구독도 바로 끝나지 않고 다음 결제일에 끝납니다. 바로 끝내려면 `cancelNow()`를 부르세요.
   - `changeBillingKey()`: 그 구독만이 아니라 **그 Billable 모델의 모든 구독**이 다음 결제부터 새 빌링키로 결제됩니다.
   - `deleteBillingKey()`: 구독이 결제하는 빌링키는, 그 모델에 `INCOMPLETE`·`ACTIVE`·`PAST_DUE`·`PAUSED` 구독이 있으면 거절합니다.
   - 구독 결제의 결제 이벤트 `source`가 `charge`에서 `webhook` 또는 `subscription`으로 바뀌었습니다([결제 이벤트](#결제-이벤트)).
   - 구독 상태에 `INCOMPLETE`·`PAUSED`가 늘었습니다. `status`로 분기하던 코드는 두 상태를 처리하세요.
7. **`Billable`에 새 메서드:** `preRegister()`, `portoneCustomerName()`, `portoneCustomerEmail()`이 추가되었습니다. 모델에 같은 이름의 메서드가
   있으면 모델 쪽이 우선합니다. 뒤의 두 메서드는 일부러 재정의할 수 있습니다.
8. **브라우저 SDK:** 구독 사전 등록을 쓰면 `@portone/browser-sdk` `0.1.14` 이상이 필요합니다.

### v0.7.x에서 v0.8.0으로

> v0.9.0으로 바로 올린다면 4번(`portone:charge-subscriptions` 스케줄)은 건너뛰고 [v0.8.x에서 v0.9.0으로](#v08x에서-v090으로)를 따르세요.

v0.8.0은 구독과 빌링키 등록 스텁을 더합니다. 기존 공개 API는 지워지거나 바뀌지 않았지만, **마이그레이션은 반드시 실행**해야 합니다.
자세한 내용은 [버전별 동작 변경](#버전별-동작-변경)의 v0.8.0 항목에 있습니다.

1. **의존성:** `cable8mm/portone-php`는 v0.7.4부터 `^0.8.0`입니다. v0.7.0~v0.7.3에서 올리면 `composer update cable8mm/laravel-portone cable8mm/portone-php`로 함께 올리세요.
   앱이 `cable8mm/portone-php`를 직접 `^0.7`로 고정했다면 `^0.8.0`으로 바꿔야 설치됩니다.
2. **마이그레이션 3개를 반드시 실행:** 새 버전은 결제 레코드를 만들 때 `subscription_id`·`for_subscription`을 함께 쓰고, 중복 결제 확인도
   `for_subscription`을 읽습니다. 실행하지 않으면 구독을 쓰지 않는 앱도 결제 준비(`preparePayment()`·`chargeBillingKey()`)가 SQL 오류로 실패하고,
   `allowsOnlyOnePaidPayment()`가 `true`인 모델은 결제 확정도 실패합니다.
   `vendor:publish`는 앱에 아직 없는 마이그레이션만 복사하므로([마이그레이션](#마이그레이션)) 아래 명령을 그대로 실행하면 됩니다.

   ```bash
   php artisan vendor:publish --tag=portone-migrations
   php artisan migrate
   ```

   | 마이그레이션                                     | 내용                                                                                        |
   | ------------------------------------------------ | ------------------------------------------------------------------------------------------- |
   | `create_portone_subscriptions_table`             | 구독 기록 테이블 `portone_subscriptions` (`billing_key_id`는 `portone_billing_keys` 외래키) |
   | `add_subscription_to_portone_payments_table`     | `portone_payments.subscription_id` (nullable, `portone_subscriptions` 외래키)               |
   | `add_for_subscription_to_portone_payments_table` | `portone_payments.for_subscription` (boolean, 기본값 `false`)                               |

   기존 결제 레코드는 `subscription_id`가 `null`, `for_subscription`이 `false`가 되어 동작이 그대로입니다.

3. **새 설정 키:** `billing_channel_key`(`PORTONE_BILLING_CHANNEL_KEY`, 기본값 없음)와 `subscription_retry_after`(`PORTONE_SUBSCRIPTION_RETRY_AFTER`,
   기본값 `1,3,5`)가 추가되었습니다. 발행한 설정 파일을 고치지 않아도 환경 변수만으로 동작합니다([버전별로 추가된 설정 키](#버전별로-추가된-설정-키)).
   빌링키 등록 스텁을 쓰면 `PORTONE_BILLING_CHANNEL_KEY`를 설정하세요. 비어 있으면 등록 화면이 `Error` 상태이고 버튼이 비활성화됩니다.
4. **구독을 쓰면 새 명령을 스케줄에 등록:** 패키지는 스케줄을 등록하지 않습니다. `portone:charge-subscriptions`를 앱의 스케줄러에 넣고
   큐 워커를 띄우세요([구독](#구독)). 구독을 쓰지 않으면 필요 없습니다.
5. **`Billable`에 새 메서드:** `subscribe()`, `subscriptions()`가 추가되었습니다. 모델에 같은 이름의 메서드가 이미 있으면 모델 쪽이 트레이트 메서드를
   가려 패키지 동작이 바뀌므로 이름을 바꾸세요. 같은 이름의 메서드가 있는 다른 트레이트와 함께 쓰면
   PHP 트레이트 충돌 오류가 납니다.
6. **빌링키 등록 스텁을 쓰려면 다시 발행:** 이미 발행한 컨트롤러·라우트 파일은 앱 것이므로 바뀌지 않습니다. `--force` 없는 `vendor:publish`는 이미 있는 파일을 건너뛰므로
   새 파일(블레이드: `billing-key.blade.php`·`portone-billing-key.js`, React: `billing-key.tsx`)만 복사됩니다. 컨트롤러의 액션 3개(`billingKey`·`prepareBillingKey`·`billingKeyCompleted`)와
   라우트 3개(`portone.billing-key`·`.prepare`·`.completed`)는 패키지의 `stubs/`에서 옮겨 붙이세요. `--force`로 다시 발행하면 고친 컨트롤러·라우트를 덮어씁니다.
   빌링키 등록 스텁을 쓰지 않으면 다시 발행하지 않아도 됩니다([빌링키 등록 화면](#빌링키-등록-화면-스텁)).

다음은 깨지지 않지만 확인할 만한 변경입니다.

- **구독 결제는 중복 결제 규칙에서 빠집니다:** `subscribe()`의 첫 기간 결제와 갱신 결제는 `for_subscription`이 `true`이고, `allowsOnlyOnePaidPayment()`가
  `true`인 모델에서도 자동 취소되지 않으며 "이미 결제된 건"으로 세지 않습니다([중복 결제 자동 취소](#중복-결제-자동-취소)). 구독을 쓰지 않으면 동작이 같습니다.
- **`deleteBillingKey()`의 새 거절:** `ACTIVE`·`PAST_DUE` 구독이 결제하는 빌링키는 PortOne에 요청하지 않고 `InvalidBillingKeyException`으로 거절합니다.
  구독을 쓰지 않으면 동작이 같습니다.
- **`PaymentOperations::chargeBillingKey()`의 새 인자:** 기본값이 있는 `subscriptionId`·`forSubscription`이 추가되었습니다. 기존 호출은 그대로 동작합니다.
- **새 결제 이벤트 출처는 없습니다:** 구독 결제의 결제 이벤트는 빌링키 결제와 같이 `source` = `charge`입니다.

### v0.6.x에서 v0.7.0으로

v0.7.0에는 **호환성이 깨지는 변경**이 있습니다. 아래를 순서대로 확인하세요. 자세한 내용은 [버전별 동작 변경](#버전별-동작-변경)의 v0.7.0 항목에 있습니다.

1. **의존성:** `cable8mm/portone-php`가 `^0.5.0`에서 `^0.7.0`으로 올라갔습니다. `composer update cable8mm/laravel-portone cable8mm/portone-php`로 함께 올리세요.
   앱이 `cable8mm/portone-php`를 직접 `^0.5`로 고정했다면 `^0.7.0`으로 바꿔야 설치됩니다.
2. **마이그레이션 4개를 반드시 실행:** 새 버전의 코드는 새 테이블·컬럼을 바로 씁니다. 실행하지 않으면 웹훅 수신(`portone_webhooks`),
   결제 준비(`billing_key_id`), 결제 확정·취소 동기화(`receipt_url`)가 SQL 오류로 실패합니다.

   ```bash
   php artisan vendor:publish --tag=portone-migrations
   php artisan migrate
   ```

   | 마이그레이션                                | 내용                                                                        |
   | ------------------------------------------- | --------------------------------------------------------------------------- |
   | `create_portone_webhooks_table`             | 웹훅 기록 테이블 `portone_webhooks`                                         |
   | `add_receipt_url_to_portone_payments_table` | `portone_payments.receipt_url` (nullable)                                   |
   | `create_portone_billing_keys_table`         | 빌링키 기록 테이블 `portone_billing_keys`                                   |
   | `add_billing_key_to_portone_payments_table` | `portone_payments.billing_key_id` (nullable, `portone_billing_keys` 외래키) |

3. **결제 이벤트 교체:** 아래 이벤트 클래스가 **삭제**되었습니다. 리스너를 새 이벤트로 옮기세요.

   | 삭제된 이벤트                              | 대신 쓸 이벤트                                                |
   | ------------------------------------------ | ------------------------------------------------------------- |
   | `PaymentPaid`                              | `PaymentCompleted` (웹훅으로 확정되면 `source` = `webhook`)   |
   | `PaymentCancelled`                         | `PaymentRefunded`                                             |
   | `PaymentPartiallyCancelled`                | `PaymentPartiallyRefunded`                                    |
   | `PaymentFailed`                            | 없음. `WebhookReceived`에서 `Transaction.Failed`를 확인하세요 |
   | `PaymentPaidOnExpiry`                      | `PaymentCompleted` (`source` = `expiry`)                      |
   | `PaymentAmountMismatchedOnExpiry`          | `PaymentAmountMismatched` (`source` = `expiry`)               |
   | `PaymentWebhookEvent`·`PaymentExpiryEvent` | `PaymentEvent` (공통 부모)                                    |
   - 삭제된 웹훅 이벤트의 `webhook`·`webhookId` 속성은 새 이벤트에 없습니다. 웹훅 내용이 필요하면 `WebhookReceived`를 들으세요.
   - 새 이벤트는 웹훅이 올 때가 아니라 **결제 레코드가 실제로 바뀌어 커밋됐을 때** 한 번만 발송됩니다. 이미 반영된 취소의 웹훅,
     이미 `PAID`인 결제의 `Transaction.Paid` 웹훅에는 결제 이벤트가 나가지 않습니다.

4. **`PaymentExpired` 생성자·부모 변경:** 이름은 같지만 부모가 `PaymentExpiryEvent`에서 `PaymentEvent`로 바뀌었고, 생성자가
   `(paymentId, payment, billableType, billableId)`에서 `(payment, source)`로 바뀌었습니다. `paymentId`·`billableType`·`billableId`는
   `payment`에서 채워지므로 속성 이름으로 읽는 리스너는 그대로 동작하고, 새 속성 `source`가 생겼습니다. 테스트 등에서 `new PaymentExpired(...)`를 위치 인자로 만들던 코드는 고치세요.
5. **`Transaction.Paid` 웹훅이 결제를 확정:** 리스너에서 `completeByPaymentId()`·`completePayment()`를 부르던 코드는 지우세요.
   그대로 둬도 이미 `PAID`인 레코드는 바뀌지 않고 이벤트도 다시 나가지 않습니다.
6. **`WebhookReceived`는 `webhook-id`마다 한 번:** 이미 처리된 `webhook-id`가 다시 오면 `200`만 응답하고 `WebhookReceived`를 보내지 않습니다.
   웹훅 처리(취소 동기화 등)가 실패하면 `WebhookReceived` 대신 새 이벤트 `WebhookFailed`가 발송됩니다.
   리스너에서 `webhookId`로 직접 중복을 거르던 코드는 지워도 됩니다.
7. **`Billable`에 새 메서드:** `allowsOnlyOnePaidPayment()`, `prepareBillingKey()`, `completeBillingKey()`, `billingKeys()`,
   `deleteBillingKey()`, `chargeBillingKey()`가 추가되었습니다. 모델에 같은 이름의 메서드가 이미 있으면 모델 쪽이 트레이트 메서드를 가려
   패키지 동작이 바뀌므로 이름을 바꾸세요. `allowsOnlyOnePaidPayment()`는 일부러 재정의하는 메서드입니다([중복 결제 자동 취소](#중복-결제-자동-취소)).

다음은 깨지지 않지만 확인할 만한 변경입니다.

- **발행한 체크아웃 컨트롤러:** 새 스텁은 `DuplicatePaymentException`도 `422`로 처리합니다. 구 스텁을 쓰면서 `allowsOnlyOnePaidPayment()`를
  `true`로 바꾸면 중복 결제가 처리되지 않은 예외(`500`)가 되므로, `PortOneCheckoutController`의 `complete`·`completed` `catch`에 추가하세요.
- **새 상태값** `DUPLICATE_CANCELLED`·`DUPLICATE`는 `allowsOnlyOnePaidPayment()`가 `true`인 모델에서만 생깁니다.
- **`portone:payment --raw`**는 빌링키 결제의 `billingKey` 값을 가립니다(그 밖의 값은 그대로).
- **`PaymentGateway`를 직접 구현한 클래스**는 바꿀 필요가 없습니다. `GatewayPayment`의 새 인자 `receiptUrl`을 채우지 않으면 `receipt_url`이 저장되지 않습니다.
- `completeByPaymentId()`·`syncByPaymentId()`에 기본값이 있는 `source` 인자가 추가되었습니다. 기존 호출은 그대로 동작합니다.
- 새 설정 키 `webhook_retention_days`·`duplicate_cancel_reason`은 기본값이 있어 발행한 설정 파일을 고치지 않아도 됩니다([버전별로 추가된 설정 키](#버전별로-추가된-설정-키)).

### 마이그레이션

새 버전에서 마이그레이션이 늘었으면 같은 명령을 다시 실행합니다.

```bash
php artisan vendor:publish --tag=portone-migrations
php artisan migrate
```

v0.4.0부터 `vendor:publish`는 **앱의 `database/migrations`에 이미 있는 마이그레이션을 건너뜁니다.**
Laravel은 발행할 때 파일명 앞 날짜를 발행 시각으로 바꾸므로, 날짜를 뺀 이름(예: `create_portone_payments_table.php`)으로
비교합니다. 새 마이그레이션만 복사되므로 그대로 `migrate`하면 됩니다.

> **v0.3.0에서 올리는 경우:** v0.3.0의 `vendor:publish`는 이미 있는 `create_portone_customers_table`·`create_portone_payments_table`을
> 새 날짜로 **다시 복사**했습니다. 그 상태로 `migrate`하다 실패했다면, 새로 복사된 중복 파일(날짜만 다르고 이름이 같은 파일 중
> 아직 실행되지 않은 것)을 지운 뒤 위 명령을 다시 실행하세요. `php artisan migrate:status`에서 `Pending`인 것이 중복본입니다.

| 버전   | 추가된 마이그레이션                              | 내용                                                                                           |
| ------ | ------------------------------------------------ | ---------------------------------------------------------------------------------------------- |
| v0.3.0 | `add_paid_amount_to_portone_payments_table`      | `paid_amount` 컬럼 추가                                                                        |
| v0.4.0 | `backfill_paid_amount_on_portone_payments_table` | 이미 결제된(`PAID`·`PARTIALLY_CANCELLED`·`CANCELLED`) 레코드의 `paid_amount`를 `amount`로 채움 |
| v0.7.0 | `create_portone_webhooks_table`                  | 웹훅 기록 테이블 `portone_webhooks` 추가                                                       |
| v0.7.0 | `add_receipt_url_to_portone_payments_table`      | `receipt_url` 컬럼 추가                                                                        |
| v0.7.0 | `create_portone_billing_keys_table`              | 빌링키 기록 테이블 `portone_billing_keys` 추가                                                 |
| v0.7.0 | `add_billing_key_to_portone_payments_table`      | `billing_key_id` 컬럼(`portone_billing_keys` 외래키) 추가                                      |
| v0.8.0 | `create_portone_subscriptions_table`             | 구독 기록 테이블 `portone_subscriptions` 추가                                                  |
| v0.8.0 | `add_subscription_to_portone_payments_table`     | `subscription_id` 컬럼(`portone_subscriptions` 외래키) 추가                                    |
| v0.8.0 | `add_for_subscription_to_portone_payments_table` | `for_subscription` 컬럼(기본값 `false`) 추가                                                   |
| v0.9.0 | `recreate_portone_subscriptions_table`           | 구독 테이블 재생성(데이터 이전 없음), 구독 항목 테이블·고객의 구독 빌링키 컬럼 추가            |

### 버전별로 추가된 설정 키

이미 발행한 `config/portone.php`에는 새 키가 없습니다. 기본값이 있어 그대로도 동작하지만, 값을 바꾸려면 아래 줄을
`config/portone.php`에 추가하거나 환경 변수만 설정하세요.

| 버전    | 설정 키                          | 환경 변수                               | 기본값                         |
| ------- | -------------------------------- | --------------------------------------- | ------------------------------ |
| v0.3.0  | `amount_mismatch_cancel_reason`  | `PORTONE_AMOUNT_MISMATCH_CANCEL_REASON` | `결제 금액 불일치로 자동 취소` |
| v0.7.0  | `webhook_retention_days`         | `PORTONE_WEBHOOK_RETENTION_DAYS`        | `90`                           |
| v0.7.0  | `duplicate_cancel_reason`        | `PORTONE_DUPLICATE_CANCEL_REASON`       | `중복 결제로 자동 취소`        |
| v0.8.0  | `billing_channel_key`            | `PORTONE_BILLING_CHANNEL_KEY`           | 없음                           |
| v0.8.0  | `subscription_retry_after`       | `PORTONE_SUBSCRIPTION_RETRY_AFTER`      | `1,3,5`                        |
| v0.10.0 | `pay_methods`                    | 없음                                    | `['CARD']`                     |
| v0.10.0 | `easy_pay_available_pay_methods` | 없음                                    | `[]`                           |

```php
// config/portone.php (v0.3.0에서 추가)
'amount_mismatch_cancel_reason' => env('PORTONE_AMOUNT_MISMATCH_CANCEL_REASON') ?: '결제 금액 불일치로 자동 취소',
// config/portone.php (v0.7.0에서 추가)
'webhook_retention_days' => (int) (env('PORTONE_WEBHOOK_RETENTION_DAYS') ?: 90),
'duplicate_cancel_reason' => env('PORTONE_DUPLICATE_CANCEL_REASON') ?: '중복 결제로 자동 취소',
// config/portone.php (v0.8.0에서 추가)
'billing_channel_key' => env('PORTONE_BILLING_CHANNEL_KEY'),
'subscription_retry_after' => env('PORTONE_SUBSCRIPTION_RETRY_AFTER') ?: '1,3,5',
// config/portone.php (v0.10.0에서 추가)
'pay_methods' => ['CARD'],
'easy_pay_available_pay_methods' => [],
```

### 버전별 동작 변경

앱 코드에 영향이 있을 수 있는 변경입니다.

- **v0.10.0**
  - 새로 발행하는 출발 파일은 [결제 수단](#3-결제-수단) 설정의 항목마다 버튼을 보여 줍니다. `prepare` 응답에 `payMethod`·`currency`(간편결제면 `easyPay`)가
    담기고 스크립트는 응답을 그대로 SDK에 넘깁니다. 컨트롤러 상수 `BILLING_KEY_METHOD`와 스크립트 상수 `PAYMENT_METHOD`·`CURRENCY`는 없어지고
    컨트롤러 상수 `CURRENCY`가 생겼습니다.
- **v0.9.0**
  - **구독이 PortOne 구독으로 바뀜(호환성 깨짐):** [v0.8.x에서 v0.9.0으로](#v08x에서-v090으로)를 보세요.
  - 의존성: `cable8mm/portone-php` `^0.12.0`.
- **v0.8.0**
  - **구독:** 새 공개 API `Billable::subscribe()`·`subscriptions()`, 구독 기록 모델 `Models\Subscription`(`cancel()`·`resume()`·`changeBillingKey()`),
    새 명령 `portone:charge-subscriptions`와 큐 잡 `Jobs\ChargeSubscription`, 새 이벤트 `SubscriptionStarted`·`SubscriptionRenewed`·`SubscriptionRenewalFailed`·
    `SubscriptionExpired`·`SubscriptionCancelled`·`SubscriptionResumed`·`SubscriptionEnded`(공통 부모 `SubscriptionEvent`), 새 예외 `InvalidSubscriptionStatusException`,
    새 설정 키 `subscription_retry_after`([구독](#구독)). 마이그레이션을 다시 발행하세요.
  - **결제 레코드의 새 필드:** `subscription_id`(구독 기간을 낸 결제면 그 구독), `for_subscription`(구독 첫 기간·갱신 결제면 `true`, 만들 때 정하고 바꾸지 않음).
  - **구독 결제의 중복 결제 규칙 제외(동작 변경):** `for_subscription`이 `true`인 결제는 어느 경로로 확정되든 중복 결제로 취소되지 않고, 다른 결제의 중복 판단에서
    "이미 결제된 건"으로 세지 않습니다. 구독을 쓰지 않는 앱은 그대로입니다.
  - **`deleteBillingKey()`의 새 거절(동작 변경):** `ACTIVE`·`PAST_DUE` 구독이 결제하는 빌링키는 `InvalidBillingKeyException`으로 거절합니다(PortOne 요청·기록 변경 없음).
    PortOne 콘솔 등에서 지운 빌링키의 `BillingKey.Deleted` 웹훅은 그대로 기록을 `DELETED`로 바꿉니다.
  - **빌링키 등록 스텁:** `portone-stubs`가 `billing-key.blade.php`·`portone-billing-key.js`를, `portone-stubs-react`가 `billing-key.tsx`를 더 발행하고,
    두 스텁의 컨트롤러·라우트에 빌링키 등록 액션·라우트 3개가 생겼습니다. 새 설정 키 `billing_channel_key`([빌링키 등록 화면](#빌링키-등록-화면-스텁)).
  - 이 버전의 출발 파일은 카드 결제·카드 등록만 제공합니다. 간편결제 선택은 v0.10.0부터입니다.
- **v0.7.4**
  - 체크아웃 스텁이 로그인 사용자의 `name`을 `customer.fullName`으로 보냅니다. 의존성: `cable8mm/portone-php` `^0.8.0`.
- **v0.7.0**
  - **웹훅 기록과 중복 무시(동작 변경):** 검증된 웹훅은 처리 전에 `portone_webhooks`에 `webhook-id`별로 기록됩니다. 이미 처리된
    `webhook-id`가 다시 오면 `200`만 응답하고 레코드 변경·PortOne 조회·이벤트 발송을 하지 않습니다. 이전에는 같은 웹훅이 다시 올 때마다
    `WebhookReceived`가 다시 발송됐습니다. 리스너에서 `webhookId`로 직접 중복을 거르던 코드는 지워도 됩니다. 마이그레이션을 다시 발행하세요.
  - **새 이벤트 `WebhookFailed`:** 설정 누락이나 PortOne 오류로 웹훅 처리가 실패하면 웹훅 기록을 실패로 표시하고 `WebhookFailed`만 발송한 뒤
    요청을 오류로 끝냅니다. PortOne이 다시 보내면 다시 처리합니다.
  - **결제 이벤트 교체(호환성 깨짐):** 결제 상태가 바뀔 때마다 무엇이 바꿨든(브라우저 복귀, 웹훅, 만료 확인, 동기화, 환불, 빌링키 결제) 커밋 뒤
    한 번만 발송되는 이벤트로 바뀌었습니다([결제 이벤트](#결제-이벤트)). 삭제된 이벤트와 대신 쓸 이벤트는 [v0.6.x에서 v0.7.0으로](#v06x에서-v070으로)의 표를 보세요.
    같은 결제를 브라우저 복귀와 웹훅에서 두 번 처리하지 않도록 직접 막던 코드(잠금, 상태 확인)는 지워도 됩니다.
  - **`Transaction.Paid` 웹훅으로 결제 확정(동작 변경):** 패키지가 `Transaction.Paid` 웹훅을 받으면 `completeByPaymentId()`와 같은 규칙으로
    결제를 확정합니다. `PaymentPaid`·`WebhookReceived` 리스너에서 `completeByPaymentId()`·`completePayment()`를 부르던 코드는 지우세요.
    그대로 둬도 이미 `PAID`인 레코드는 바뀌지 않고 이벤트도 다시 나가지 않습니다.
  - **새 상태값 `DUPLICATE_CANCELLED`·`DUPLICATE`:** `allowsOnlyOnePaidPayment()`가 `true`인 모델에 이미 결제된 레코드가 있으면 두 번째로
    결제된 건은 `PAID`가 되지 않고 자동 전액 취소됩니다([중복 결제 자동 취소](#중복-결제-자동-취소)). 기본값은 `false`라 기존 모델은 그대로입니다.
    `status`로 분기하던 코드는 두 상태를 처리하세요. 새 예외 `DuplicatePaymentException`, 새 설정 키 `duplicate_cancel_reason`.
  - 처리된 웹훅 기록을 정리하려면 `model:prune`에 `Cable8mm\LaravelPortone\Models\Webhook`을 추가하세요([웹훅 기록](#웹훅-기록)).
  - **영수증 URL:** PortOne 조회를 반영하는 저장(결제 확정, 금액 불일치·중복 결제, 취소 동기화, 빌링키 결제)이 조회의 `receiptUrl`을
    `receipt_url`에 저장합니다([영수증 URL](#영수증-url)). 테스트에서는 `FakePaymentGateway::payment(..., receiptUrl: ...)`로 지정합니다.
  - **빌링키 결제:** 새 공개 API `prepareBillingKey()`·`completeBillingKey()`·`billingKeys()`·`deleteBillingKey()`·`chargeBillingKey()`,
    새 이벤트 `BillingKeyIssued`·`BillingKeyDeleted`, 새 예외 `BillingKeyNotFoundException`·`BillingKeyNotIssuedException`·`InvalidBillingKeyException`,
    새 결제 이벤트 `source` 값 `charge`, `BillingKey.Issued`·`BillingKey.Deleted` 웹훅 처리([빌링키 결제](#빌링키-결제)).
  - 의존성: `cable8mm/portone-php` `^0.7.0`.
- **v0.6.0**
  - **체크아웃 단일 리다이렉트 흐름(동작 변경):** `requestPayment`에 `redirectUrl`과 `forceRedirect: true`를 넣어 PC·모바일이 같은 흐름으로 동작합니다.
    `prepare` 응답이 기존 `checkoutParameters` 배열에서 브라우저 결제 요청값(`storeId`, `channelKey`, `paymentId`, `orderName`,
    `totalAmount`, `redirectUrl`, `customer`, `forceRedirect`)으로 바뀌었습니다. 스텁 JS는 `complete` 라우트를 호출하지 않고,
    주문서의 Success 상태는 없어졌습니다. 구 스텁을 발행한 앱은 스텁 5종을 다시 발행하거나, `prepare` 응답 사용처와 완료 처리를 새 흐름에 맞게 고치세요.
  - **`completed`가 복귀 겸용:** 실패 복귀(`?code=`)는 레코드를 건드리지 않고 실패 화면을 보여 줍니다. `PENDING`·`EXPIRED` 결제는
    서버에서 먼저 확정한 뒤 Paid·Failed·404 중 하나로 응답합니다.
  - 의존성: `cable8mm/portone-php` `^0.5.0`. `composer update`로 함께 올라갑니다.
- **v0.5.0**
  - **취소 웹훅 때 결제 레코드 갱신(동작 변경):** `Transaction.Cancelled`·`Transaction.PartialCancelled` 웹훅을 받으면 이벤트를 보내기 **전에**
    PortOne에 결제를 조회해 `status`와 `cancelled_amount`를 맞춥니다(`CANCELLED`·`PARTIALLY_CANCELLED`, 콘솔에서 취소한 `AMOUNT_MISMATCH`는
    `AMOUNT_MISMATCH_CANCELLED`). 이전에는 웹훅이 레코드를 바꾸지 않았습니다. 취소 웹훅을 받아 직접 레코드를 고치던 코드는 지우거나,
    이미 맞춰진 레코드를 다시 고치지 않는지 확인하세요. 자세한 규칙은 [취소 웹훅과 결제 레코드 동기화](#취소-웹훅과-결제-레코드-동기화).
  - 취소 웹훅을 처리하려면 **`PORTONE_API_SECRET`이 필요합니다.** 조회가 실패하면 웹훅 요청이 오류로 끝나고(이벤트 없음) PortOne이 다시 보냅니다.
  - **새 이벤트:** 만료 확인 잡이 결과마다 `PaymentExpired`·`PaymentPaidOnExpiry`·`PaymentAmountMismatchedOnExpiry`를 보냅니다.
    만료 결과를 따로 다시 훑던 스케줄은 이 이벤트로 바꿀 수 있습니다.
  - 새 공개 API: `PaymentOperations::syncByPaymentId()`, `GatewayPayment::$cancelledAmount`, 테스트용 `Testing\FakePaymentGateway`·`Testing\InteractsWithPortOneWebhooks`,
    로컬 확인용 `php artisan portone:webhook-replay`.
  - 의존성: `cable8mm/portone-php` `^0.4.1`(웹훅 서명기 `WebhookSigner`), `illuminate/http`가 추가로 필요합니다. `composer update`로 함께 올라갑니다.
  - `PaymentGateway`를 직접 구현한 클래스는 바꿀 필요가 없습니다. 다만 `cancelledAmount`를 채우지 않으면(`null`) 취소 동기화가 레코드를 바꾸지 않습니다.
- **v0.4.0**
  - `paid_amount` 의미 변경: 금액 불일치 때만이 아니라 **PAID로 확정하는 모든 경우**에 PortOne이 알려 준 실결제액을 저장합니다.
    `PENDING`·`EXPIRED`만 `null`입니다. `paid_amount !== null`을 "금액 불일치"로 판단하던 코드는 `status`로 바꾸세요.
  - 새 이벤트: 거래 웹훅이면 `WebhookReceived` 다음에 `PaymentPaid`·`PaymentCancelled`·`PaymentPartiallyCancelled`·`PaymentFailed`
    중 하나가 추가로 발송됩니다. `WebhookReceived`는 그대로입니다. 두 이벤트를 모두 들으면 같은 웹훅을 두 번 처리하지 않게 하세요.
  - 새 공개 API: `PaymentOperations::completeByPaymentId()`, `PortOneGateway::paymentResponse()`, `php artisan portone:payment`.
- **v0.3.0**
  - 새 상태값 `AMOUNT_MISMATCH_CANCELLED`·`AMOUNT_MISMATCH`. 금액 불일치 결제는 PortOne에서 자동 전액 취소됩니다.

## 빠른 시작

아래 순서대로 따라 하면 로그인한 사용자가 브라우저에서 결제하고 서버에서 `PAID`로 확정하는 화면까지 한 번에 동작합니다. 아직 결제 화면이 없으니 체크아웃 출발 파일(스텁)로 만들고, `.env` 키만 넣으면 실제 포트원 결제창까지 실행해 볼 수 있습니다.

### 1. 모델에 `Billable` 추가

```php
use Cable8mm\LaravelPortone\Concerns\Billable;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use Billable;
}
```

### 2. 체크아웃 화면 설치 (스텁 발행)

결제 화면 출발점이 필요하면 스텁 7종(체크아웃 5종과 v0.8.0의 빌링키 등록 2종)을 발행합니다.

```bash
php artisan vendor:publish --tag=portone-stubs
```

| 발행 파일                                            | 설명                                                                                                                                                                          |
| ---------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `resources/views/portone/checkout.blade.php`         | 주문서(상품명·금액) + 결제 버튼 + 상태 표시 뷰                                                                                                                                |
| `resources/views/portone/completed.blade.php`        | 리다이렉트 복귀 화면 (결제 성공 시 주문 완료, 실패 시 실패 안내)                                                                                                              |
| `resources/js/portone-checkout.js`                   | `prepare → requestPayment(forceRedirect) → 리다이렉트 복귀` 흐름의 ES 모듈 스크립트                                                                                           |
| `resources/views/portone/billing-key.blade.php`      | 카드 등록 버튼 + 상태 표시 뷰, 리다이렉트 복귀 뒤 등록 결과 화면 ([빌링키 등록 화면](#빌링키-등록-화면-스텁))                                                                 |
| `resources/js/portone-billing-key.js`                | `prepare → requestIssueBillingKey(forceRedirect) → 리다이렉트 복귀` 흐름의 ES 모듈 스크립트                                                                                   |
| `app/Http/Controllers/PortOneCheckoutController.php` | `show / prepare / complete / completed` 액션과 상품 조회 `product()` (샘플 상품 `Order A`, 10,000원), 빌링키 등록 액션 `billingKey / prepareBillingKey / billingKeyCompleted` |
| `routes/portone.php`                                 | `auth` 미들웨어의 체크아웃 라우트 4종과 빌링키 등록 라우트 3종                                                                                                                |

발행한 파일을 애플리케이션에 연결합니다.

1. **라우트 등록** — 발행된 라우트 파일을 애플리케이션 라우트에 포함합니다.

   ```php
   // routes/web.php
   require __DIR__.'/portone.php';
   ```

2. **브라우저 SDK 설치** — 애플리케이션에서 직접 설치합니다 (패키지가 설치하지 않습니다).

   ```bash
   npm install @portone/browser-sdk
   ```

3. **프론트엔드 빌드** — 블레이드가 `@vite('resources/js/portone-checkout.js')`·`@vite('resources/js/portone-billing-key.js')`로 발행된 스크립트를 참조합니다. Laravel 기본 `vite.config.js`의 `input`에는 이 파일이 없으므로 엔트리로 추가합니다. 추가하지 않으면 `npm run dev`에서는 동작해도 `npm run build`의 manifest에 없어 프로덕션에서 오류가 납니다.

   ```js
   // vite.config.js
   laravel({
       input: [
           'resources/css/app.css',
           'resources/js/app.js',
           'resources/js/portone-checkout.js',
           'resources/js/portone-billing-key.js',
       ],
       refresh: true,
   }),
   ```

   ```bash
   npm run dev   # 개발 서버 (프로덕션은 npm run build)
   ```

#### Inertia React 스텁 (Laravel React 스타터 킷)

Laravel React 스타터 킷(Inertia + React + TypeScript)을 쓰는 애플리케이션은 블레이드 스텁 대신 React 스텁을 발행합니다 (v0.7.2부터).

```bash
php artisan vendor:publish --tag=portone-stubs-react
```

| 발행 파일                                            | 설명                                                                                                                      |
| ---------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `resources/js/pages/portone/checkout.tsx`            | 블레이드 주문서와 같은 상태(`initial`·`loading`·`error`)와 흐름의 React 페이지                                            |
| `resources/js/pages/portone/completed.tsx`           | 리다이렉트 복귀 화면 (결제 성공 시 주문 완료, 실패 시 실패 안내)                                                          |
| `resources/js/pages/portone/billing-key.tsx`         | 블레이드 빌링키 등록 화면과 같은 상태·흐름의 React 페이지 (v0.8.0)                                                        |
| `app/Http/Controllers/PortOneCheckoutController.php` | 블레이드 스텁과 같은 액션이 뷰 대신 `Inertia::render('portone/checkout' \| 'portone/completed' \| 'portone/billing-key')` |
| `routes/portone.php`                                 | 블레이드 스텁과 같은 라우트 파일                                                                                          |

- 컨트롤러와 라우트는 `portone-stubs`와 같은 경로에 발행되므로 둘 중 하나만 씁니다.
- 애플리케이션에 `inertiajs/inertia-laravel`, `react`, `@inertiajs/react`, `@portone/browser-sdk`가 있어야 합니다. 스타터 킷에는 앞의 셋이 들어 있으니 SDK만 설치합니다 (`npm install @portone/browser-sdk`).
- 스타터 킷은 `resources/js/pages/**/*.tsx`를 자동으로 찾으므로 `vite.config.js`에 엔트리를 더할 필요가 없습니다.
- 주문서와 빌링키 등록 페이지는 `prepare` 라우트(JSON 응답)에 Inertia 방문이 아닌 `fetch`로 요청하고, 페이지 prop `csrfToken`을 `X-CSRF-TOKEN` 헤더로 보냅니다.
- 빌링키 등록 페이지(`billing-key.tsx`)는 v0.8.0에서 추가되었습니다. Inertia 페이지는 자기 URL을 들고 다니므로, 복귀 액션은 쿼리의 빌링키로 발급을 확정한 뒤
  쿼리 없는 같은 주소로 리다이렉트하고 결과(`Issued`·`Failed`)를 세션 플래시로 넘깁니다. 빌링키 값은 페이지 prop과 주소에 남지 않습니다.
- `checkout.tsx`와 `billing-key.tsx`도 블레이드 스텁처럼 [결제 수단](#3-결제-수단) 항목마다 버튼을 보여 줍니다 (v0.10.0).

### 3. 환경 변수 설정

브라우저 결제창에는 `PORTONE_STORE_ID`·`PORTONE_CHANNEL_KEY`가, 서버 검증에는 `PORTONE_API_SECRET`이 필요합니다. `.env`에 값을 채웁니다 (전체 항목은 [설정](#1-환경-변수) 참고).

```dotenv
PORTONE_API_SECRET=
PORTONE_STORE_ID=
PORTONE_CHANNEL_KEY=
```

### 4. 화면 확인

체크아웃 라우트는 `auth` 미들웨어 뒤에 있으므로 로그인 후 `/portone/checkout`에 접속합니다. `PORTONE_STORE_ID`·`PORTONE_CHANNEL_KEY`가 설정되어 있어야 `Start payment` 버튼이 활성화되고, 클릭하면 실제 포트원 결제창이 열립니다.

체크아웃 흐름 (단일 리다이렉트 방식: PC·모바일 동일):

1. 구매자가 [결제 수단](#3-결제-수단) 버튼 클릭(기본은 카드 `Start payment` 하나) → `POST portone.checkout.prepare`(상품 ID와 `payMethod` 전송) → `PENDING` 레코드 생성
2. `prepare` 응답값(`payMethod`, 간편결제면 `easyPay`, `currency` `KRW`, `redirectUrl`, `forceRedirect: true`, 로그인 사용자 `name`을 담은 `customer.fullName`)을 그대로 `@portone/browser-sdk/v2`의 `requestPayment`에 전달 → 브라우저가 포트원으로 이동했다가 `redirectUrl`(`GET portone.checkout.completed/{paymentId}?paymentId=...`)로 복귀
3. 복귀 시 `completed` 액션이 서버에서 결제를 확정(`completePayment`)하고 주문 완료 화면을 렌더. 실패 복귀(`?code=`)나 확정 실패면 실패 화면, 레코드는 `PENDING` 유지
4. 준비 실패·SDK 호출 실패·결제창을 닫은 뒤 뒤로가기는 주문서의 `Error` 상태로 끝남
5. 주문 완료 화면은 내 결제이면서 결제된 적 있는 건(`PAID`·`PARTIALLY_CANCELLED`·`CANCELLED`)만 보여 주고, 결제 전·알 수 없는 건은 `404`

> 로컬에서 모바일 흐름을 확인할 때는 `redirectUrl`이 휴대폰에서 닿는 주소여야 합니다. `127.0.0.1` 대신 ngrok 공개 URL이나 LAN 호스트로 serve하세요.

> PC 크롬에서 `127.0.0.1`·`localhost`로 띄운 앱을 결제하면, 크롬의 로컬 네트워크 접근 검사(Local Network Access) 때문에 승인 뒤 KCP 결제창이 "결제가 진행중입니다"에서 멈추고 `redirectUrl`로 돌아오지 않을 수 있습니다(크롬 157에서 확인, 결제 자체는 `PAID`). ngrok 공개 URL로 serve하거나, 개발용 크롬을 `--disable-features=LocalNetworkAccessChecks`로 실행하세요. 로컬 주소로 띄울 때만 생기는 현상으로 보이며, 공개 도메인 운영 환경에서는 확인하지 않았습니다.

### 5. 화면 커스터마이징

발행된 파일은 이제 애플리케이션 것이므로 자유롭게 고칩니다. 주문서(`show`)와 결제 준비(`prepare`)는
컨트롤러의 `product()` 하나에서 상품을 가져옵니다. 주석이 달린 샘플 상품을 데이터베이스 조회로 바꾸면 됩니다.

```php
// app/Http/Controllers/PortOneCheckoutController.php
private function product(Request $request): object
{
    // Replace this sample product with your product from the database,
    // e.g. return Product::findOrFail($request->input('product'));
    return (object) ['id' => 1, 'name' => 'Order A', 'price' => 10000];
}
```

상품 상세 화면에서 `route('portone.checkout', ['product' => $product->id])`로 링크하면 주문서가 그 상품을 보여 주고,
버튼을 누르면 상품 ID와 결제 수단만 `prepare`로 전송됩니다. 금액·주문명은 언제나 서버의 상품에서 정해집니다.
`composer serve`의 워크벤치 샘플 상점이 이 한 곳만 고친 예시입니다([docs/TESTING.md](docs/TESTING.md) §1.2).

> `complete` 액션은 요청의 금액을 무시하고 서버 레코드 기준으로 검증하므로, 클라이언트 값을 조작해도 안전합니다.

## 서버 API

자신만의 UI·플로우를 만들거나 스텁 없이 직접 제어할 때 `Billable`이 제공하는 메서드를 사용합니다.

### 결제 준비 → 확정

```php
// 1) 결제 레코드 사전 생성 (PortOne 호출 없음, 상태 PENDING)
$payment = $user->preparePayment(10000, 'Order A');

// 2) 브라우저 SDK에 전달할 값
$params = $payment->checkoutParameters();
// [
//   'paymentId' => '...',   // PortOne 결제 식별자로 그대로 사용
//   'orderName' => 'Order A',
//   'totalAmount' => 10000,
//   'customerId' => '...',
// ]

// 3) 구매자가 브라우저에서 결제한 뒤 서버에서 검증·확정
$paid = $user->completePayment($payment->payment_id);
// $paid->status === 'PAID'
```

실결제액이 준비 금액과 다르면 `completePayment()`는 결제를 자동으로 전액 취소하고
`AmountMismatchException`을 던집니다([결제 금액 불일치 자동 취소](#결제-금액-불일치-자동-취소)).

### 환불

```php
// 전액 환불
$user->refund($payment->payment_id, '구매자 요청');

// 부분 환불 (금액 지정)
$user->refund($payment->payment_id, '부분 환불', 3000);
```

전액 환불되면 `CANCELLED`, 일부만 환불되면 `PARTIALLY_CANCELLED`가 되며
`cancelled_amount`에 누적 환불액이 저장됩니다.

### 결제 내역 조회

```php
// 최신순 결제 목록
$payments = $user->payments()->latest()->get();

// 단건 조회 (다른 사용자의 payment_id는 조회되지 않음)
$payment = $user->findPayment($paymentId);
```

### 고객 ID

```php
$user->hasPortOneId();                  // bool
$user->portOneId();                     // ?string
$user->createOrGetPortOneCustomerId();  // string (없으면 생성)
```

`preparePayment()`를 호출하면 고객 레코드는 자동으로 생성되므로
보통은 직접 호출하지 않아도 됩니다.

## 웹훅

웹훅 라우트는 패키지가 자동 등록합니다 (기본 `POST portone/webhook`, CSRF 제외).
서명은 `cable8mm/portone-php`의 검증기로 확인하며, 검증 성공 시에만 이벤트가 발생합니다.

```php
use Cable8mm\LaravelPortone\Events\WebhookReceived;
use Illuminate\Support\Facades\Event;

Event::listen(WebhookReceived::class, function (WebhookReceived $event) {
    $webhook = $event->webhook;     // 포트원 웹훅 객체
    $webhookId = $event->webhookId; // webhook-id 헤더
});
```

동작 요약:

- 서명 유효, 처음 받은 `webhook-id` → 웹훅 기록 → 처리 → (레코드가 바뀌었으면 결제 이벤트) → `WebhookReceived` 1건 발송 + `200` 빈 응답
- 서명 유효, 이미 처리된 `webhook-id` → `200` 빈 응답만. 레코드 변경·PortOne 조회·이벤트 없음
- 처리 실패(설정 누락·PortOne 오류) → 웹훅 기록을 실패로 표시, `WebhookFailed`만 발송, 요청은 오류로 끝나 PortOne이 다시 보냄
- 서명 무효·헤더 누락·타임스탬프 범위 초과 → `400`, 이벤트 없음
- `PORTONE_WEBHOOK_SECRET` 미설정 → `500`, 이벤트 없음
- `Transaction.Paid`는 결제를 확정하고([아래](#웹훅으로-결제-확정)), 취소 웹훅(`Transaction.Cancelled`·`Transaction.PartialCancelled`)은 결제 레코드를 PortOne과 맞춥니다([아래](#취소-웹훅과-결제-레코드-동기화)).
  `BillingKey.Issued`·`BillingKey.Deleted`는 빌링키 기록을 `ISSUED`·`DELETED`로 바꿉니다([빌링키 웹훅](#빌링키-웹훅)).
  `Subscription.*`·`Invoice.*`·`Customer.PaymentMethodRevoked`는 구독 기록에 반영합니다([구독 웹훅](#구독-웹훅)). 그 밖의 웹훅은 레코드를 읽거나 쓰지 않습니다
- 빌링키 웹훅의 `WebhookReceived` `webhook` 객체에는 빌링키 값이 그대로 들어 있습니다. 로그에 남기지 마세요

### 웹훅 기록

검증된 웹훅은 어떤 처리보다 먼저 `portone_webhooks`(`Cable8mm\LaravelPortone\Models\Webhook`)에 `webhook-id`마다 1건 기록됩니다.

| 컬럼           | 내용                                                          |
| -------------- | ------------------------------------------------------------- |
| `webhook_id`   | `webhook-id` 헤더 값 (유니크)                                 |
| `type`         | 웹훅 종류 (예: `Transaction.Cancelled`)                       |
| `body`         | 받은 그대로의 요청 본문 (`data.billingKey` 값만 `[REDACTED]`) |
| `attempts`     | 이 `webhook-id`를 받은 횟수                                   |
| `received_at`  | 처음 받은 시각                                                |
| `processed_at` | 처리를 마친 시각. 있으면 같은 `webhook-id`는 무시합니다       |
| `failed_at`    | 마지막 처리 실패 시각                                         |
| `failure`      | 마지막 처리 실패의 예외 클래스와 메시지                       |

- 처리(취소 웹훅의 레코드 동기화 등)와 `processed_at` 표시는 한 트랜잭션입니다. 같은 `webhook-id`가 동시에 오면 나중 요청은 앞 요청이
  끝날 때까지 기다린 뒤 아무것도 하지 않습니다.
- 처리가 실패하면 처리 내용은 롤백되고 `failed_at`·`failure`가 남으며, `WebhookFailed`(`webhookId`, `type`, `exception`)가 발송됩니다.
  다음 전달 때 다시 처리하고, 성공하면 `failed_at`·`failure`를 지웁니다.
- 리스너 예외는 처리 완료 뒤에 일어나므로 기록은 처리된 상태로 남습니다(같은 `webhook-id`는 다시 처리되지 않음).

처리된 기록은 `PORTONE_WEBHOOK_RETENTION_DAYS`(기본 90일)이 지나면 `model:prune`으로 지울 수 있습니다. 처리되지 않았거나 실패한 기록은 지우지 않습니다.
패키지는 스케줄을 등록하지 않으므로 앱에서 등록하세요.

```php
use Cable8mm\LaravelPortone\Models\Webhook;

Schedule::command('model:prune', ['--model' => [Webhook::class]])->daily();
```

### 결제 이벤트

결제 레코드의 상태가 바뀌면, 무엇이 바꿨든 **커밋 뒤에 한 번만** 아래 이벤트(`Cable8mm\LaravelPortone\Events\*`) 중 하나가 발송됩니다.
저장이 롤백되거나 바뀐 것이 없으면(이미 `PAID`인 결제의 재확정, 같은 상태의 재동기화, 다시 온 웹훅) 발송되지 않습니다.

| 이벤트                     | 언제                                                                           | 추가 속성                      |
| -------------------------- | ------------------------------------------------------------------------------ | ------------------------------ |
| `PaymentCompleted`         | `PAID`가 됨                                                                    |                                |
| `PaymentPartiallyRefunded` | `cancelled_amount`가 늘어 `PARTIALLY_CANCELLED`가 됨                           | `refundedAmount` (늘어난 금액) |
| `PaymentRefunded`          | `PAID`·`PARTIALLY_CANCELLED`가 `CANCELLED`가 됨                                | `refundedAmount`               |
| `PaymentAmountMismatched`  | `AMOUNT_MISMATCH_CANCELLED`(`wasCancelled` true)·`AMOUNT_MISMATCH`(false)가 됨 | `wasCancelled`                 |
| `PaymentDuplicated`        | `DUPLICATE_CANCELLED`·`DUPLICATE`가 됨                                         | `wasCancelled`                 |
| `PaymentExpired`           | `EXPIRED`가 됨                                                                 |                                |

모든 결제 이벤트(공통 부모 `PaymentEvent`)에는 저장 뒤의 `payment`, `paymentId`, 소유 모델 참조 `billableType`·`billableId`,
바꾼 진입점 `source`(`PaymentEventSource`)가 들어 있습니다.

| `source`       | 진입점                                                                                       |
| -------------- | -------------------------------------------------------------------------------------------- |
| `complete`     | `completePayment()`, `completeByPaymentId()`, 발행한 체크아웃(브라우저 복귀)                 |
| `webhook`      | `Transaction.Paid` 웹훅의 결제 확정, 취소 웹훅의 동기화, 구독·청구서 웹훅의 청구서 결제      |
| `expiry`       | 만료 확인 잡                                                                                 |
| `sync`         | `syncByPaymentId()`                                                                          |
| `refund`       | `refund()`                                                                                   |
| `charge`       | `chargeBillingKey()`                                                                         |
| `subscription` | 구독 동기화가 확정한 청구서 결제(`subscribe()` 등 구독 메서드, `portone:sync-subscriptions`) |

```php
use Cable8mm\LaravelPortone\Events\PaymentCompleted;

Event::listen(PaymentCompleted::class, function (PaymentCompleted $event) {
    Order::firstWhere('payment_id', $event->paymentId)?->markPaid();
});
```

웹훅 요청에서는 결제 이벤트가 `WebhookReceived`보다 먼저 발송됩니다. 웹훅 종류 자체에 반응하려면 `WebhookReceived`의 `webhook`을 보세요.

### 취소 웹훅과 결제 레코드 동기화

PortOne 콘솔이나 다른 시스템에서 환불하면 `Transaction.Cancelled`·`Transaction.PartialCancelled` 웹훅이 옵니다. 패키지는 서명을 검증한 뒤
**이벤트를 보내기 전에** PortOne에 결제를 다시 조회해 레코드를 맞춥니다. 레코드가 바뀌면 `PaymentRefunded`·`PaymentPartiallyRefunded`
(`AMOUNT_MISMATCH`였으면 `PaymentAmountMismatched`, `DUPLICATE`였으면 `PaymentDuplicated`)가 `source` = `webhook`으로 발송되고, `WebhookReceived` 리스너는 이미 갱신된 레코드를 읽습니다. 웹훅 내용이 아니라 PortOne 조회 결과(`amount.cancelled`)를 기준으로 합니다.

| 로컬 상태                    | PortOne 조회 결과                             | 결과                                                  |
| ---------------------------- | --------------------------------------------- | ----------------------------------------------------- |
| `PAID`·`PARTIALLY_CANCELLED` | `CANCELLED`, 취소 총액 = `amount`             | `CANCELLED`, `cancelled_amount` = 취소 총액           |
| `PAID`·`PARTIALLY_CANCELLED` | `PARTIAL_CANCELLED`, 0 < 취소 총액 < `amount` | `PARTIALLY_CANCELLED`, `cancelled_amount` = 취소 총액 |
| `AMOUNT_MISMATCH`            | `CANCELLED`, 취소 총액 = `paid_amount`        | `AMOUNT_MISMATCH_CANCELLED`                           |
| `DUPLICATE`                  | `CANCELLED`, 취소 총액 = `paid_amount`        | `DUPLICATE_CANCELLED`                                 |
| 그 밖                        | 그 밖(아직 `PAID` 등)                         | 그대로. 결제 이벤트 없음, `WebhookReceived`만         |

- `refund()`와 같은 잠금을 쓰고 절대값으로 저장하므로 같은 웹훅이 여러 번 와도 결과가 같습니다.
- `PENDING`·`EXPIRED`·`CANCELLED` 레코드나 이 패키지가 만들지 않은 결제는 PortOne을 조회하지 않고 `WebhookReceived`만 보냅니다.
- `refund()`로 이미 반영한 취소의 웹훅은 레코드를 바꾸지 않으므로 결제 이벤트가 다시 나가지 않습니다.
- PortOne 조회가 실패하면(설정 누락 포함) `WebhookFailed`만 발송하고 웹훅 요청이 오류로 끝나 PortOne이 다시 보냅니다. 레코드는 그대로입니다.
- `amount`·`paid_at`·`paid_amount`는 바꾸지 않습니다.

웹훅 없이 같은 동기화를 하려면 `syncByPaymentId()`를 부르세요. 결제 ID만으로 레코드를 찾으며, 없으면 `PaymentNotFoundException`입니다.

```php
use Cable8mm\LaravelPortone\PaymentOperations;

$payment = app(PaymentOperations::class)->syncByPaymentId($paymentId);
```

### 웹훅으로 결제 확정

`Transaction.Paid` 웹훅을 받으면 패키지가 웹훅 데이터의 결제 ID로 결제를 확정합니다. `completeByPaymentId()`와 같은 규칙(잠금, 이미 확정된
결제는 그대로, 금액 불일치 자동 취소)이며, PortOne에 다시 조회해 검증하므로 웹훅 내용만 믿고 상태를 바꾸지 않습니다. 앱 코드는 필요 없습니다.

- `PENDING`·`EXPIRED` 레코드가 결제·금액 일치면 `PAID`, `PaymentCompleted`(`source` = `webhook`)
- 이미 브라우저 복귀로 확정된 결제면 바뀌는 것이 없어 `PaymentCompleted`가 다시 나가지 않음
- PortOne이 아직 결제되지 않았다고 하거나 이 패키지가 만들지 않은 결제면 그대로 두고 웹훅 처리는 성공
- 금액이 다르면 금액 불일치 규칙대로 저장하고 웹훅 처리는 성공
- 한 번만 결제되는 모델의 두 번째 결제면 중복 결제 규칙대로 저장하고 웹훅 처리는 성공
- PortOne 조회 실패·설정 누락이면 `WebhookFailed`, 요청 실패, PortOne이 다시 보냄

웹훅 없이 결제 ID만으로 확정하려면 `PaymentOperations::completeByPaymentId()`를 부르세요. 결제가 없으면 `PaymentNotFoundException`입니다.

## 결제 상태

`portone_payments.status`는 다음 중 하나입니다.

- `PENDING` → `PAID` → `PARTIALLY_CANCELLED` → `CANCELLED`
- `PAID`에서 바로 `CANCELLED` (전액 환불)도 가능
- `CANCELLED`는 최종 상태입니다
- 버려진 결제: `PENDING` → `EXPIRED`. 만료 뒤에 결제되면 `completePayment()`로 `EXPIRED` → `PAID` 복구
- `EXPIRED`는 환불할 수 없습니다 (`InvalidPaymentStatusException`)
- 금액 불일치: `PENDING`·`EXPIRED` → `AMOUNT_MISMATCH_CANCELLED`(자동 취소 성공) 또는 `AMOUNT_MISMATCH`(자동 취소 실패).
  두 상태는 환불할 수 없습니다. `AMOUNT_MISMATCH`를 PortOne 콘솔에서 취소하면 [취소 동기화](#취소-웹훅과-결제-레코드-동기화)가
  `AMOUNT_MISMATCH_CANCELLED`로 바꿉니다
- 중복 결제: 한 번만 결제되는 모델의 `PENDING`·`EXPIRED` → `DUPLICATE_CANCELLED`(자동 취소 성공) 또는 `DUPLICATE`(자동 취소 실패).
  두 상태는 환불할 수 없습니다. `DUPLICATE`를 PortOne 콘솔에서 취소하면 [취소 동기화](#취소-웹훅과-결제-레코드-동기화)가
  `DUPLICATE_CANCELLED`로 바꿉니다
- PortOne 콘솔 등에서 환불한 결제는 취소 웹훅이나 `syncByPaymentId()`로 `PARTIALLY_CANCELLED`·`CANCELLED`가 됩니다

`paid_amount`는 **PortOne이 알려 준 실결제액**입니다. PAID로 확정할 때와 금액 불일치·중복 결제 때 저장하므로, 상태와 상관없이
`paid_amount` 하나로 실결제액을 볼 수 있습니다. `PENDING`·`EXPIRED`처럼 PortOne이 아직 실결제액을 알려 주지 않은 결제만 `null`입니다.
환불해도 `paid_amount`는 바뀌지 않고, 환불액은 `cancelled_amount`에 쌓입니다.

### 영수증 URL

`receipt_url`은 그 레코드에 마지막으로 쓴 PortOne 조회가 알려 준 **영수증 URL**(`receiptUrl`)입니다. 결제 확정, 금액 불일치·중복 결제 저장,
취소 동기화(취소 웹훅·`syncByPaymentId()`), 빌링키 결제가 조회 결과와 함께 저장합니다. 조회에 영수증 URL이 없으면 이전 값을 그대로 두고,
조회 없이 쓰는 `refund()`는 바꾸지 않습니다. 저장되기 전(`PENDING`·`EXPIRED`)에는 `null`입니다.

```php
$payment = $user->findPayment($paymentId);

$payment->receipt_url; // ?string, 구매자에게 보여 줄 PortOne 영수증 링크
```

## PortOne 원본 결제 응답 보기

자동 테스트에 쓸 실제 PortOne 응답을 기록하거나 결제를 들여다볼 때 씁니다.

```bash
php artisan portone:payment {paymentId}        # 개인정보·카드·계좌 정보를 가린 JSON
php artisan portone:payment {paymentId} --raw  # 가리지 않은 원본 JSON
```

기본 출력은 다음 키의 값을 깊이와 상관없이 `[REDACTED]`로 바꿉니다. 키는 남겨 두므로 응답 구조는 실제와 같습니다.

- 고객 개인정보: `name`, `birthYear`, `birthMonth`, `birthDay`, `gender`, `email`, `phoneNumber`, `address`, `zipcode`, `customerIdentityNumber`
- 카드 식별 정보: `number`, `bin`, `approvalNumber`
- 계좌 식별 정보: `accountNumber`, `remitteeName`, `remitterName`, `depositorName`
- PG 원본 응답: `pgResponse` (JSON 문자열이라 통째로 가림. 카드번호·승인번호 포함)
- 접속·전달 기록: `ipAddress`, `userAgent`, `receiptUrl`, `webhooks`(웹훅 전달 기록, 서명 헤더 포함)
- 빌링키 결제의 빌링키: `billingKey` (**`--raw`에서도 가립니다**)

`name`은 키 이름으로 가리므로 카드사 상품명처럼 개인정보가 아닌 `name`도 가려집니다. `--raw` 출력은 기록·공유하지 마세요.
`--raw`가 가리는 것은 `billingKey`뿐이며, 코드에서는 `PaymentResponseRedactor::redactBillingKey()`가 같은 일을 합니다.

코드에서는 `PortOneGateway::paymentResponse($paymentId)`가 원본 배열을 돌려주고, `PaymentResponseRedactor::redact()`로 같은 방식으로 가릴 수 있습니다.

```php
use Cable8mm\LaravelPortone\PaymentResponseRedactor;
use Cable8mm\LaravelPortone\PortOneGateway;

$response = app(PortOneGateway::class)->paymentResponse($paymentId);
$safe = app(PaymentResponseRedactor::class)->redact($response);
```

## 결제 금액 불일치 자동 취소

브라우저가 `requestPayment()`에 넣는 금액은 구매자가 바꿀 수 있습니다. 그러면 PortOne에서는 결제가 `PAID`인데
금액이 서버가 준비한 금액(`amount`)과 다릅니다. 패키지는 이 결제를 그냥 두지 않고 PortOne에서 **실결제액 전액**을
취소합니다. 앱 코드가 PortOne API를 직접 부를 필요가 없습니다.

`completePayment()`가 PortOne 조회 결과 `PAID`이면서 금액이 다른 결제를 만나면:

1. PortOne에 전액 취소를 요청합니다. 사유는 `PORTONE_AMOUNT_MISMATCH_CANCEL_REASON`
   (기본값 `결제 금액 불일치로 자동 취소`)입니다.
2. 결과를 레코드에 저장합니다. 준비 금액(`amount`)과 `paid_at`은 바꾸지 않습니다.

   | 결과      | `status`                    | `paid_amount` | `cancelled_amount` |
   | --------- | --------------------------- | ------------- | ------------------ |
   | 취소 성공 | `AMOUNT_MISMATCH_CANCELLED` | 실결제액      | 실결제액           |
   | 취소 실패 | `AMOUNT_MISMATCH`           | 실결제액      | `0`                |

3. `AmountMismatchException`을 던집니다.

```php
use Cable8mm\LaravelPortone\Exceptions\AmountMismatchException;

try {
    $user->completePayment($paymentId);
} catch (AmountMismatchException $e) {
    $e->paidAmount();   // PortOne 실결제액 (원)
    $e->wasCancelled(); // 자동 취소 성공 여부
    $e->getPrevious();  // 취소 실패 때 PortOne 예외, 성공이면 null
}
```

- 같은 결제를 다시 완료 요청하면(브라우저와 웹훅이 겹칠 때 등) PortOne을 다시 부르지 않고 저장된 레코드로 같은 예외를 던집니다.
- 만료 검사 잡(`portone:expire-pending`)도 같은 결제를 만나면 똑같이 자동 취소합니다. 취소가 성공하면 잡은 정상 종료하고,
  실패하면 `AMOUNT_MISMATCH`를 저장한 뒤 PortOne 예외로 실패 잡이 됩니다.
- `AMOUNT_MISMATCH`는 **운영자가 처리해야 하는 건**입니다. 패키지는 다시 시도하지 않습니다. 포트원 콘솔에서 결제를 확인해
  직접 취소하고 레코드를 정리하세요.

  ```php
  Payment::query()->where('status', 'AMOUNT_MISMATCH')->get();
  ```

## 중복 결제 자동 취소

주문처럼 **한 번만 결제되어야 하는 모델**은 구매자가 결제 창을 두 번 열어 둘 다 결제할 수 있습니다. 모델에서
`allowsOnlyOnePaidPayment()`가 `true`를 반환하게 하면 패키지가 두 번째로 결제된 건을 PortOne에서 **전액** 취소합니다.
기본값은 `false`입니다(사용자처럼 결제가 여러 번인 모델).

```php
class Order extends Model
{
    use Billable;

    public function allowsOnlyOnePaidPayment(): bool
    {
        return true;
    }
}
```

결제 확정(`completePayment()`, `completeByPaymentId()`, `Transaction.Paid` 웹훅, 만료 검사 잡)이 결제·금액 일치인 결제를 만났을 때,
같은 모델에 이미 `PAID`·`PARTIALLY_CANCELLED`·`CANCELLED`인 결제가 있으면:

1. `PAID`로 바꾸지 않고 PortOne에 전액 취소를 요청합니다. 사유는 `PORTONE_DUPLICATE_CANCEL_REASON`(기본값 `중복 결제로 자동 취소`)입니다.
2. 결과를 레코드에 저장하고 `PaymentDuplicated`(`wasCancelled`)를 보냅니다.

   | 결과      | `status`              | `paid_amount` | `cancelled_amount` | `paid_at` |
   | --------- | --------------------- | ------------- | ------------------ | --------- |
   | 취소 성공 | `DUPLICATE_CANCELLED` | 실결제액      | 실결제액           | 현재 시각 |
   | 취소 실패 | `DUPLICATE`           | 실결제액      | `0`                | 현재 시각 |

3. `completePayment()`·`completeByPaymentId()`는 `DuplicatePaymentException`을 던집니다. 웹훅 처리는 성공으로 끝나고, 만료 검사 잡은
   금액 불일치와 같이 취소가 실패했을 때만 PortOne 예외로 실패합니다.

```php
use Cable8mm\LaravelPortone\Exceptions\DuplicatePaymentException;

try {
    $order->completePayment($paymentId);
} catch (DuplicatePaymentException $e) {
    $e->paidAmount();   // PortOne 실결제액 (원)
    $e->wasCancelled(); // 자동 취소 성공 여부
    $e->getPrevious();  // 취소 실패 때 PortOne 예외, 성공이면 null
}
```

- 같은 모델의 결제 확정은 모델 단위로 잠가 차례로 처리하므로, 두 결제가 동시에 확정돼도 `PAID`는 하나뿐입니다.
- 웹훅·만료 검사처럼 결제 ID만으로 확정할 때는 결제 레코드의 `billable_type`·`billable_id`로 모델을 조회해 `allowsOnlyOnePaidPayment()`를
  부릅니다. 모델을 찾을 수 없으면 `false`로 봅니다.
- 이미 `DUPLICATE_CANCELLED`·`DUPLICATE`인 결제를 다시 확정하면 PortOne을 부르지 않고 레코드를 그대로 반환합니다.
- 구독 청구서 결제(`for_subscription`이 `true`)는 이 규칙에서 빠집니다. 어느 경로로 확정되든 `PAID`가 되고, 다른 결제의 판단에서 "이미 결제된 건"으로 세지 않습니다([구독](#구독)).
- `DUPLICATE`는 `AMOUNT_MISMATCH`처럼 **운영자가 처리해야 하는 건**입니다. 포트원 콘솔에서 취소하면 취소 웹훅이나 `syncByPaymentId()`가
  `DUPLICATE_CANCELLED`로 기록합니다.

## 빌링키 결제

구매자가 카드를 한 번 등록하면 받은 **빌링키**로 결제창 없이 서버에서 결제합니다. 빌링키 발급이 가능한 PortOne 채널이 필요합니다.
패키지는 서버 쪽 기록·확인·결제를 맡습니다. 브라우저의 발급 화면(`requestIssueBillingKey`)은 v0.8.0의 [빌링키 등록 스텁](#빌링키-등록-화면-스텁)으로
시작하거나 아래 1~3단계로 직접 만듭니다.

### 빌링키 등록 화면 (스텁)

`portone-stubs`(블레이드)와 `portone-stubs-react`(Inertia React)는 v0.8.0부터 로그인한 사용자가 카드를 등록하는 화면도 발행합니다([스텁 발행](#2-체크아웃-화면-설치-스텁-발행)).
빌링키 발급이 가능한 채널 키를 `PORTONE_BILLING_CHANNEL_KEY`에 설정하고 로그인 후 `/portone/billing-key`에 접속합니다.

| 라우트 (`auth` 미들웨어)        | 경로                                           | 액션                  |
| ------------------------------- | ---------------------------------------------- | --------------------- |
| `portone.billing-key`           | `GET /portone/billing-key`                     | `billingKey`          |
| `portone.billing-key.prepare`   | `POST /portone/billing-key/prepare`            | `prepareBillingKey`   |
| `portone.billing-key.completed` | `GET /portone/billing-key/completed/{issueId}` | `billingKeyCompleted` |

1. 화면은 [결제 수단](#3-결제-수단) 항목마다 버튼(카드는 `Register card`)과 상태(`Idle`)를 보여 줍니다. `PORTONE_STORE_ID`나 `PORTONE_BILLING_CHANNEL_KEY`가 비어 있으면 `Error` 상태이고 버튼이 비활성화됩니다.
2. 버튼을 누르면 `Loading` 상태가 되고 `POST portone.billing-key.prepare`(`payMethod` 전송)가 `prepareBillingKey()`로 `PENDING` 기록을 만들어 `BrowserBillingKeyRequest` 값
   (고른 항목의 `billingKeyMethod`와 간편결제면 `easyPay`, `forceRedirect: true`, 이 Issue ID의 `portone.billing-key.completed` 주소를 담은 `redirectUrl`)을 JSON으로 응답합니다.
3. 스크립트가 그 값을 그대로 `requestIssueBillingKey()`에 넘깁니다. 준비 요청이나 SDK 호출이 실패하거나 결제창을 닫고 돌아오면 `Error` 상태로 끝납니다.
4. 복귀하면 `billingKeyCompleted`가 쿼리를 `BillingKeyRedirectResult`로 읽습니다. 실패 복귀면 아무 기록도 건드리지 않고 `Failed`, 아니면 `completeBillingKey()`를
   불러 `Issued`(확정이 예외면 `Failed`)를 보여 줍니다.
5. 화면은 빌링키 값을 보여 주지 않습니다. 등록 이름은 컨트롤러 상수 `BILLING_KEY_ISSUE_NAME`(`Card registration`)이고, 바꿔서 쓰면 됩니다.

기본 설정에서는 카드만 등록합니다. 등록한 빌링키로 결제하거나 구독을 시작하는 코드는 앱이 부릅니다(아래 4단계, [구독](#구독)).

### 1. 발급 준비

```php
$record = $user->prepareBillingKey('정기 결제 카드'); // PortOne 호출 없음, 상태 PENDING

$record->issueParameters();
// ['issueId' => '...', 'issueName' => '정기 결제 카드', 'customerId' => '...']
```

`issue_id`는 패키지가 만든 고유 값(결제 ID와도 겹치지 않음)이고, 고객 레코드가 없으면 함께 만듭니다.

### 2. 브라우저에서 발급

`issueParameters()`를 `@portone/browser-sdk/v2`의 `requestIssueBillingKey()`에 넘깁니다. `cable8mm/portone-php`의
`BrowserBillingKeyRequest`로 값을 만들 수 있습니다.

```php
use Cable8mm\PortonePhp\Browser\BrowserBillingKeyRequest;

$issuance = $record->issueParameters();

$request = (new BrowserBillingKeyRequest(
    storeId: config('portone.store_id'),
    channelKey: $billingChannelKey, // 빌링키 발급이 가능한 채널
    billingKeyMethod: 'CARD',
    issueId: $issuance['issueId'],
    issueName: $issuance['issueName'],
    redirectUrl: route('billing-key.completed', ['issueId' => $issuance['issueId']]),
    customerId: $issuance['customerId'],
    forceRedirect: true,
))->toArray(); // 브라우저에서 PortOne.requestIssueBillingKey(request)로 호출
```

### 3. 발급 확정

리다이렉트 복귀에서 쿼리의 `billingKey`로 확정합니다. **실패 복귀에도 발급되지 않은 `billingKey`가 함께 오므로** `code`를 먼저 확인하세요.
`cable8mm/portone-php`의 `BillingKeyRedirectResult`가 실패면 `billingKey`를 `null`로 돌려줍니다.

```php
use Cable8mm\LaravelPortone\Exceptions\BillingKeyNotIssuedException;
use Cable8mm\PortonePhp\Browser\BillingKeyRedirectResult;

$redirect = BillingKeyRedirectResult::fromQuery($request->query());

if ($redirect->isFailure() || $redirect->billingKey === null) {
    // 발급 실패: $redirect->code, $redirect->message
} else {
    try {
        $record = $user->completeBillingKey($issueId, $redirect->billingKey); // ISSUED
    } catch (BillingKeyNotIssuedException $e) {
        // PortOne이 이 고객에게 발급하지 않았다고 함. 기록은 FAILED
    }
}
```

- `PENDING`·`FAILED` 기록만 PortOne에 빌링키를 조회합니다. PortOne이 그 기록의 고객·Issue ID로 발급했다고 하면 빌링키를 **애플리케이션 키로 암호화해**
  저장하고 `ISSUED`(`issued_at`)가 됩니다. 아니면 `FAILED`가 되고 `BillingKeyNotIssuedException`입니다. `FAILED` 기록은 다시 확정할 수 있습니다.
- 같은 빌링키로 이미 `ISSUED`인 기록은 PortOne을 부르지 않고 그대로 돌려줍니다. 다른 빌링키를 넘기면 아무것도 바꾸지 않고 `BillingKeyNotIssuedException`입니다.
- 내 범위에 그 Issue ID의 `PENDING`·`FAILED`·`ISSUED` 기록이 없으면 `BillingKeyNotFoundException`(PortOne 호출 없음)입니다.
- 빌링키는 `APP_KEY`로 암호화되므로 **`APP_KEY`를 바꾸면 저장된 빌링키를 꺼낼 수 없습니다.** 키를 교체할 때는 `APP_PREVIOUS_KEYS`를 설정하세요.

### 4. 빌링키로 결제

```php
$payment = $user->chargeBillingKey($issueId, 9900, '3월 이용료'); // PAID인 결제 레코드
$payment->billingKey; // 결제한 빌링키 기록 (Payment::billingKey() 관계, billing_key_id)
```

- `preparePayment()`처럼 `PENDING` 결제 레코드를 만들어 커밋한 뒤 PortOne `payWithBillingKey`(원화)를 요청하고, 성공하면 `completeByPaymentId()`와 같은 규칙으로
  확정합니다. 결제 이벤트의 `source`는 `charge`이고 영수증 URL도 저장됩니다.
- PortOne이 결제를 거절하면(PG 거절 등) 레코드는 `PENDING`으로 남고 PortOne 예외가 그대로 전달됩니다. 남은 `PENDING`은 [만료 검사](#결제-대기-건-만료와-정리)가 정리합니다.
- 금액이 0 이하이거나 주문명이 비면 `InvalidArgumentException`, `ISSUED`가 아니거나 내 것이 아닌 빌링키면 `InvalidBillingKeyException`입니다(둘 다 PortOne 호출·레코드 생성 없음). API Secret이 없으면 레코드를 만들기 전에 `ConfigurationException`입니다.
- `AmountMismatchException`·`DuplicatePaymentException`·`PaymentNotPaidException`은 `completePayment()`와 같습니다. 환불은 `refund()`로 같습니다.

### 5. 빌링키 삭제와 조회

```php
$record = $user->deleteBillingKey($issueId, '구매자 요청'); // PortOne에서 삭제 후 DELETED

$user->billingKeys()->where('status', 'ISSUED')->get(); // 최신순 빌링키 기록
```

`ISSUED`가 아니거나 내 것이 아닌 기록이면 `InvalidBillingKeyException`(PortOne 호출 없음)입니다. [구독](#구독)이 결제하는 빌링키도, 그 모델에
`INCOMPLETE`·`ACTIVE`·`PAST_DUE`·`PAUSED` 구독이 있으면 같은 예외로 거절합니다.

### 빌링키 기록과 이벤트

`portone_billing_keys`(`Cable8mm\LaravelPortone\Models\BillingKey`)는 발급 1건입니다.

| 컬럼                          | 내용                                                              |
| ----------------------------- | ----------------------------------------------------------------- |
| `issue_id`                    | Issue ID (유니크, PortOne `issueId`)                              |
| `billable_type`·`billable_id` | 소유 모델                                                         |
| `customer_id`                 | 발급한 고객 ID                                                    |
| `issue_name`                  | 발급 이름                                                         |
| `billing_key`                 | 암호화한 빌링키. 발급 전에는 `null`, 배열·JSON 변환에서 숨김      |
| `status`                      | `PENDING` → `ISSUED` → `DELETED`, `PENDING` → `FAILED` → `ISSUED` |
| `issued_at`·`deleted_at`      | 발급·삭제 시각                                                    |

기록이 `ISSUED`·`DELETED`가 되어 커밋되면 `BillingKeyIssued`·`BillingKeyDeleted`가 한 번 발송됩니다. 속성은 저장 뒤의 `billingKey`(기록, 평문 빌링키 없음)와
`source`(`BillingKeyEventSource`: 메서드 호출이면 `call`, 웹훅이면 `webhook`)입니다.

```php
use Cable8mm\LaravelPortone\Events\BillingKeyDeleted;

Event::listen(BillingKeyDeleted::class, function (BillingKeyDeleted $event) {
    // $event->billingKey->issue_id, $event->source
});
```

패키지는 빌링키 값을 로그, 이벤트, `portone:payment` 출력, `issueParameters()`, 웹훅 기록 어디에도 남기지 않습니다.

### 빌링키 웹훅

- `BillingKey.Issued`: PortOne에 빌링키를 조회해 Issue ID로 기록을 찾고, `PENDING`이면 `completeBillingKey()`와 같은 규칙으로 `ISSUED`(또는 `FAILED`)가 됩니다.
  브라우저 복귀가 앱에 닿지 않아도 기록이 맞춰집니다.
- `BillingKey.Deleted`: PortOne 콘솔 등에서 삭제한 빌링키의 `ISSUED` 기록이 `DELETED`가 됩니다. 구독이 결제하는 기록도 마찬가지입니다.
- 그 밖의 빌링키 웹훅(`BillingKey.Ready` 등)이나 맞는 기록이 없는 웹훅은 아무것도 바꾸지 않습니다. 조회 실패는 다른 웹훅처럼 `WebhookFailed`로 끝나고 PortOne이 다시 보냅니다.

### 테스트

`FakePaymentGateway`는 빌링키 API를 다루지 않습니다. 빌링키 흐름을 테스트하려면 `Cable8mm\LaravelPortone\BillingKeyGateway` 인터페이스를
구현한 가짜를 컨테이너에 바인딩하세요(`billingKeyInfo()`, `deleteBillingKey()`, `payWithBillingKey()`, `assertConfigured()`). 빌링키 결제의 확정 조회는
`PaymentGateway`(예: `FakePaymentGateway`)로 합니다.

## 구독

v0.9.0부터 구독은 **PortOne V2 구독**입니다. 결제 일정, 청구서, 결제는 PortOne이 관리하고, 패키지는 PortOne에 요청을 보낸 뒤 웹훅과 조회로
`portone_subscriptions`에 같은 상태를 기록합니다. 앱이 결제 시각마다 무언가를 실행할 필요는 없습니다.

### PortOne 준비

1. 빌링키 발급이 가능한 채널을 준비합니다.
2. 콘솔의 웹훅 설정에서 **웹훅 버전 `2024-04-25`**로 `https://<도메인>/portone/webhook`을 등록하고 `PORTONE_WEBHOOK_SECRET`을 설정합니다.
   `Customer.*`·`Subscription.*`·`Invoice.*` 웹훅은 이 버전에만 옵니다. 이 웹훅이 없으면 갱신 결제, 실패, 종료가 기록에 반영되지 않습니다.
3. [마이그레이션](#마이그레이션)을 실행하고, [스케줄](#재시도와-동기화-스케줄)과 큐 워커를 준비합니다.

### 상품

구독의 금액과 주기는 PortOne의 **구독 상품**이 정합니다. 콘솔에서 만들거나 `SubscriptionCatalog`로 만듭니다.

```php
use Cable8mm\LaravelPortone\SubscriptionCatalog;

$catalog = app(SubscriptionCatalog::class);

$catalog->createProduct('프리미엄', 9900, '1 MONTH', id: 'premium');  // 반복 상품 (원화)
$catalog->createProduct('가입비', 5000, id: 'setup-fee');             // 주기가 없으면 1회성 상품
$catalog->products();
$catalog->archiveProduct('setup-fee');                                // 보관한 상품은 새로 담을 수 없음
```

- 주기는 `<count> <unit>`이고 unit은 `DAY`·`WEEK`·`MONTH`·`YEAR`입니다.
- 한 구독에는 반복 상품이 하나 이상 있어야 하고, 반복 상품의 주기는 모두 같아야 합니다(PortOne 규칙).
- `SubscriptionCatalog`는 PortOne 응답 배열을 그대로 돌려주고 로컬에 아무것도 기록하지 않습니다. PortOne이 거절하면 `PortOneException`입니다.

### 할인과 쿠폰

할인(Discount)은 PortOne에 만들어 두고, 구독에 붙일 때 `Coupon`(할인 ID + 적용 기간 + 대상 상품)으로 지정합니다.

```php
use Cable8mm\LaravelPortone\Coupon;
use Cable8mm\LaravelPortone\DiscountDuration;

$catalog->createDiscount('첫 달 반값', 'PERCENT', 50, id: 'WELCOME50', redeemBy: now()->addMonth());
$catalog->createDiscount('1,000원 할인', 'AMOUNT', 1000, id: 'MINUS1000');
$catalog->discounts();
$catalog->archiveDiscount('MINUS1000');   // unarchiveDiscount()로 되돌림

$welcome = new Coupon('WELCOME50', DiscountDuration::once());
$loyal = new Coupon('MINUS1000', DiscountDuration::cycles(3), ['premium']); // 해당 상품에만
// DiscountDuration::forever()
```

- 패키지는 쿠폰을 보내기 전에 할인을 조회해, 없거나 보관되었거나 `redeemBy`가 지났으면 `InvalidCouponException`(`discountId()`)을 던집니다.
- 상품 대상 할인을 먼저 적용하고, 구독 전체 할인은 붙인 순서대로 남은 금액에 적용합니다(테스트 채널 관측).
- 한 할인은 구독 전체에 한 번, 상품 대상에 한 번까지만 붙일 수 있습니다.

### 구독 시작

빌링키가 이미 있으면([빌링키 결제](#빌링키-결제)) 서버에서 바로 시작합니다. PortOne이 첫 청구서를 바로 결제합니다.

```php
$subscription = $user->subscribe($issueId, '프리미엄', ['premium'], [$welcome], sendInvoiceEmail: true);
// ['premium' => 3, 'setup-fee']  상품 ID => 수량, 키 없는 항목은 수량 1
```

- 이름이나 항목이 비었거나 수량이 1보다 작으면 `InvalidArgumentException`, 내 `ISSUED` 빌링키가 아니면 `InvalidBillingKeyException`,
  PortOne이 거절하면 `PortOneException`입니다.
- PortOne에서 구독이 만들어진 뒤의 단계가 실패해도 PortOne 구독과 기록은 남습니다. 패키지는 해지하지 않으며, 이후 웹훅이나
  `portone:sync-subscriptions`가 기록을 채웁니다.
- PortOne 고객의 이름·이메일은 모델의 `portoneCustomerName()`·`portoneCustomerEmail()`(기본값 `name`·`email` 속성)입니다. 청구서 이메일은 이 주소로 갑니다.

### 사전 등록 (결제 수단을 브라우저에서 등록하며 시작)

빌링키가 없으면 `INCOMPLETE` 구독을 먼저 만들고, 구매자가 브라우저에서 결제 수단을 등록하면 PortOne이 첫 청구서를 결제하고 구독이 시작됩니다.
`PORTONE_BILLING_CHANNEL_KEY`가 필요합니다.

```php
$subscription = $user->preRegister('프리미엄', ['premium'], [$welcome]);
$registration = $subscription->registrationParameters(); // storeId, channelKey, subscriptionId, registrationSecret
```

```js
// 클릭 핸들러 안에서 바로 호출합니다. 먼저 await하면 KCP 창이 열리지 않을 수 있습니다.
PortOne.requestSubscriptionRegistration({
  ...registration,
  billingKeyMethod: "CARD",
  issueName: "프리미엄 구독",
  issueId: `subscription-${registration.subscriptionId}`,
  redirectUrl,
});
```

- `registrationSecret`은 로그인한 소유자의 화면에만 내려 주세요. 기록에는 암호화해 저장하고, 구독이 `INCOMPLETE`를 벗어나면 지웁니다.
- 브라우저 결과를 믿고 상태를 바꾸지 않습니다. 웹훅이 오면 `ACTIVE`가 되고 `SubscriptionStarted`·`PaymentCompleted`가 발송됩니다.
- 등록 화면 스텁은 제공하지 않습니다. PC에서는 SDK가 리다이렉트 없이 결과를 돌려줍니다. 모바일 흐름은 확인하지 않았습니다.

### 변경·일시정지·해지

구독 기록의 메서드가 PortOne에 요청한 뒤 기록을 다시 읽어 맞춥니다.

```php
$subscription = $user->subscriptions()->where('status', 'ACTIVE')->first(); // 최신순

$subscription->swap(['basic' => 1]);              // 항목 전체 교체
$subscription->updateQuantity('premium', 5);
$subscription->addProduct('extra-seat', 2);
$subscription->removeProduct('extra-seat');
$subscription->applyCoupon($loyal);
$subscription->removeCoupon('MINUS1000');         // 그 할인의 모든 적용을 제거
$subscription->changeBillingDate(now()->addDays(10));
$subscription->sendInvoiceEmails(false);
$subscription->changeBillingKey($newIssueId);     // 이 모델의 모든 구독에 적용

$subscription->cancel();                          // 다음 결제일에 종료 (ends_at)
$subscription->resume();                          // 종료 전에 해지 예약 취소
$subscription->pause();                           // 청구와 결제를 멈춤
$subscription->unpause();
$subscription->cancelNow();                       // 바로 종료, 되돌릴 수 없음
```

| 메서드                                        | 받는 상태                          |
| --------------------------------------------- | ---------------------------------- |
| `cancel()`, `resume()`, `changeBillingDate()` | `ACTIVE`·`PAST_DUE`                |
| `pause()`                                     | `ACTIVE`                           |
| `unpause()`                                   | `PAUSED`                           |
| 항목·쿠폰·이메일·빌링키 변경, `cancelNow()`   | `ENDED`·`EXPIRED`가 아닌 모든 상태 |

- 그 밖의 상태에서는 `InvalidSubscriptionStatusException`이고 PortOne에 요청하지 않습니다.
- 변경은 다음 결제부터 적용되며 일할 계산은 없습니다. 해지해도 환불하지 않습니다. 환불은 `refund()`로 하세요.
- `cancel()`의 종료일은 다음 결제일의 날짜(`Asia/Seoul`)이며, PortOne은 그날 0시에 구독을 끝냅니다. `resume()`은 그 전까지만 됩니다.
- `changeBillingDate()`는 오늘보다 뒤의 날짜만 받습니다(PortOne 규칙).

### 결제 실패와 재시도

PortOne은 실패한 청구서를 다시 결제하지 않습니다. `Invoice.PaymentFailed` 웹훅이 오면 패키지가 구독을 `PAST_DUE`로 바꾸고
`PORTONE_SUBSCRIPTION_RETRY_AFTER`(기본 `1,3,5`일)에 따라 재시도 시각(`next_retry_at`)을 정합니다. 마지막 재시도도 실패하면
PortOne에서 구독을 해지하고 `EXPIRED`로 둡니다. 재시도가 성공하면 `ACTIVE`로 돌아옵니다.

`PAST_DUE` 구독의 카드가 문제라면 새 빌링키를 발급받아 `changeBillingKey()`로 결제 카드를 바꾸세요.
PortOne 콘솔 등에서 구독 고객의 결제 수단을 지우면(`Customer.PaymentMethodRevoked`) 다시 지정하기 전까지 결제가 되지 않습니다.

### 재시도와 동기화 스케줄

패키지는 스케줄을 등록하지 않습니다. 앱의 스케줄러에 등록하고 큐 워커를 띄우세요.

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('portone:retry-subscriptions')->hourly();  // 때가 된 PAST_DUE 청구서 재시도
Schedule::command('portone:sync-subscriptions')->daily();    // 놓친 웹훅을 조회로 맞춤
```

- `portone:retry-subscriptions`: `next_retry_at`이 지난 `PAST_DUE` 구독마다 잡(`Jobs\RetrySubscription`)을 큐에 넣습니다(PortOne 호출 없음).
  실행 간격이 재시도가 늦어질 수 있는 최대 시간입니다. PortOne이 재시도 요청을 거절하면 결제 실패 1회로 셉니다.
- `portone:sync-subscriptions`: `ENDED`·`EXPIRED`가 아닌 구독을 PortOne에서 다시 읽고, 결제됐는데 결제 레코드가 없는 청구서를 기록합니다.
  한 건이 실패해도 계속하며, 실패가 있었으면 실패 코드로 끝납니다.
- 같은 구독의 작업은 **앱의 기본 캐시 저장소의 원자적 잠금**(`Cache::lock`, 300초)으로 차례로 실행합니다. 120초 넘게 기다리면 `LockTimeoutException`입니다.

### 구독 웹훅

| 웹훅                            | 반영                                                                            |
| ------------------------------- | ------------------------------------------------------------------------------- |
| `Subscription.*`                | PortOne 구독을 다시 읽어 기록을 맞춤                                            |
| `Invoice.Paid`                  | 청구서 결제를 결제 레코드로 만들고 `PAID`로 확정, 실패 횟수 초기화              |
| `Invoice.PaymentFailed`         | `PAST_DUE`와 재시도 시각, 또는 재시도 소진 시 해지·`EXPIRED`                    |
| `Invoice.Canceled`              | 재시도 중인 청구서면 재시도를 멈춤                                              |
| `Invoice.PaymentRefunded`       | 그 결제 레코드를 PortOne과 맞춤([취소 동기화](#취소-웹훅과-결제-레코드-동기화)) |
| `Invoice.Regenerated`           | PortOne 구독을 다시 읽어 기록을 맞춤                                            |
| `Customer.PaymentMethodRevoked` | 고객 기록의 구독 빌링키를 비움                                                  |

### 청구서 이메일 템플릿

청구서 이메일은 상점의 **활성 템플릿**이 있어야 발송됩니다.

```php
$template = $catalog->createInvoiceEmailTemplate([
    'name' => '청구서',
    'fromEmail' => ['type' => 'PORTONE'], // 없으면 PortOne이 거절합니다
    // 'logoImageUrl', 'senders', 'events' 등 PortOne 필드
]);
```

`invoiceEmailTemplates()`, `updateInvoiceEmailTemplate()`, `activateInvoiceEmailTemplate()`, `deactivateInvoiceEmailTemplate()`,
`deleteInvoiceEmailTemplate()`로 관리합니다.

### 구독 기록과 이벤트

`portone_subscriptions`(`Cable8mm\LaravelPortone\Models\Subscription`)는 PortOne 구독 1건의 기록입니다.

| 컬럼                                                  | 내용                                                        |
| ----------------------------------------------------- | ----------------------------------------------------------- |
| `billable_type`·`billable_id`                         | 소유 모델 (`billable()` 관계)                               |
| `portone_subscription_id`·`name`                      | PortOne 구독 ID, 구독 이름                                  |
| `status`                                              | `INCOMPLETE`·`ACTIVE`·`PAST_DUE`·`PAUSED`·`ENDED`·`EXPIRED` |
| `interval`·`ends_at`                                  | 주기, 종료 예정일(해지 예약)                                |
| `next_billing_at`·`last_billed_at`                    | 다음·마지막 결제 시각                                       |
| `discounts`·`send_invoice_email`                      | 할인 적용 목록(상태·남은 횟수), 청구서 이메일 여부          |
| `failed_invoice_id`·`failed_attempts`·`next_retry_at` | 실패한 청구서, 연속 실패 횟수, 재시도 시각                  |
| `end_reason`·`ended_at`                               | 종료 사유와 시각                                            |

항목은 `items()`(현재)와 `itemHistory()`(빠진 것 포함, `removed_at`)로 읽습니다.

청구서 결제는 `subscription_id`로 구독을 가리키는 결제 레코드(`for_subscription` `true`)가 되며, `allowsOnlyOnePaidPayment()`가 `true`인
모델에서도 중복 결제로 취소되지 않고 "이미 결제된 건"으로 세지 않습니다.

기록이 바뀌어 커밋되면 아래 이벤트(`Cable8mm\LaravelPortone\Events\*`, 공통 부모 `SubscriptionEvent`)가 변경마다 한 번 발송됩니다.
모두 저장 뒤의 `subscription`을 가집니다.

| 이벤트                        | 언제                                    | 추가 속성                |
| ----------------------------- | --------------------------------------- | ------------------------ |
| `SubscriptionStarted`         | `ACTIVE`로 시작함                       |                          |
| `SubscriptionRenewed`         | 두 번째 이후 청구서가 결제됨            |                          |
| `SubscriptionRenewalFailed`   | 청구서 결제가 실패해 `PAST_DUE`가 됨    | `attempt`, `nextRetryAt` |
| `SubscriptionExpired`         | 마지막 재시도까지 실패해 `EXPIRED`가 됨 |                          |
| `SubscriptionCancelled`       | 종료가 예약됨                           |                          |
| `SubscriptionResumed`         | 종료 예약이 취소됨                      |                          |
| `SubscriptionPaused`          | `PAUSED`가 됨                           |                          |
| `SubscriptionUnpaused`        | `PAUSED`에서 `ACTIVE`가 됨              |                          |
| `SubscriptionEnded`           | `ENDED`가 됨                            |                          |
| `SubscriptionUpdated`         | 항목, 결제일, 청구서 이메일 설정이 바뀜 |                          |
| `SubscriptionDiscountApplied` | 할인 적용이 추가됨                      | `discountId`             |
| `SubscriptionDiscountRemoved` | 할인 적용이 제거됨                      | `discountId`             |

## 결제 대기 건 만료와 정리

결제를 시작(`prepare`)하고 끝내지 않은 `PENDING` 결제는 그대로 쌓입니다. 패키지는 스케줄을
등록하지 않으므로, 앱의 스케줄러와 큐 워커로 정리합니다.

```php
// routes/console.php
use Cable8mm\LaravelPortone\Models\Payment;
use Illuminate\Support\Facades\Schedule;

Schedule::command('portone:expire-pending')->everyTenMinutes();
Schedule::command('model:prune', ['--model' => [Payment::class]])->daily();
```

- `portone:expire-pending`은 `PORTONE_PENDING_EXPIRE_AFTER`분보다 오래된 `PENDING` 결제마다
  확인 잡을 큐에 넣습니다(PortOne 호출 없음). 앱의 기본 큐 연결을 쓰므로 `queue:work`가 떠 있어야 합니다.
- 잡은 PortOne에 결제를 조회해 결제·금액 일치면 `PAID`, 결제되지 않았으면(`READY`·`FAILED`·
  `PAYMENT_NOT_FOUND`) `EXPIRED`로 바꾸고, 그 밖에는 그대로 둬서 다음 검사에서 다시 확인합니다.
  설정 누락이나 PortOne 실패는 실패 잡으로 남습니다.
- `EXPIRED`는 "확인 시점에 결제되지 않음"입니다. 같은 결제 ID로 나중에 결제될 수 있으므로
  (실제 관측), `completePayment()`를 부르거나 `Transaction.Paid` 웹훅이 오면 `PAID`로 복구됩니다.
- 잡은 레코드를 바꾼 뒤(커밋 뒤) 결과를 `source` = `expiry`인 [결제 이벤트](#결제-이벤트)로 알립니다. 바꾼 것이 없으면 보내지 않습니다.

  | 결과                                 | 이벤트                                     |
  | ------------------------------------ | ------------------------------------------ |
  | 미결제 확정 → `EXPIRED`              | `PaymentExpired`                           |
  | 뒤늦은 결제(금액 일치) → `PAID`      | `PaymentCompleted`                         |
  | 다른 금액으로 결제 → 자동 취소 규칙  | `PaymentAmountMismatched` (`wasCancelled`) |
  | 한 번만 결제되는 모델의 두 번째 결제 | `PaymentDuplicated` (`wasCancelled`)       |

  자동 취소가 실패하면(`wasCancelled` false, `AMOUNT_MISMATCH`) 이벤트를 보낸 다음 잡이 PortOne 예외로 실패합니다.

  ```php
  use Cable8mm\LaravelPortone\Events\PaymentExpired;

  Event::listen(PaymentExpired::class, function (PaymentExpired $event) {
      $order = Order::firstWhere('payment_id', $event->paymentId);
      $order?->markAbandoned();
  });
  ```

- `model:prune`은 `PORTONE_EXPIRED_RETENTION_DAYS`일이 지난 `EXPIRED` 결제만 지웁니다.
  결제된(`PAID`·`PARTIALLY_CANCELLED`·`CANCELLED`) 기록과 금액 불일치(`AMOUNT_MISMATCH_CANCELLED`·`AMOUNT_MISMATCH`)·중복 결제(`DUPLICATE_CANCELLED`·`DUPLICATE`) 기록은 절대 지우지 않습니다.
- 웹 요청(예: 관리자 화면의 버튼)에서 만료 검사를 바로 돌리려면 `Artisan::queue('portone:expire-pending')`를
  쓰세요. 패키지 명령은 콘솔에서만 등록되므로 웹 요청 안의 `Artisan::call()`은 "command does not exist"로 실패합니다.

## 예외

| 예외                                        | HTTP (스텁 기준) | 의미                                                                                     |
| ------------------------------------------- | ---------------- | ---------------------------------------------------------------------------------------- |
| `PaymentNotFoundException`                  | `422`            | 내 범위에 해당 `payment_id` 없음                                                         |
| `PaymentNotPaidException`                   | `422`            | PortOne에서 미결제 상태                                                                  |
| `AmountMismatchException`                   | `422`            | 서버 금액과 PortOne 실결제액 불일치. 결제는 자동 전액 취소됨(`wasCancelled()`)           |
| `DuplicatePaymentException`                 | `422`            | 한 번만 결제되는 모델에 이미 결제된 건이 있음. 결제는 자동 전액 취소됨(`wasCancelled()`) |
| `InvalidPaymentStatusException`             | —                | 결제되지 않았거나(`PENDING`·`EXPIRED`) 이미 전액 취소됐거나 금액 불일치·중복 결제를 환불 |
| `InvalidRefundAmountException`              | —                | 환불 금액이 0 이하이거나 환불 가능액 초과                                                |
| `BillingKeyNotFoundException`               | —                | `completeBillingKey()`에 내 범위의 발급 기록이 없는 Issue ID                             |
| `BillingKeyNotIssuedException`              | —                | PortOne이 이 고객에게 빌링키를 발급하지 않았다고 함(기록은 `FAILED`), 또는 다른 빌링키   |
| `InvalidBillingKeyException`                | —                | `ISSUED`가 아니거나 내 것이 아닌 빌링키를 삭제·결제·구독, 구독이 결제하는 빌링키를 삭제  |
| `InvalidSubscriptionStatusException`        | —                | 그 메서드가 받지 않는 상태의 구독에 변경 메서드나 `registrationParameters()` 호출        |
| `InvalidCouponException`                    | —                | 쿠폰의 할인이 없거나, 보관되었거나, 사용 기한이 지남                                     |
| `ConfigurationException`                    | `500`            | `api_secret` 등 필수 설정 누락                                                           |
| `PortOneException` (`cable8mm/portone-php`) | `500`            | PortOne API 실패 (원문 그대로 전달)                                                      |

## 테스트 도우미

앱의 테스트에서 PortOne 대신 쓸 가짜 게이트웨이입니다. PortOne에 요청하지 않고, 지정한 조회 응답을 돌려주며 호출을 기록합니다.

```php
use Cable8mm\LaravelPortone\Testing\FakePaymentGateway;

$gateway = FakePaymentGateway::bind() // 컨테이너의 PaymentGateway로 바인딩
    ->payment($paymentId, 'PAID', totalAmount: 10000, cancelledAmount: 0);

$user->completePayment($paymentId);
$user->refund($paymentId, '구매자 요청', 3000);

$gateway->assertLookedUp($paymentId, times: 1);
$gateway->assertCancelled($paymentId, fn (string $reason, ?int $amount) => $amount === 3000);
$gateway->assertNothingCancelled(); // 취소 요청이 없어야 할 때
```

- `payment($id, $status, $totalAmount, $cancelledAmount, $receiptUrl)`: 결제 ID별 조회 응답. `$status`는 PortOne 값(`PAID`, `PARTIAL_CANCELLED`, `CANCELLED`, `READY`, `FAILED` 등)입니다.
  `receiptUrl:`을 주면 조회 결과에 영수증 URL이 실려 결제 완료·취소 동기화가 `receipt_url`에 저장합니다. 주지 않으면 영수증 URL이 없는 조회입니다.
- 지정하지 않은 결제 ID는 PortOne이 모르는 결제로 봅니다. `lookup()`은 `PAYMENT_NOT_FOUND` 예외, 만료 확인 조회는 `found` false입니다.
- `failLookup($id, $exception)`, `failCancel($id, $exception)`: 조회·취소 실패. 실패한 취소 요청도 기록됩니다.
- `cancel()`은 기록만 하고 응답을 바꾸지 않습니다. 취소 뒤의 조회 결과가 필요하면 `payment()`로 다시 지정하세요.
- 확인 메서드: `assertLookedUp($id, ?times)`, `assertNotLookedUp($id)`, `assertNothingLookedUp()`, `assertCancelled($id, ?callback)`,
  `assertNotCancelled($id)`, `assertNothingCancelled()`. 기록은 `lookupCount(?id)`, `cancellations()`로 읽습니다.
- PHPUnit이 필요하므로 테스트에서만 쓰세요.

### 서명된 웹훅 보내기

`InteractsWithPortOneWebhooks`를 테스트 케이스에 넣으면 설정된 `PORTONE_WEBHOOK_SECRET`으로 서명한 웹훅을 패키지 웹훅 경로로 보냅니다.
서명은 `cable8mm/portone-php`의 `WebhookSigner`로 만들므로 실제 웹훅처럼 검증, 이벤트 발송, 취소 동기화를 모두 거칩니다.

```php
use Cable8mm\LaravelPortone\Testing\InteractsWithPortOneWebhooks;

class RefundListenerTest extends TestCase
{
    use InteractsWithPortOneWebhooks;

    public function test_cancelled_webhook(): void
    {
        $this->postPortOneWebhook('Transaction.Cancelled', $paymentId, ['cancellationId' => 'c-1'])->assertOk();
    }
}
```

본문의 `data`에는 결제 ID와 `PORTONE_STORE_ID`가 들어가고, 세 번째 인자가 같은 키를 덮어씁니다.

### 로컬에서 웹훅 재전송

공개 주소(ngrok 등) 없이 로컬 앱의 웹훅 흐름을 확인할 때 씁니다. 서명한 웹훅을 `APP_URL` 아래 웹훅 경로로 **HTTP 전송**하므로 앱이 떠 있어야 합니다.

```bash
php artisan portone:webhook-replay Transaction.Cancelled <paymentId>
php artisan portone:webhook-replay Transaction.PartialCancelled <paymentId> --data='{"cancellationId":"c-1"}'
```

- `transactionId`는 PortOne 결제 조회로 가져오므로 `PORTONE_API_SECRET`이 필요합니다. `--data`의 JSON 객체는 `data`에 더해집니다.
- 응답 상태를 출력하며, 2xx가 아니면 실패 코드로 끝납니다.
- **운영(`production`) 환경에서는 `--force` 없이 실행되지 않습니다.**

## 실서비스 적용 전 확인 사항

### 검증된 범위

포트원 **테스트 채널(NHN KCP, 간편결제는 카카오페이)**, 결제 수단 **카드(`CARD`)와 카카오페이 간편결제**, 통화 **원화(`KRW`)**, `@portone/browser-sdk` `0.1.13`에서
사람이 결제창을 직접 조작하는 live 테스트로 확인했습니다.

- 체크아웃 스텁: 주문서 → 결제창 → 결제 완료 → 주문 완료 화면 / 결제창 닫기 → `Error`
- 서버 검증: 금액·주문명은 서버의 상품에서만 정해지고, `completePayment()`가 PortOne 조회로 상태와 금액을 확인
- 전액 취소, 여러 번 나눠 하는 부분 취소, PortOne이 거절한 취소
- 금액 불일치 자동 취소: `completePayment()`와 만료 검사 모두 PortOne에서 `CANCELLED`로 바뀜
- 웹훅 서명 검증과 `WebhookReceived` 발송 (cloudflared 터널 공개 URL)
- 포트원 콘솔에서 한 부분 취소·전액 취소가 웹훅으로 결제 레코드에 반영됨(`PARTIALLY_CANCELLED` 300원 → `CANCELLED` 1,000원, 이벤트 전에 갱신)
- `portone:webhook-replay`로 보낸 서명 웹훅이 앱의 검증을 통과하고 취소 동기화가 실행됨
- 결제 대기 건 만료: 결제창을 연 적 없음 `PAYMENT_NOT_FOUND`, 결제창이 열려 있음 `READY`, 닫음 `FAILED`,
  같은 결제 ID로 나중에 결제됨 `PAID`
- 만료 확인 결과 이벤트: 뒤늦은 결제 `PaymentCompleted`, 창 닫기·결제창 미오픈 `PaymentExpired` (`source` = `expiry`)
- 브라우저 복귀로 확정한 결제에 `Transaction.Paid` 웹훅이 다시 와도 `PaymentCompleted`는 한 번만 발송됨, 웹훅만 온 결제는 `source` = `webhook`으로 확정됨
- 한 번만 결제되는 모델의 두 번째 결제가 PortOne에서 자동 취소됨
- 결제된 건과 그 취소 건의 `receipt_url`이 저장됨
- 빌링키(카드) 발급 → 확정 → 빌링키 결제 1회 → 삭제, PortOne에서 삭제한 빌링키의 `BillingKey.Deleted` 웹훅으로 기록이 `DELETED`가 됨,
  PG가 거절하는 빌링키 결제의 PortOne 응답
- 빌링키 등록 스텁: 발행한 블레이드 화면으로 카드 등록 → `Issued`(기록 `ISSUED`) / 결제창 닫기 → `Failed`, 발행한 React 페이지로 카드 등록 → `Issued`
- React 체크아웃 스텁으로 결제 완료
- 블레이드 체크아웃 스텁의 간편결제(`EASY_PAY`): 카카오페이 테스트 채널에서 결제 완료. NHN KCP 테스트 채널은 `DR02`로 거절
- PortOne 구독: 두 상품으로 시작(첫 청구서 `PAID`), 브라우저 사전 등록(PC) → 웹훅으로 `ACTIVE`, 동기화,
  청구서 결제·실패 웹훅과 재시도 1회, 수량 변경·상품 교체·할인·일시정지·해지 예약·재개·결제일 변경·즉시 해지,
  상품·할인·청구서 이메일 템플릿 생성

**검증하지 않은 것**: 예정된 정기 결제(두 번째 이후)의 웹훅, 모바일의 구독 사전 등록, 청구서 이메일의 실제 수신, 운영(live) 채널, KCP·카카오페이 외 PG, 카카오페이 외 간편결제와 가상계좌 등 다른 결제 수단, `easy_pay_available_pay_methods`의 적용, 카드 외 빌링키 발급 수단, 원화 외 통화.

### 결제 수단·통화 바꾸기

카드와 간편결제는 [결제 수단](#3-결제-수단) 설정으로 고릅니다. 통화는 발행된 컨트롤러의 `CURRENCY`(`KRW`) 상수입니다.

`pay_methods`는 `CARD`와 `EASY_PAY` 항목을 위한 설정입니다. 가상계좌처럼 결제창을 닫은 뒤에 입금되는 수단은 스텁 흐름
(리다이렉트 복귀 → `completed`에서 바로 확정)과 만료 규칙이 그 수단에 맞는지 확인되지 않았습니다. 통화나 결제 수단을 바꾸면
위의 검증 범위를 벗어나므로, 테스트 채널에서 결제·취소·만료 흐름을 먼저 돌려 보세요.

### 운영 전환 체크리스트

1. 운영 채널의 `PORTONE_STORE_ID`·`PORTONE_CHANNEL_KEY`와 `PORTONE_API_SECRET`으로 바꿉니다.
2. 포트원 콘솔에 웹훅 URL(`https://<도메인>/portone/webhook`, 또는 `PORTONE_WEBHOOK_PATH`)을 등록하고
   `PORTONE_WEBHOOK_SECRET`을 설정합니다.
3. Vite `input`에 `resources/js/portone-checkout.js`(빌링키 등록 화면을 쓰면 `resources/js/portone-billing-key.js`도)를 넣고 `npm run build`합니다([프론트엔드 빌드](#2-체크아웃-화면-설치-스텁-발행)).
   빌링키 등록 화면을 쓰면 운영 채널의 `PORTONE_BILLING_CHANNEL_KEY`도 설정합니다.
4. 큐 워커와 스케줄러(`portone:expire-pending`, `model:prune`, 구독을 쓰면 `portone:retry-subscriptions`·`portone:sync-subscriptions`)를 운영합니다([결제 대기 건 만료와 정리](#결제-대기-건-만료와-정리), [구독](#구독)).
   구독을 쓰면 웹훅 버전이 `2024-04-25`인지 확인합니다.
5. 소액으로 **실결제 → 주문 완료 화면 → 부분 취소 → 전액 취소**를 직접 해 보고, 웹훅이 도착하는지
   확인합니다.

### 알려진 제약

- **출발 파일의 화면은 채널 키를 하나씩만 씁니다.** 별도 채널이 필요한 결제 수단은 한 화면에 함께 둘 수 없습니다([결제 수단](#3-결제-수단)).
- **구독은 PortOne의 규칙을 따릅니다.** 변경은 다음 결제부터 적용되고 일할 계산은 없으며, 해지해도 환불하지 않습니다. 환불은 `refund()`로 직접 하세요.
- **구독 화면(스텁)은 없습니다.** 구독 시작·사전 등록·변경·해지 화면은 앱이 만듭니다([구독](#구독)).
- **환불(취소) 화면은 없습니다.** 관리자 화면에서 `refund()`를 직접 호출하세요.
- **같은 초에 만들어진 결제**는 `payments()` 결과에서 순서가 정해지지 않습니다.
- **같은 `webhook-id`는 한 번만 처리**하지만, PortOne이 같은 사건을 다른 `webhook-id`로 보내면 `WebhookReceived`는 그때마다 발생합니다.
  `WebhookReceived` 리스너는 여러 번 실행돼도 안전하게 만드세요. 결제·빌링키 이벤트는 레코드가 바뀔 때만 발송되므로 이 문제가 없습니다.
- **취소 직후 로컬 저장 실패**: PortOne이 취소를 받아들인 뒤 DB 저장이 3번 연속 실패하면 예외가 발생하고,
  레코드는 취소 전 상태로 남아 PortOne과 어긋납니다. 이때 `refund()`를 다시 부르면 취소 요청이 다시 가므로(PortOne이 거절할 것으로 예상),
  레코드를 직접 바로잡아야 합니다.
- **패키지 명령은 콘솔에서만 등록**되므로 웹 요청에서는 `Artisan::queue()`를 쓰세요.

## 개발 및 테스트

이 패키지에 기여하거나 live/e2e 테스트를 직접 돌려보려면 [`docs/`](./docs)를 참고하세요.

- [`docs/CONVENTIONS.md`](./docs/CONVENTIONS.md) — 명령·CI·PR 체크리스트·코딩 규칙
- [`docs/TESTING.md`](./docs/TESTING.md) — 단위 테스트와 실제 포트원 연동(live/e2e) 실행법

```bash
composer analyse && composer test   # 오프라인 검증
```

## 라이선스

MIT
