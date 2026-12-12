<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PayoutMethodResource;
use App\Models\WithdrawalDay;
use App\Traits\ApiValidation;
use App\Traits\Notify;
use App\Traits\Upload;
use App\Models\Payout;
use App\Models\PayoutMethod;
use App\Services\PayoutReservationService;
use Carbon\Carbon;
use Facades\App\Services\BasicService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Intervention\Image\Facades\Image;
use Stevebauman\Purify\Facades\Purify;
use Facades\App\Http\Controllers\User;
use App\Traits\PayoutValidationCheck;

class PayoutController extends Controller
{
    use ApiValidation, Upload, Notify ,PayoutValidationCheck;

    public function payoutMethod($id = null)
    {
        if ($id != null){
            $payoutMethod = PayoutMethod::findOrFail($id);
            return response()->json($this->withSuccess( new PayoutMethodResource($payoutMethod)));
        }
        try {
            $data['balance'] = trans('Deposit Balance - ' . config('basic.currency_symbol') . getAmount(auth()->user()->balance));
            $data['depositAmount'] = getAmount(auth()->user()->balance);
            $data['interest_balance'] = trans('Interest Balance - ' . config('basic.currency_symbol') . getAmount(auth()->user()->interest_balance));
            $data['interestAmount'] = getAmount(auth()->user()->interest_balance);

            $data['gateways'] = PayoutMethodResource::collection(PayoutMethod::where('is_active', 1)->get());

            $data['openDaysList'] = getWithdrawDays();

            $data['today'] = Str::lower(Carbon::now()->format('l'));
            if (in_array($data['today'] ,$data['openDaysList'])) {
                $data['isOffDay'] = false;
            } else {
                $data['isOffDay'] = true;
            }
            return response()->json($this->withSuccess($data));
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function payout(Request $request)
    {
        if (!isActivePayout()){
            return $this->jsonError('Today payout feature is not available.',200);
        }
        $rules = [
            'wallet_type' => ['required', 'in:balance,interest_balance'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payout_method_id' => ['required'],
            'supported_currency' => ['required'],
        ];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->jsonError(collect($validator->errors())->collapse(),200);
        }

        $amount = $request->amount;
        $payoutMethod = $request->payout_method_id;
        $supportedCurrency = $request->supported_currency;

        $checkAmountValidateData = $this->checkAmountValidate($amount,$supportedCurrency,$payoutMethod);

        if (!is_array($checkAmountValidateData) || empty($checkAmountValidateData['status'])) {
            return $this->jsonError($checkAmountValidateData['message'] ?? 'This payout method is temporarily unavailable. Please try again later.',200);
        }
        $user = Auth::user();

        if ($request->wallet_type ==  'balance'){
            if ($user->balance < $checkAmountValidateData['net_amount_in_base_currency']){
                return $this->jsonError("Insufficient Balance",200);
            }
        }else{
            if ($user->interest_balance < $checkAmountValidateData['net_amount_in_base_currency']){
                return $this->jsonError("Insufficient Balance",200);
            }
        }

        $payout = new Payout();
        $payout->user_id = $user->id;
        $payout->payout_method_id = $checkAmountValidateData['payout_method_id'];
        $payout->payout_currency_code = $checkAmountValidateData['currency'];
        $payout->amount = $checkAmountValidateData['amount'];
        $payout->charge = $checkAmountValidateData['payout_charge'];
        $payout->net_amount = $checkAmountValidateData['net_payout_amount'];
        $payout->amount_in_base_currency = $checkAmountValidateData['amount_in_base_currency'];
        $payout->charge_in_base_currency = $checkAmountValidateData['charge_in_base_currency'];
        $payout->net_amount_in_base_currency = $checkAmountValidateData['net_amount_in_base_currency'];
        $payout->information = null;
        $payout->feedback = null;
        $payout->status = 0;
        $payout->wallet_type = $request->wallet_type;
        $payout->save();

        return $this->jsonSuccess(['trx_id' =>$payout->trx_id]);
    }
    public function payoutGetBankList(Request $request)
    {
        $rules = [
            'currencyCode' => 'required',
        ];
        $validate = Validator::make($request->all(), $rules);
        if ($validate->fails()) {
            return $this->jsonError(collect($validate->errors())->collapse(),200);
        }
        $currencyCode = $request->currencyCode;
        $methodObj = 'App\\Services\\Payout\\paystack\\Card';
        $data = $methodObj::getBank($currencyCode);
        return response()->json($this->withSuccess($data));
    }
    public function payoutGetBankFrom(Request $request)
    {
        $rules = [
            'bankName' => 'required',
        ];
        $validate = Validator::make($request->all(), $rules);
        if ($validate->fails()) {
            return $this->jsonError(collect($validate->errors())->collapse(),200);
        }
        $bankName = $request->bankName;
        $bankArr = config('banks.' . $bankName);

        if ($bankArr['api'] != null) {

            $methodObj = 'App\\Services\\Payout\\flutterwave\\Card';
            $data = $methodObj::getBank($bankArr['api']);
            $value['bank'] = $data;
        }
        $value['input_form'] = $bankArr['input_form'];
        return response()->json($this->withSuccess($value));
    }
    public function payoutPaystackSubmit(Request $request, $trx_id)
    {
        $basicControl = basicControl();
        $user = Auth::user();
        $payout = Payout::where('trx_id', $trx_id)->where('user_id', $user->id)->first();
        if (!$payout || (int) $payout->status !== 0) {
            return $this->jsonError('This payout request is unavailable or has already been submitted. Check your withdrawal history.', 200);
        }
        $payoutMethod = PayoutMethod::findOrFail($payout->payout_method_id);

        if (empty($request->bank)) {
            return response()->json($this->withErrors('Bank field is required'));
        }

        $checkAmountValidate = $this->checkAmountValidate($payout->amount, $payout->payout_currency_code, $payout->payout_method_id);
        if (!is_array($checkAmountValidate) || empty($checkAmountValidate['status'])) {
            return response()->json($this->withErrors($checkAmountValidate['message'] ?? 'This payout method is temporarily unavailable. Please try again later.'));
        }

        $rules = [];
        if ($payoutMethod->inputForm != null) {
            foreach ($payoutMethod->inputForm as $key => $cus) {
                $rules[$key] = [$cus->validation == 'required' ? $cus->validation : 'nullable'];
                if ($cus->type === 'file') {
                    $rules[$key][] = 'image';
                    $rules[$key][] = 'mimes:jpeg,jpg,png';
                    $rules[$key][] = 'max:2048';
                } elseif ($cus->type === 'text') {
                    $rules[$key][] = 'max:191';
                } elseif ($cus->type === 'number') {
                    $rules[$key][] = 'integer';
                } elseif ($cus->type === 'textarea') {
                    $rules[$key][] = 'min:3';
                    $rules[$key][] = 'max:300';
                }
            }
        }

        $validate = Validator::make($request->all(), $rules);
        if ($validate->fails()) {
            return response()->json($this->withErrors(collect($validate->errors())->collapse()));
        }

        $params = $payoutMethod->inputForm;
        $reqField = [];

        foreach ($request->except('_token', '_method', 'type', 'currency_code', 'bank') as $k => $v) {
            foreach (($params ?? []) as $inKey => $inVal) {
                if ($k == $inVal->field_name) {
                    if ($inVal->type == 'file' && $request->hasFile($inKey)) {
                        try {
                            $file = $this->fileUpload($request[$inKey], config('filelocation.payoutLog.path'));
                            $reqField[$inKey] = [
                                'field_name' => $inVal->field_name,
                                'field_value' => $file['path'],
                                'field_driver' => $file['driver'],
                                'validation' => $inVal->validation,
                                'type' => $inVal->type,
                            ];
                        } catch (\Exception $exp) {
                            return response()->json($this->withErrors('Could not upload your ' . $inKey));
                        }
                    } else {
                        $reqField[$inKey] = [
                            'field_name' => $inVal->field_name,
                            'validation' => $inVal->validation,
                            'field_value' => $v,
                            'type' => $inVal->type,
                        ];
                    }
                }
            }
        }

        $reqField['type'] = [
            'field_name' => "type",
            'field_value' => $request->type,
            'type' => 'text',
        ];
        $reqField['bank_code'] = [
            'field_name' => "bank_id",
            'field_value' => $request->bank,
            'type' => 'number',
        ];

        try {
            $payout = app(PayoutReservationService::class)->reserve($trx_id, $user->id, [
                'information' => $reqField,
            ]);
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return response()->json($this->withErrors($exception->getMessage()));
        } catch (\Throwable $exception) {
            Log::error('API payout could not be reserved.', ['exception' => $exception::class]);
            return response()->json($this->withErrors('We could not confirm this payout. Check its status before trying again.'), 503);
        }
        if (optional($payout->payoutMethod)->is_automatic == 1 && $basicControl->automatic_payout_permission) {
            $autoPayout = $this->automaticPayout($payout);
            $this->userNotify($user, $payout);
            if ($autoPayout['status'] === 'rejected') {
                return response()->json($this->withErrors($autoPayout['data']), 422);
            }
            if ($autoPayout['status'] === 'pending') {
                return response()->json($this->withSuccess($autoPayout['data']), 202);
            }

            return response()->json($this->withSuccess($autoPayout['data']));
        }

        $this->userNotify($user, $payout);
        return response()->json($this->withSuccess('Payout generated successfully'));
    }
    public function automaticPayout($payout)
    {
        $methodObj = 'App\\Services\\Payout\\' . optional($payout->payoutMethod)->code . '\\Card';
        if (!class_exists($methodObj)) {
            Log::warning('API payout provider is unavailable.', ['payout_id' => $payout->id]);
            return ['status' => 'pending', 'data' => 'The payout is pending because its provider is unavailable.'];
        }

        try {
            $data = $methodObj::payouts($payout);
        } catch (\Throwable $exception) {
            Log::error('API payout provider did not confirm the request.', [
                'payout_id' => $payout->id,
                'exception' => $exception::class,
            ]);
            return ['status' => 'pending', 'data' => 'The payout is pending provider confirmation. Check its status before trying again.'];
        }

        if (!is_array($data) || !isset($data['status'])) {
            Log::warning('API payout provider returned an unknown result.', ['payout_id' => $payout->id]);
            return ['status' => 'pending', 'data' => 'The payout is pending provider confirmation. Check its status before trying again.'];
        }

        if ($data['status'] === 'error') {
            try {
                app(PayoutReservationService::class)->failAndRefund($payout->trx_id, (int) $payout->user_id, (string) ($data['data'] ?? 'Provider rejected the payout.'));
                return ['status' => 'rejected', 'data' => 'The payout provider rejected the request. The reserved balance has been returned.'];
            } catch (\Throwable $exception) {
                Log::critical('API rejected payout could not be refunded.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return ['status' => 'pending', 'data' => 'The provider rejected the payout, but the balance update needs support review. Do not retry yet.'];
            }
        }

        if ($data['status'] !== 'success') {
            return ['status' => 'pending', 'data' => 'The payout is pending provider confirmation. Check its status before trying again.'];
        }

        $responseId = $data['response_id'] ?? null;
        if ($responseId) {
            try {
                $payout->response_id = $responseId;
                $payout->save();
            } catch (\Throwable $exception) {
                Log::critical('API provider accepted payout but its confirmation ID could not be stored.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return ['status' => 'pending', 'data' => 'The provider accepted this payout but status tracking needs support review. Do not retry yet.'];
            }
            return ['status' => 'pending', 'data' => 'Payout submitted. Its status will update after provider confirmation.'];
        }

        if (in_array(optional($payout->payoutMethod)->code, ['coinbase', 'perfectmoney'], true)) {
            try {
                app(PayoutReservationService::class)->complete($payout->id);
                return ['status' => 'completed', 'data' => 'Payout completed successfully.'];
            } catch (\Throwable $exception) {
                Log::critical('API synchronous payout completion could not be recorded.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return ['status' => 'pending', 'data' => 'The provider accepted this payout, but its status needs support review. Do not retry yet.'];
            }
        }

        return ['status' => 'pending', 'data' => 'The payout is pending provider confirmation. Check its status before trying again.'];
    }
    public function userNotify($user, $payout)
    {
        try {
        $params = [
            'sender' => $user->name,
            'amount' => currencyPosition(getAmount($payout->amount_in_base_currency)),
            'transaction' => $payout->trx_id,
        ];

        $action = [
            "link" => route('admin.payout.log'),
            "icon" => "fa fa-money-bill-alt text-white",
            "name" => optional($payout->user)->firstname . ' ' . optional($payout->user)->lastname,
            "image" => getFile(optional($payout->user)->image_driver, optional($payout->user)->image),
        ];
        $firebaseAction = route('admin.payout.log');
        $this->adminMail('PAYOUT_REQUEST_TO_ADMIN', $params);
        $this->adminPushNotification('PAYOUT_REQUEST_TO_ADMIN', $params, $action);
        $this->adminFirebasePushNotification('PAYOUT_REQUEST_TO_ADMIN', $params, $firebaseAction);

        $params = [
            'amount' => getAmount($payout->amount) ,
            'currency' => $payout->payout_currency_code,
            'transaction' => $payout->trx_id,
        ];
        $action = [
            "link" => route('user.payout.index'),
            "icon" => "fa fa-money-bill-alt text-white"
        ];
        $firebaseAction = route('user.payout.index');
        $this->sendMailSms($user, 'PAYOUT_REQUEST_FROM', $params);
        $this->userPushNotification($user, 'PAYOUT_REQUEST_FROM', $params, $action);
        $this->userFirebasePushNotification($user, 'PAYOUT_REQUEST_FROM', $params, $firebaseAction);

        return true;
        } catch (\Throwable $exception) {
            Log::warning('API payout notifications failed.', [
                'payout_id' => $payout->id,
                'exception' => $exception::class,
            ]);
            return false;
        }
    }
    public function payoutFlutterwaveSubmit(Request $request, $trx_id)
    {
        $user = Auth::user();
        $payout = Payout::with('method')->where('trx_id', $trx_id)->where('user_id', $user->id)->first();
        if (!$payout || (int) $payout->status !== 0) {
            return $this->jsonError('This payout request is unavailable or has already been submitted. Check your withdrawal history.', 200);
        }
        $purifiedData = Purify::clean($request->all());
        if (empty($purifiedData['transfer_name'])) {
            return $this->jsonError('Transfer field is required',200);
        }
        $validation = config('banks.' . $purifiedData['transfer_name'] . '.validation');


        $rules = [];
        if ($validation != null) {
            foreach ($validation as $key => $cus) {
                $rules[$key] = 'required';
            }
        }

        if ($request->transfer_name == 'NGN BANK' || $request->transfer_name == 'NGN DOM' || $request->transfer_name == 'GHS BANK'
            || $request->transfer_name == 'KES BANK' || $request->transfer_name == 'ZAR BANK' || $request->transfer_name == 'ZAR BANK') {
            $rules['bank'] = 'required';
        }



        $validate = Validator::make($request->all(), $rules);
        if ($validate->fails()) {

            return $this->jsonError(collect($validate->errors())->collapse(),200);
        }

        $checkAmountValidate = $this->checkAmountValidate($payout->amount, $payout->payout_currency_code, $payout->payout_method_id);

        if (!is_array($checkAmountValidate) || empty($checkAmountValidate['status'])) {
            return $this->jsonError($checkAmountValidate['message'] ?? 'This payout method is temporarily unavailable. Please try again later.',200);
        }


        $collection = collect($purifiedData);
        $reqField = [];
        $metaField = [];

        if (config('banks.' . $purifiedData['transfer_name'] . '.input_form') != null) {
            foreach ($collection as $k => $v) {
                foreach (config('banks.' . $purifiedData['transfer_name'] . '.input_form') as $inKey => $inVal) {
                    if ($k != $inKey) {
                        continue;
                    } else {
                        if ($inVal == 'meta') {
                            $metaField[$inKey] = $v;
                            $metaField[$inKey] = [
                                'field_name' => $k,
                                'field_value' => $v,
                                'type' => 'text',
                            ];
                        } else {
                            $reqField[$inKey] = $v;
                            $reqField[$inKey] = [
                                'field_name' => $k,
                                'field_value' => $v,
                                'type' => 'text',
                            ];
                        }
                    }
                }
            }


            if ($request->transfer_name == 'NGN BANK' || $request->transfer_name == 'NGN DOM' || $request->transfer_name == 'GHS BANK'
                || $request->transfer_name == 'KES BANK' || $request->transfer_name == 'ZAR BANK' || $request->transfer_name == 'ZAR BANK') {

                $reqField['account_bank'] = [
                    'field_name' => 'Account Bank',
                    'field_value' => $request->bank,
                    'type' => 'text',
                ];
            } elseif ($request->transfer_name == 'XAF/XOF MOMO') {
                $reqField['account_bank'] = [
                    'field_name' => 'MTN',
                    'field_value' => 'MTN',
                    'type' => 'text',
                ];
            } elseif ($request->transfer_name == 'FRANCOPGONE' || $request->transfer_name == 'mPesa' || $request->transfer_name == 'Rwanda Momo'
                || $request->transfer_name == 'Uganda Momo' || $request->transfer_name == 'Zambia Momo') {
                $reqField['account_bank'] = [
                    'field_name' => 'MPS',
                    'field_value' => 'MPS',
                    'type' => 'text',
                ];
            }

            if ($request->transfer_name == 'Barter') {
                $reqField['account_bank'] = [
                    'field_name' => 'barter',
                    'field_value' => 'barter',
                    'type' => 'text',
                ];
            } elseif ($request->transfer_name == 'flutterwave') {
                $reqField['account_bank'] = [
                    'field_name' => 'barter',
                    'field_value' => 'barter',
                    'type' => 'text',
                ];
            }


            $payoutMethod = PayoutMethod::find($payout->payout_method_id);
            if (!$payoutMethod) {
                return $this->jsonError('This payout method is temporarily unavailable. Your balance has not been changed.', 200);
            }
            $payoutCurrencies = $payoutMethod->payout_currencies;
            $currencyInfo = collect($payoutCurrencies)->where('name', $payout->payout_currency_code)->first();

            if (!$currencyInfo || empty($currencyInfo->conversion_rate)) {
                return $this->jsonError('This payout currency is temporarily unavailable. Your balance has not been changed.', 200);
            }

            $reqField['amount'] = [
                'field_name' => 'amount',
                'field_value' => $payout->amount * $currencyInfo->conversion_rate,
                'type' => 'text',
            ];

        } else {
            $reqField = null;
            $metaField = null;
        }

        try {
            $payout = app(PayoutReservationService::class)->reserve($trx_id, $user->id, [
                'information' => $reqField,
                'meta_field' => $metaField,
            ]);
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return $this->jsonError($exception->getMessage(), 200);
        } catch (\Throwable $exception) {
            Log::error('API payout could not be reserved.', ['exception' => $exception::class]);
            return response()->json($this->withErrors('We could not confirm this payout. Check its status before trying again.'), 503);
        }

        $this->userNotify($user, $payout); // send user notification
        return $this->jsonSuccess([],'Payout generated successfully');
    }
    public function payoutSubmit(Request $request,$trx_id)
    {
        $user = Auth::user();
        $payout = Payout::where('trx_id', $trx_id)->where('user_id', $user->id)->first();
        if (!$payout || (int) $payout->status !== 0){
            return $this->jsonError('Payout not found',200);
        }
        $payoutMethod = PayoutMethod::findOrFail($payout->payout_method_id);
        if (!$payoutMethod){
            return $this->jsonError('Payout method not found',200);
        }
        $basic = basicControl();

        $params = $payoutMethod->inputForm;
        $rules = [];

        if ($params !== null) {
            foreach ($params as $key => $cus) {
                $rules[$key] = [$cus->validation == 'required' ? $cus->validation : 'nullable'];
                if ($cus->type === 'file') {
                    $rules[$key][] = 'image';
                    $rules[$key][] = 'mimes:jpeg,jpg,png';
                    $rules[$key][] = 'max:4048';
                } elseif ($cus->type === 'text') {
                    $rules[$key][] = 'max:191';
                } elseif ($cus->type === 'number') {
                    $rules[$key][] = 'integer';
                } elseif ($cus->type === 'textarea') {
                    $rules[$key][] = 'min:3';
                    $rules[$key][] = 'max:300';
                }
            }
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->jsonError(collect($validator->errors())->collapse(),200);
        }

        $checkAmountValidate = $this->checkAmountValidate($payout->amount, $payout->payout_currency_code, $payout->payout_method_id);
        if (!is_array($checkAmountValidate) || empty($checkAmountValidate['status'])) {
            return $this->jsonError($checkAmountValidate['message'] ?? 'This payout method is temporarily unavailable. Please try again later.',200);
        }
        $params = $payoutMethod->inputForm;
        $reqField = [];

        foreach ($request->except('_token', '_method') as $k => $v) {
            foreach (($params ?? []) as $inKey => $inVal) {
                if ($k == $inVal->field_name) {
                    if ($inVal->type == 'file' && $request->hasFile($inKey)) {
                        try {
                            $file = $this->fileUpload($request[$inKey], config('filelocation.payoutLog.path'),null,null,'webp',60);
                            $reqField[$inKey] = [
                                'field_name' => $inVal->field_name,
                                'field_value' => $file['path'],
                                'field_driver' => $file['driver'],
                                'validation' => $inVal->validation,
                                'type' => $inVal->type,
                            ];
                        } catch (\Exception $exp) {
                            session()->flash('error', 'Could not upload your ' . $inKey);
                            return back()->withInput();
                        }
                    } else {
                        $reqField[$inKey] = [
                            'field_name' => $inVal->field_name,
                            'validation' => $inVal->validation,
                            'field_value' => $v,
                            'type' => $inVal->type,
                        ];
                    }
                }
            }
        }

        $payoutMethod = PayoutMethod::find($payout->payout_method_id);

        $payoutCurrencies = $payoutMethod->payout_currencies;
        if ($payoutMethod->is_automatic == 1) {
            $currencyInfo = collect($payoutCurrencies)->where('name', $payout->payout_currency_code)->first();

        } else {
            $currencyInfo = collect($payoutCurrencies)->where('currency_symbol', $payout->payout_currency_code)->first();
        }

        if (!$currencyInfo || empty($currencyInfo->conversion_rate)) {
            return $this->jsonError('This payout currency is temporarily unavailable. Your balance has not been changed.', 200);
        }

        $reqField['amount'] = [
            'field_name' => 'amount',
            'field_value' => currencyPosition($payout->amount / $currencyInfo->conversion_rate),
            'type' => 'text',
        ];

        if ($payoutMethod->code == 'paypal') {
            $reqField['recipient_type'] = [
                'field_name' => 'receiver',
                'validation' => $inVal->validation ?? 'nullable',
                'field_value' => $request->recipient_type,
                'type' => 'text',
            ];
        }
        try {
            $payout = app(PayoutReservationService::class)->reserve($trx_id, $user->id, [
                'information' => $reqField,
            ]);
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return $this->jsonError($exception->getMessage(), 200);
        } catch (\Throwable $exception) {
            Log::error('API payout could not be reserved.', ['exception' => $exception::class]);
            return response()->json($this->withErrors('We could not confirm this payout. Check its status before trying again.'), 503);
        }

        $this->userNotify($user, $payout); // send user notification
        return $this->jsonSuccess([],'Payout generated successfully');
    }
}
