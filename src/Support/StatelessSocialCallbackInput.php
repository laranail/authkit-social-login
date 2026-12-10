<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Support;

use SensitiveParameter;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * What a client with no session posts back to finish a social sign-in: the provider's `code`, and
 * the `state` and `binding` StatelessSocialRedirect handed it.
 *
 * StatelessSocialCallback takes this as a parameter instead of reading the framework request, so its
 * inputs are visible where it is called, and nothing from one request is held by the action. Until
 * 0.2 the action read all three from a Request injected into its constructor.
 *
 * `code` is never blank. `state` and `binding` are each a non-empty string or null; with
 * `api.binding.required` on, which is the default, the callback refuses an input missing either.
 * The code and the binding are secrets, so neither appears in a stack trace.
 */
final readonly class StatelessSocialCallbackInput
{
    public function __construct(
        #[SensitiveParameter]
        public string $code,
        public ?string $state = null,
        #[SensitiveParameter]
        public ?string $binding = null,
    ) {
        if (trim($code) === '') {
            throw new InvalidArgumentException(
                'laranail/authkit-social-login needs the authorization code the provider returned; it was blank.',
            );
        }

        if ($state === '' || $binding === '') {
            throw new InvalidArgumentException(
                'laranail/authkit-social-login takes a social callback `state` or `binding` as null or a non-empty string, not an empty one.',
            );
        }
    }

    /**
     * Read the input from the API callback request, once it has been validated.
     *
     * A `state` or `binding` that is absent, empty or not a string reads as null, which the callback
     * refuses while the binding is required. A missing or non-string `code` is refused here, so call
     * this after validating that `code` is present.
     */
    public static function fromRequest(Request $request): self
    {
        $code = $request->input('code');

        return new self(
            code: is_string($code) ? $code : '',
            state: self::presentString($request->input('state')),
            binding: self::presentString($request->input('binding')),
        );
    }

    private static function presentString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
