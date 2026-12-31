<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Simtabi\Laranail\AuthKit\Social\Casts\IdentityProviderCast;
use Simtabi\Laranail\AuthKit\Social\Database\Factories\SocialFactory;

/**
 * @property-read (Model&Authenticatable)|null $socialable The account this identity belongs to.
 *     `morphTo()` can only say Model; the owner is always authenticatable, because
 *     `CreateSocialAccountAction` is the only writer and takes an `Authenticatable`, and every
 *     reader already hands the owner on through a native `?Authenticatable` type.
 */
class Social extends Model
{
    /** @use HasFactory<SocialFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'socialable_type',
        'socialable_id',
        'provider',
        'provider_id',
        'name',
        'nickname',
        'email',
        'avatar_url',
        'token',
        'refresh_token',
        'expires_at',
    ];

    /**
     * The tokens are decrypted when read, so without this `toArray()` and `toJson()` -- an API
     * resource, a log context, a user serialised with its identities -- would carry them in the clear.
     *
     * @var list<string>
     */
    protected $hidden = ['token', 'refresh_token'];

    public static function newFactory(): SocialFactory
    {
        return new SocialFactory;
    }

    /** @return MorphTo<Model, $this> */
    public function socialable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'provider'      => IdentityProviderCast::class,
            'token'         => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at'    => 'immutable_datetime',
        ];
    }
}
