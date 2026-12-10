<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Simtabi\Laranail\AuthKit\Social\Services\ApiSignInAttempts;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SecondFactorRequired;
use Simtabi\Laranail\AuthKit\Social\Support\ResolvesIdentityProvider;
use Simtabi\Laranail\AuthKit\Social\Support\StatelessSocialCallbackInput;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialCallbackInterface;
use Simtabi\Laranail\AuthKit\Social\Contracts\StatelessSocialRedirectInterface;
use Simtabi\Laranail\AuthKit\Social\Exceptions\SocialProviderUnavailableException;

/**
 * Social sign-in for clients with no browser session.
 *
 * Two steps, because the authorization-code flow needs two: the client asks for a URL, opens it in a
 * system browser or web view, and posts back the `code` the provider returns. The alternative --
 * accepting a provider access token the client already holds -- is not offered, for the reason set
 * out on StatelessSocialCallback.
 */
abstract class AbstractApiSocialController
{
    use ResolvesIdentityProvider;

    public function __construct(
        private \Simtabi\Laranail\AuthKit\Contracts\IdentityProviderRegistryInterface $providers,
    ) {}

    /**
     * The URL the client should open to begin sign-in, and the `state` and `binding` it must post
     * back with the code.
     *
     * The binding is the client's proof that it started this attempt: keep it in memory, never in the
     * URL or a log, and send it only to the callback. Without the binding required, only `url` is set.
     */
    public function redirect(Request $request, StatelessSocialRedirectInterface $redirect): JsonResponse
    {
        $result = $redirect->execute(
            provider: $this->resolveProvider(request: $request),
            guard: $this->guard(),
        );

        $data = ['url' => $result->url];

        if ($result->state !== null && $result->binding !== null) {
            $data['state'] = $result->state;
            $data['binding'] = $result->binding;
        }

        return $this->private(new JsonResponse(data: [
            'status' => 'ok',
            'data'   => $data,
        ]));
    }

    /** Completes sign-in from the `code` the provider returned to the client, with its `state` and `binding`. */
    public function callback(Request $request, StatelessSocialCallbackInterface $callback): JsonResponse
    {
        $rules = ['code' => ['required', 'string']];

        if (ApiSignInAttempts::required()) {
            $rules['state'] = ['required', 'string', 'max:255'];
            $rules['binding'] = ['required', 'string', 'max:255'];
        }

        $request->validate(rules: $rules);

        try {
            $result = $callback->execute(
                provider: $this->resolveProvider(request: $request),
                guard: $this->guard(),
                input: StatelessSocialCallbackInput::fromRequest($request),
            );
        } catch (SecondFactorRequired $required) {
            // The same 202 and body a password sign-in gets with a factor enrolled, so a client
            // answers the challenge the one way whichever first factor it used.
            return $this->private(new JsonResponse(data: [
                'status' => 'mfa_required',
                'data'   => $required->challenge,
            ], status: 202));
        } catch (SocialProviderUnavailableException $exception) {
            report($exception);

            // 503, not 422: the client should retry, and the account is not the problem.
            return new JsonResponse(data: [
                'status'  => 'unavailable',
                'message' => __('laranail/authkit-social-login::messages.provider_unavailable'),
            ], status: 503);
        }

        if ($result === null) {
            // Deliberately not more specific. Distinguishing "this address is unverified" from
            // "this address belongs to someone else" tells an unauthenticated caller which
            // addresses have accounts.
            return new JsonResponse(data: [
                'status'  => 'error',
                'message' => __('laranail/authkit-social-login::messages.sign_in_failed'),
            ], status: 422);
        }

        return $this->private(new JsonResponse(data: [
            'status' => 'ok',
            'data'   => ['token' => $result->token],
        ]));
    }

    abstract protected function guard(): string;

    /** Both responses carry a secret: no cache, shared or private, may keep them. */
    private function private(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
