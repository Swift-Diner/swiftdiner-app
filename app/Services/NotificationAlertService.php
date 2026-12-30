<?php

namespace App\Services;


use Exception;
use Illuminate\Http\Request;
use App\Models\NotificationAlert;
use App\Enums\SwitchBox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use App\Libraries\QueryExceptionLibrary;

class NotificationAlertService
{
    /**
     * @throws Exception
     */
    public function list() : \Illuminate\Database\Eloquent\Collection
    {
        try {
            return NotificationAlert::all();
        } catch (Exception $exception) {
            Log::info($exception->getMessage());
            throw new Exception(QueryExceptionLibrary::message($exception), 422);
        }
    }

    /**
     * @throws Exception
     */
    public function update(Request $request) : \Illuminate\Database\Eloquent\Collection
    {
        $type = $request->validate(['type' => ['required', Rule::in(['mail', 'sms', 'push_notification'])]])['type'];
        $alerts = NotificationAlert::all();
        $rules = [];
        foreach ($alerts as $alert) {
            $rules[$alert->id] = ['sometimes', 'nullable', 'string', 'max:10000'];
            $rules[$type.$alert->id] = ['required_with:'.$alert->id, Rule::in([SwitchBox::ON, SwitchBox::OFF])];
        }
        $values = $request->validate($rules);
        DB::transaction(function () use ($alerts, $values, $type) {
            foreach ($alerts as $alert) {
                if (array_key_exists($alert->id, $values) && isset($values[$type.$alert->id])) {
                    $alert->update([
                        $type.'_message' => $values[$alert->id] ?? '',
                        $type => $values[$type.$alert->id],
                    ]);
                }
            }
        });

        return $this->list();
    }
}
