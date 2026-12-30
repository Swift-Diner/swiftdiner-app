<?php

namespace App\Models;

use App\Tenancy\RestaurantSettings;

use Dipokhalder\Settings\Facades\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class ThemeSetting extends Model implements HasMedia
{
    public const DEFAULT_PRIMARY_COLOR = '#1772FF';

    protected static function booted(): void
    {
        static::addGlobalScope('platform', RestaurantSettings::platformScope(...));
    }

    use InteractsWithMedia;

    protected $table = "settings";

    public static function branding(array $settings): array
    {
        $images = static::where('group', 'theme')
            ->whereIn('key', ['theme_logo', 'theme_favicon_logo', 'theme_footer_logo'])
            ->with('media')->get()->keyBy('key');
        $fallback = new static();
        $logo = $images->get('theme_logo') ?? $fallback;

        return [
            'theme_logo' => $logo->logo,
            'theme_logo_uploaded' => $logo->hasMedia('theme-logo'),
            'theme_favicon_logo' => ($images->get('theme_favicon_logo') ?? $fallback)->faviconLogo,
            'theme_footer_logo' => ($images->get('theme_footer_logo') ?? $fallback)->footerLogo,
            'theme_primary_color' => static::primaryColor($settings['theme_primary_color'] ?? null),
        ];
    }

    public static function ownedByRestaurant(Restaurant $restaurant): Builder
    {
        return static::withoutGlobalScope('platform')
            ->where('settingable_type', $restaurant->getMorphClass())
            ->where('settingable_id', $restaurant->id);
    }

    public static function restaurantBranding(Restaurant $restaurant, array $platformBranding): array
    {
        $settings = Settings::group('theme')->for($restaurant)->all();
        $logo = static::ownedByRestaurant($restaurant)->where('group', 'theme')
            ->where('key', 'theme_logo')->with('media')->first();
        $hasLogo = $logo?->hasMedia('theme-logo') ?? false;

        return array_replace($platformBranding, [
            'theme_logo' => $hasLogo ? $logo->logo : $platformBranding['theme_logo'],
            'theme_footer_logo' => $hasLogo ? $logo->logo : $platformBranding['theme_footer_logo'],
            'theme_logo_uploaded' => $hasLogo || $platformBranding['theme_logo_uploaded'],
            'theme_primary_color' => static::primaryColor($settings['theme_primary_color'] ?? null, $platformBranding['theme_primary_color']),
        ]);
    }

    public static function primaryColor(mixed $value, string $fallback = self::DEFAULT_PRIMARY_COLOR): string
    {
        return is_string($value) && preg_match('/\A#[0-9a-f]{6}\z/i', $value)
            ? strtoupper($value)
            : $fallback;
    }

    public function getLogoAttribute() : string
    {
        if (!empty($this->getFirstMediaUrl('theme-logo'))) {
            return asset($this->getFirstMediaUrl('theme-logo'));
        }
        return asset('images/theme/theme-logo.png');
    }

    public function getFaviconLogoAttribute() : string
    {
        if (!empty($this->getFirstMediaUrl('theme-favicon-logo'))) {
            return asset($this->getFirstMediaUrl('theme-favicon-logo'));
        }
        return asset('images/theme/theme-favicon-logo.png');
    }

    public function getFooterLogoAttribute() : string
    {
        if (!empty($this->getFirstMediaUrl('theme-footer-logo'))) {
            return asset($this->getFirstMediaUrl('theme-footer-logo'));
        }
        return asset('images/theme/theme-footer-logo.png');
    }
}
