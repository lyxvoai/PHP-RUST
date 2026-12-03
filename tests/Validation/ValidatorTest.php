<?php

declare(strict_types=1);

namespace Lyxvo\Tests\Validation;

use Lyxvo\Tests\Fixtures\CreateOrder;
use Lyxvo\Tests\Fixtures\OrderStatus;
use Lyxvo\Tests\TestCase;
use Lyxvo\Validation\ValidationException;
use Lyxvo\Validation\Validator;

final class ValidatorTest extends TestCase
{
    public function testConvertsFormStrings(): void
    {
        $o = new Validator()->validate(CreateOrder::class, [
            'item' => 'Kopi', 'qty' => '3', 'status' => 'shipped', 'gift' => 'on', 'address' => ['city' => 'Wonosobo'],
        ]);
        self::assertSame(3, $o->qty);
        self::assertSame(OrderStatus::Shipped, $o->status);
        self::assertTrue($o->gift);
        self::assertSame('Wonosobo', $o->address?->city);
        self::assertSame('ID', $o->address?->country);
    }

    public function testCollectsAllErrors(): void
    {
        try {
            new Validator()->validate(CreateOrder::class, [
                'item' => '  ', 'qty' => '0', 'email' => 'nope', 'status' => 'lost', 'tags' => ['a', 'b', 'c', 'd'], 'address' => ['city' => 'X'],
            ]);
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(422, $e->status);
            self::assertSame(['item', 'qty', 'email', 'status', 'tags', 'address.city'], array_keys($e->errors));
            self::assertSame(['Must be at least 1.'], $e->errors['qty']);
        }
    }

    public function testRequiredAndTypes(): void
    {
        try {
            new Validator()->validate(CreateOrder::class, ['qty' => 'many', 'gift' => 'maybe']);
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            self::assertSame(['Is required.'], $e->errors['item']);
            self::assertSame(['Must be a whole number.'], $e->errors['qty']);
            self::assertSame(['Must be true or false.'], $e->errors['gift']);
        }
    }

    public function testControllerReceivesValidatedInput(): void
    {
        $app = self::app();
        $ok = self::call($app, 'POST', '/orders/validated', ['content-type' => 'application/json'], '{"item":"Teh","qty":2}');
        self::assertSame(200, $ok->status);
        self::assertSame(['item' => 'Teh', 'qty' => 2, 'status' => 'paid', 'gift' => false, 'city' => null], self::json($ok));

        $bad = self::call($app, 'POST', '/orders/validated', ['content-type' => 'application/json', 'accept' => 'application/json'], '{"qty":500}');
        self::assertSame(422, $bad->status);
        $body = self::json($bad);
        self::assertSame(['Is required.'], $body['error']['fields']['item']);
        self::assertSame(['Must be at most 99.'], $body['error']['fields']['qty']);

        $html = self::call($app, 'POST', '/orders/validated', ['content-type' => 'application/x-www-form-urlencoded'], 'item=<b>x</b>&qty=0');
        self::assertSame(422, $html->status);
        self::assertStringContainsString('<strong>qty</strong>: Must be at least 1.', $html->body);
    }
}
