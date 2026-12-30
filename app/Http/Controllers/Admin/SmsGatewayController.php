<?php

namespace App\Http\Controllers\Admin;


use Exception;
use Illuminate\Http\Request;
use App\Services\SmsGatewayService;
use App\Http\Requests\PaginateRequest;
use App\Http\Resources\SmsGatewayResource;


class SmsGatewayController extends AdminController
{

    private SmsGatewayService $smsGatewayService;

    public function __construct(SmsGatewayService $smsGatewayService)
    {
        parent::__construct();
        $this->smsGatewayService = $smsGatewayService;
    }

    public function index(
        PaginateRequest $request
    ): \Illuminate\Http\Response | \Illuminate\Http\Resources\Json\AnonymousResourceCollection | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory {
        try {
            return SmsGatewayResource::collection($this->smsGatewayService->list($request));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function update(
        Request $request
    ): \Illuminate\Http\Response | SmsGatewayResource | \Illuminate\Contracts\Foundation\Application | \Illuminate\Contracts\Routing\ResponseFactory {
        $type = $request->validate(['sms_type' => ['required', 'alpha_num']])['sms_type'];
        $className = 'App\\Http\\SmsGateways\\Requests\\'.ucfirst($type);
        abort_unless(class_exists($className), 422, 'Select a supported SMS gateway.');
        $gateway            = new $className;
        $validationRequests = $request->validate($gateway->rules());

        try {
            return new SmsGatewayResource($this->smsGatewayService->update(strtolower($type), $validationRequests));
        } catch (Exception $exception) {
            return response(['status' => false, 'message' => $exception->getMessage()], 422);
        }
    }
}
