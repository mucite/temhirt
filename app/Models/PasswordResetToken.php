<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PasswordResetToken extends Model
{
    protected $table = 'password_reset_tokens';

    public $timestamps = false;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['id', 'user_id', 'expires_at', 'used_at', 'created_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * What is stored in place of the code. The code goes out by SMS and only its hash is kept, as
     * invite tokens are — a row read from the database, a backup or a log is not a live code.
     * Uppercased and trimmed first, so the code is accepted however it was typed.
     */
    public static function codeHash(string $code): string
    {
        return hash('sha256', strtoupper(trim($code)));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
