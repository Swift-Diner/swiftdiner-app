<?php

namespace App\Services;


use Exception;
use App\Models\Language;
use Illuminate\Http\Request;
use App\Libraries\AppLibrary;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\LanguageRequest;
use App\Http\Requests\PaginateRequest;
use App\Libraries\QueryExceptionLibrary;
use Dipokhalder\Settings\Facades\Settings;
use App\Http\Requests\LanguageFileTextGetRequest;


class LanguageService
{
    protected $languageFilter = [
        'name',
        'code',
        'display_mode',
        'status',
    ];
    /**
     * @throws Exception
     */
    public function list(PaginateRequest $request)
    {
        try {
            $requests    = $request->all();
            $method      = $request->get('paginate', 0) == 1 ? 'paginate' : 'get';
            $methodValue = $request->get('paginate', 0) == 1 ? $request->get('per_page', 10) : '*';
            $orderColumn = $request->get('order_column') ?? 'id';
            $orderType   = $request->get('order_type') ?? 'desc';

            return Language::where(function ($query) use ($requests) {
                foreach ($requests as $key => $request) {
                    if (in_array($key, $this->languageFilter)) {
                        if ($key == "status") {
                            $query->where($key, $request);
                        } else {
                            $query->where($key, 'like', '%' . $request . '%');
                        }
                    }
                }
            })->orderBy($orderColumn, $orderType)->$method(
                $methodValue
            );
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function store(LanguageRequest $request)
    {
        try {
            if (!file_exists(base_path("resources/js/languages/{$request->code}.json"))) {
                copy(base_path("resources/js/languages/en.json"), base_path("resources/js/languages/{$request->code}.json"));
            }

            if (!file_exists(base_path("lang/{$request->code}"))) {
                mkdir(base_path("lang/{$request->code}"), 0755);
                $files = scandir(base_path("lang/en"));
                if (count($files) > 2) {
                    foreach ($files as $file) {
                        if ($file != '.' && $file != '..') {
                            copy(base_path("lang/en/{$file}"), base_path("lang/{$request->code}/{$file}"));
                        }
                    }
                }
            }

            $language = Language::create($request->safe()->except('image'));
            if ($request->image) {
                $language->addMediaFromRequest('image')->toMediaCollection('language');
            }

            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(LanguageRequest $request, Language $language): Language
    {
        try {
            $language->update($request->safe()->except('image'));
            if ($request->image) {
                $language->clearMediaCollection('language');
                $language->addMediaFromRequest('image')->toMediaCollection('language');
            }
            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function destroy(Language $language): void
    {
        try {
            if (Settings::group('site')->get("site_default_language") != $language->id) {
                if (!env('DEMO') && $language->id !== 1 && preg_match('/\A[a-zA-Z0-9_-]+\z/', $language->code)) {
                    AppLibrary::deleteDir(base_path("lang/{$language->code}"));
                    if (file_exists(base_path("resources/js/languages/{$language->code}.json"))) {
                        unlink(base_path("resources/js/languages/{$language->code}.json"));
                    }
                }
                $language->delete();
            } else {
                throw new Exception("Default language not deletable", 422);
            }
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function show(Language $language): Language
    {
        try {
            return $language;
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    /**
     * @throws Exception
     */
    public function fileList(Language $language): \Vanilla\Support\Collection|\IlluminateAgnostic\Str\Support\Collection|\IlluminateAgnostic\Collection\Support\Collection|\IlluminateAgnostic\StrAgnostic\Str\Support\Collection|\IlluminateAgnostic\ArrAgnostic\Arr\Support\Collection|\Illuminate\Support\Collection|\IlluminateAgnostic\Arr\Support\Collection
    {
        try {
            if (!preg_match('/\A[a-zA-Z0-9_-]+\z/', $language->code)) {
                return collect();
            }
            $i     = 0;
            $array = [];

            if (file_exists(base_path("resources/js/languages/{$language->code}.json"))) {
                $array[$i] = (object)[
                    'path' => base_path("resources/js/languages/{$language->code}.json"),
                    'name' => "{$language->code}.json"
                ];
                $i++;
            }

            if (file_exists(base_path("lang/{$language->code}"))) {
                $files = scandir(base_path("lang/{$language->code}"));
                if (count($files) > 2) {
                    foreach ($files as $file) {
                        if (preg_match('/\A[a-zA-Z0-9_-]+\.php\z/', $file)) {
                            $array[$i] = (object)[
                                'path' => base_path("lang/{$language->code}/{$file}"),
                                'name' => $file
                            ];
                            $i++;
                        }
                    }
                }
            }
            return collect($array);
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }


    public function fileText(LanguageFileTextGetRequest $request): array
    {
        return $this->readTranslation($this->translationPath($request->path, $request->name));
    }

    public function fileTextStore(Request $request): void
    {
        $input = $request->validate([
            'x_language_file_name' => ['required', 'string'],
            'x_language_file_path' => ['required', 'string'],
        ]);
        $path = $this->translationPath($input['x_language_file_path'], $input['x_language_file_name']);
        $content = $this->readTranslation($path);
        $changes = $request->except(array_keys($input));
        array_walk_recursive($content, function (&$value) use ($changes) {
            if (is_string($value) && is_string($replacement = $changes[str_replace(' ', '_', $value)] ?? null)) {
                $value = $replacement;
            }
        });

        $translation = str_ends_with($path, '.json')
            ? json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : '<?php'."\n\nreturn ".var_export($content, true).";";
        \Illuminate\Support\Facades\File::replace($path, $translation."\n");
        if (function_exists('opcache_invalidate') && str_ends_with($path, '.php')) {
            opcache_invalidate($path, true);
        }
    }

    private function readTranslation(string $path): array
    {
        return str_ends_with($path, '.json') ? json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : require $path;
    }

    private function translationPath(string $path, string $name): string
    {
        $resolved = realpath($path);
        $js = preg_match('/\A([a-zA-Z0-9_-]+)\.json\z/', $name, $matches)
            && $resolved === base_path("resources/js/languages/{$name}")
            && Language::where('code', $matches[1])->exists();
        if ($js) {
            return $resolved;
        }

        $code = basename(dirname($path));
        if ($resolved && preg_match('/\A[a-zA-Z0-9_-]+\.php\z/', $name) && preg_match('/\A[a-zA-Z0-9_-]+\z/', $code)
            && $resolved === base_path("lang/{$code}/{$name}") && Language::where('code', $code)->exists()) {
            return $resolved;
        }

        throw new Exception('Choose a translation file for an installed language.', 422);
    }
}
