<?php

use Digitalku\Core\Access\PermissionRegistry;
use Digitalku\Modules\Payment\Tests\Fixtures\User;
use Digitalku\Modules\Payment\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

const PAYMENT_SERVER_KEY = 'SB-Mid-server-Rahasia123';

/** @param  list<string>  $roles */
function paymentUser(array $roles = [PermissionRegistry::ADMIN]): User
{
    static $n = 0;
    $n++;
    app(PermissionRegistry::class)->sync();
    $user = User::create(['name' => 'User '.$n, 'username' => 'user'.$n, 'email' => "user{$n}@x.test", 'password' => 'Secret123']);
    $user->assignRole($roles);
    $user->enableTwoFactor('totp', ['aaaaa-bbbbb'], 'JBSWY3DPEHPK3PXP');

    return $user;
}

function paymentConfigure(bool $enabled = true): void
{
    settings()->set('payment.midtrans.enabled', $enabled);
    settings()->set('payment.midtrans.mode', 'sandbox');
    settings()->set('payment.midtrans.server_key', PAYMENT_SERVER_KEY);
}

/** @param  array<string, mixed>  $payload */
function paymentSign(array $payload, string $key = PAYMENT_SERVER_KEY): array
{
    $payload['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].$key);

    return $payload;
}
