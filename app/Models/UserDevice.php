<?php

namespace App\Models;

use App\Traits\BaseModel;
use Illuminate\Database\Eloquent\Model;

class UserDevice extends Model
{
    use BaseModel;

    /**
     * This table is the DEVICE registry — fingerprint and session binding. It
     * is not the push registry; that is `push_tokens`, which is keyed on the
     * token rather than the device because one browser profile holds one FCM
     * token no matter how many people sign in on it.
     *
     * `onesignal_player_id` used to live here and has been dropped. Keeping a
     * second, dead place to put a push identifier is how someone later wires a
     * notification to the wrong one.
     */
    protected $fillable = [
        'user_id',
        'device_id',
        'device_type',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected function casts()
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
