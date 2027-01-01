<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Validator;
use Symfony\Component\Mime\Address;
use Tests\TestCase;

uses(TestCase::class);

/**
 * An address from a public form ends up in "RCPT TO:<...>", so a line break inside would be a command of its own for the
 * mail server. egulias/email-validator accepted such addresses up to 4.0.5 (advisory of 2026-12-28); the form rule and the
 * mail address refused them all the same. This keeps it that way, whatever the library says.
 */
dataset('addresses with a line break', [
    'quoted local part' => ["\"a\r\nRCPT TO:<x@example.org>\"@example.org"],
    'comment' => ["a(b\r\nRSET)@example.org"],
    'domain literal' => ["a@[127.0.0.1\r\nRSET]"],
    'line feed only' => ["\"a\nRSET\"@example.org"],
]);

it('does not accept it from a form', function (string $address): void {
    expect(Validator::make(['email' => $address], ['email' => 'email'])->fails())->toBeTrue()
        ->and(Validator::make(['email' => $address], ['email' => 'email:rfc'])->fails())->toBeTrue();
})->with('addresses with a line break');

it('does not put it into a mail', function (string $address): void {
    expect(fn () => new Address($address))->toThrow(Exception::class);
})->with('addresses with a line break');
