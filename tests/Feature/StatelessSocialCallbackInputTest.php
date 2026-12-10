<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;

/*
 * The input StatelessSocialCallback takes instead of a request. It is built at the edge, once, so a
 * value the callback could not use is refused there rather than somewhere inside the exchange.
 */

it('refuses a blank code', function (string $code): void {
    expect(fn () => new StatelessSocialCallbackInput(code: $code))
        ->toThrow(InvalidArgumentException::class, 'it was blank');
})->with(['empty' => '', 'whitespace' => "  \t"]);

it('refuses an empty state or binding, which is neither absent nor a value', function (array $arguments): void {
    expect(fn () => new StatelessSocialCallbackInput(...['code' => 'provider-code', ...$arguments]))
        ->toThrow(InvalidArgumentException::class, 'not an empty one');
})->with([
    'state'   => [['state' => '', 'binding' => 'b']],
    'binding' => [['state' => 's', 'binding' => '']],
]);

it('holds what it was given', function (): void {
    $input = new StatelessSocialCallbackInput(code: 'provider-code', state: 'state-1', binding: 'binding-1');

    expect($input->code)->toBe('provider-code')
        ->and($input->state)->toBe('state-1')
        ->and($input->binding)->toBe('binding-1')
        ->and(new StatelessSocialCallbackInput(code: 'provider-code'))
        ->state->toBeNull()
        ->binding->toBeNull();
});

it('reads the code, state and binding off a callback request', function (): void {
    $input = StatelessSocialCallbackInput::fromRequest(Request::create('/', 'POST', [
        'code'    => 'provider-code',
        'state'   => 'state-1',
        'binding' => 'binding-1',
        'user'    => '{"name":{"firstName":"Ada"}}',
    ]));

    expect($input)->toEqual(new StatelessSocialCallbackInput(code: 'provider-code', state: 'state-1', binding: 'binding-1'));
});

it('reads an absent, empty or non-string state or binding as missing', function (mixed $value): void {
    $parameters = ['code' => 'provider-code'];

    if ($value !== 'absent') {
        $parameters['state'] = $value;
        $parameters['binding'] = $value;
    }

    $input = StatelessSocialCallbackInput::fromRequest(Request::create('/', 'POST', $parameters));

    expect($input->state)->toBeNull()->and($input->binding)->toBeNull();
})->with(['absent' => 'absent', 'empty' => '', 'an array' => [['s']]]);

it('refuses a request with no usable code, so it is called after validation', function (array $parameters): void {
    expect(fn () => StatelessSocialCallbackInput::fromRequest(Request::create('/', 'POST', $parameters)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'missing'  => [[]],
    'an array' => [['code' => ['provider-code']]],
]);

it('keeps the code and the binding out of stack traces', function (): void {
    // Both are secrets: a code is redeemable until it is spent, and the binding is the client's proof
    // that it started the attempt. The state travels in a URL and is not.
    $sensitive = [];

    foreach ((new ReflectionMethod(StatelessSocialCallbackInput::class, '__construct'))->getParameters() as $parameter) {
        $sensitive[$parameter->getName()] = $parameter->getAttributes(SensitiveParameter::class) !== [];
    }

    expect($sensitive)->toBe(['code' => true, 'state' => false, 'binding' => true]);
});
