<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Guest extends Model
{
    use HasFactory;

    protected $guarded = [];

    public static function tokensAr()
    {
        return self::where('is_active', 1)->where('locale','ar')->pluck('fb_token')->toArray();
    }

    public static function tokens()
    {
        return self::where('is_active', 1)->pluck('fb_token')->toArray();
    }

    public static function tokensEn()
    {
        return self::where('is_active', 1)->where('locale','en')->pluck('fb_token')->toArray();
    }

    /**
     * Tokens for the given push language, without losing guests whose locale
     * is a variant ("ar_EG", "ars", "en_US", "fr", ...).
     *
     * `tokensAr()`/`tokensEn()` only match the exact "ar"/"en" values, so the
     * ~55 guests stored with other locales never received post notifications.
     * Arabic variants go to the Arabic push, everything else to English (the
     * app falls back to English for unknown languages).
     *
     * @param  string  $locale  "ar" or "en"
     * @return array<int,string>
     */
    public static function tokensForPostLocale(string $locale): array
    {
        $query = self::query()
            ->where('is_active', 1)
            ->whereNotNull('fb_token')
            ->where('fb_token', '<>', '');

        if ($locale === 'ar') {
            $query->where('locale', 'like', 'ar%');
        } else {
            $query->where(function ($q) {
                $q->whereNull('locale')->orWhere('locale', 'not like', 'ar%');
            });
        }

        return $query->pluck('fb_token')->toArray();
    }
}
