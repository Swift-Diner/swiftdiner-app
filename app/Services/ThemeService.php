<?php

namespace App\Services;


use Exception;
use App\Models\Restaurant;
use App\Models\ThemeSetting;
use App\Http\Requests\ThemeRequest;
use Illuminate\Support\Facades\Log;
use App\Libraries\QueryExceptionLibrary;
use Dipokhalder\Settings\Facades\Settings;

class ThemeService
{
    /**
     * @throws Exception
     */
    public function list()
    {
        try {
            return Settings::group('theme')->all();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(ThemeRequest $request, ?Restaurant $restaurant = null)
    {

        try {
            foreach ($request->safe()->only(['theme_logo', 'theme_favicon_logo', 'theme_footer_logo']) as $field => $file) {
                if (!$file) {
                    continue;
                }
                $collection = str_replace('_', '-', $field);
                $this->settings($restaurant)->set($field, '');
                $images = $restaurant ? ThemeSetting::ownedByRestaurant($restaurant) : ThemeSetting::query();
                $setting = $images->where('group', 'theme')->where('key', $field)->firstOrFail();
                $media = $setting->addMedia($file)->toMediaCollection($collection);
                $setting->clearMediaCollectionExcept($collection, $media);
            }
            if ($color = $request->validated('theme_primary_color')) {
                $this->settings($restaurant)->set('theme_primary_color', ThemeSetting::primaryColor($color));
            }
            return $this->list();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    private function settings(?Restaurant $restaurant): \Dipokhalder\Settings\Settings
    {
        $settings = Settings::group('theme');

        return $restaurant ? $settings->for($restaurant) : $settings;
    }
}
