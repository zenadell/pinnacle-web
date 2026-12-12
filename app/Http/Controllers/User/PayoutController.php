<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Payout;
use App\Models\PayoutMethod;
use App\Services\PayoutReservationService;
use App\Traits\Notify;
use App\Traits\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Stevebauman\Purify\Facades\Purify;

class PayoutController extends Controller
{

    use Upload, Notify;

    public function __construct()
    {
        $this->middleware(['auth']);
        $this->middleware(function ($request, $next) {
            $this->user = auth()->user();
            return $next($request);
        });
        $this->theme = template();
    }

    public function index(Request $request)
    {
        $trx_id = null;
        if (isset($request->trx_id) && $request->trx_id) {
            $trx_id = $request->trx_id;
        }
        $status = null;
        if (isset($request->status)) {
            $status = $request->status;
        }
        $dateSearch = null;
        if (isset($request->date_time) && $request->date_time) {
            $dateSearch = $request->date_time;
            $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);
        }

        $payouts = Payout::with('user')
            ->where(['user_id' => Auth::id()])
            ->when(isset($trx_id) && $trx_id,function ($q) use ($trx_id){
                return $q->where('trx_id', $trx_id);
            })
            ->when(isset($status) && $status !== 0 && $status !== 'all',function ($q) use ($status){
                return $q->where('status', $status);
            })
            ->when(isset($dateSearch) && $dateSearch,function ($q) use ($dateSearch){
                return $q->whereDate('created_at', $dateSearch);
            })
            ->orderBy('id', 'desc')->paginate(basicControl()->paginate);
        return view(template() . 'user.payout.index', compact('payouts'));
    }

    public function payout()
    {
        $data['basic'] = basicControl();
        $data['payoutMethod'] = PayoutMethod::where('is_active', 1)->get();
        return view(template() . 'user.payout.request', $data);
    }

    public function payoutSupportedCurrency(Request $request)
    {
        $gateway = PayoutMethod::where('id', $request->gateway)->firstOrFail();
        return $gateway->supported_currency;
    }

    public function checkAmount(Request $request)
    {
        if ($request->ajax()) {
            $amount = $request->amount;
            $selectedCurrency = $request->selected_currency;
            $selectedPayoutMethod = $request->selected_payout_method;
            $data = $this->checkAmountValidate($amount, $selectedCurrency, $selectedPayoutMethod);
            return response()->json($data);
        }
        return response()->json(['error' => 'Invalid request'], 400);
    }

    public function checkAmountValidate($amount, $selectedCurrency, $selectedPayoutMethod)
    {

        $selectedPayoutMethod = PayoutMethod::where('id', $selectedPayoutMethod)->where('is_active', 1)->first();

        if (!$selectedPayoutMethod) {
            return ['status' => false, 'message' => "Payment method not available for this transaction"];
        }

        $selectedCurrency = array_search($selectedCurrency, $selectedPayoutMethod->supported_currency);

        if ($selectedCurrency !== false) {
            $selectedPayCurrency = $selectedPayoutMethod->supported_currency[$selectedCurrency];
        } else {
            return ['status' => false, 'message' => "Please choose the currency you'd like to use for payment"];
        }

        if ($selectedPayoutMethod) {
            $payoutCurrencies = $selectedPayoutMethod->payout_currencies;
            if (is_array($payoutCurrencies)) {
                if ($selectedPayoutMethod->is_automatic == 1) {
                    $currencyInfo = collect($payoutCurrencies)->where('name', $selectedPayCurrency)->first();
                } else {
                    $currencyInfo = collect($payoutCurrencies)->where('currency_symbol', $selectedPayCurrency)->first();
                }
            } else {
                return ['status' => false, 'message' => 'This payout method is temporarily unavailable. Please contact support.'];
            }
        }

        if (empty($currencyInfo) || empty($currencyInfo->conversion_rate)) {
            return ['status' => false, 'message' => 'This payout currency is temporarily unavailable. Please choose another currency or try later.'];
        }

        $currencyType = $selectedPayoutMethod->currency_type;
        $limit = $currencyType == 0 ? 8 : 2;

        $status = false;
        $amount = getAmount($amount, $limit);

        if ($currencyInfo) {
            $percentage = getAmount($currencyInfo->percentage_charge, $limit);
            $percentage_charge = getAmount(($amount * $percentage) / 100, $limit);
            $fixed_charge = getAmount($currencyInfo->fixed_charge, $limit);
            $min_limit = getAmount($currencyInfo->min_limit, $limit);
            $max_limit = getAmount($currencyInfo->max_limit, $limit);
            $charge = getAmount($percentage_charge + $fixed_charge, $limit);
        }
        $payout_amount = getAmount($amount + $charge, $limit);
        $payout_amount_in_base_currency = getAmount($amount / $currencyInfo->conversion_rate ?? 1, $limit);
        $charge_in_base_currency = getAmount($charge / $currencyInfo->conversion_rate ?? 1, $limit);
        $net_amount_in_base_currency = $payout_amount_in_base_currency + $charge_in_base_currency;


        $basicControl = basicControl();
        if ($amount < $min_limit || $amount > $max_limit) {
            $message = "minimum payment $min_limit and maximum payment limit $max_limit";
        } else {
            $status = true;
            $message = "Amount : $amount" . " " . $selectedPayCurrency;
        }

        $data['status'] = $status;
        $data['message'] = $message;
        $data['payout_method_id'] = $selectedPayoutMethod->id;
        $data['fixed_charge'] = $fixed_charge;
        $data['percentage'] = $percentage;
        $data['percentage_charge'] = $percentage_charge;
        $data['min_limit'] = $min_limit;
        $data['max_limit'] = $max_limit;
        $data['charge'] = $charge;
        $data['amount'] = $amount;
        $data['payout_charge'] = $charge;
        $data['net_payout_amount'] = $payout_amount;
        $data['amount_in_base_currency'] = $payout_amount_in_base_currency;
        $data['charge_in_base_currency'] = $charge_in_base_currency;
        $data['net_amount_in_base_currency'] = $net_amount_in_base_currency;
        $data['conversion_rate'] = getAmount($currencyInfo->conversion_rate) ?? 1;
        $data['currency'] = $currencyInfo->name ?? $currencyInfo->currency_symbol;
        $data['base_currency'] = $basicControl->base_currency;
        $data['currency_limit'] = $limit;

        return $data;

    }

    public function payoutRequest(Request $request)
    {
        if (!isActivePayout()){
            return back()->with('error', 'Today payout feature is not available.');
        }
        $request->validate([
            'wallet_type' => ['required', 'in:balance,interest_balance'],
            'amount'  => ['required', 'numeric', 'gt:0'],
            'payout_method_id' => ['required'],
            'supported_currency' => ['required'],
        ]);

        try {
            $amount = $request->amount;
            $payoutMethod = $request->payout_method_id;
            $supportedCurrency = $request->supported_currency;

            $checkAmountValidateData = $this->checkAmountValidate($amount, $supportedCurrency, $payoutMethod);

            if (!is_array($checkAmountValidateData) || empty($checkAmountValidateData['status'])) {
                return back()->withInput()->with('error', $checkAmountValidateData['message'] ?? 'This payout method is temporarily unavailable. Please try again later.');
            }
            $user = Auth::user();

            if ($request->wallet_type ==  'balance'){
                if ($user->balance < $checkAmountValidateData['net_amount_in_base_currency']){
                    throw new  \Exception('Insufficient Balance');
                }
            }else{
                if ($user->interest_balance < $checkAmountValidateData['net_amount_in_base_currency']){
                    throw new  \Exception('Insufficient Balance');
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
            return redirect(route('user.payout.confirm', $payout->trx_id))->with('success', 'Payout initiated successfully');
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Payout request could not be created.', ['exception' => $exception::class]);
            return back()->withInput()->with('error', 'We could not create your payout request. Please try again later.');
        }
    }

    public function confirmPayout(Request $request, $trx_id)
    {

        $payout = Payout::where('trx_id', $trx_id)->where('user_id', Auth::id())->first();
        if (!$payout) {
            abort(404);
        }

        if ((int) $payout->status !== 0 && $request->isMethod('post')) {
            return redirect()->route('user.payout.index')->with('warning', 'This payout request has already been submitted. Check its status in your withdrawal history.');
        }

        $payoutMethod = PayoutMethod::find($payout->payout_method_id);
        if (!$payoutMethod || (int) $payoutMethod->is_active !== 1) {
            return redirect()->route('user.payout.index')->with('error', 'This payout method is temporarily unavailable. Your balance has not been changed.');
        }
        $basic = basicControl();

        if ($request->isMethod('get')) {
            if ($payoutMethod->code == 'flutterwave') {
                return view(template() . 'user.payout.gateway.' . $payoutMethod->code, compact('payout', 'payoutMethod', 'basic'));
            } elseif ($payoutMethod->code == 'paystack') {
                return view(template() . 'user.payout.gateway.' . $payoutMethod->code, compact('payout', 'payoutMethod', 'basic'));
            }
            return view(template() . 'user.payout.confirm', compact('payout', 'payoutMethod'));

        } elseif ($request->isMethod('post')) {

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
                return back()->withErrors($validator)->withInput();
            }

            $checkAmountValidate = $this->checkAmountValidate($payout->amount_in_base_currency, $payout->payout_currency_code, $payout->payout_method_id);
            if (!$checkAmountValidate['status']) {
                return back()->withInput()->with('error', $checkAmountValidate['message']);
            }

            $params = $payoutMethod->inputForm;
            $reqField = [];
            foreach ($request->except('_token', '_method', 'type', 'currency_code', 'bank') as $k => $v) {
                foreach ($params as $inKey => $inVal) {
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
                $currencyInfo = collect($payoutCurrencies)->where('name', $request->currency_code)->first();
            } else {
                $currencyInfo = collect($payoutCurrencies)->where('currency_symbol', $request->currency_code)->first();
            }

            if (!$currencyInfo || empty($currencyInfo->conversion_rate)) {
                return back()->withInput()->with('error', 'This payout currency is temporarily unavailable. Your balance has not been changed.');
            }

            $reqField['amount'] = [
                'field_name' => 'amount',
                'field_value' => currencyPosition($payout->amount * $currencyInfo->conversion_rate),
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
            $user = Auth::user();

            try {
                $payout = app(PayoutReservationService::class)->reserve($trx_id, $user->id, [
                    'information' => $reqField,
                ]);
            } catch (\DomainException | \InvalidArgumentException $exception) {
                return back()->withInput()->with('error', $exception->getMessage());
            } catch (\Throwable $exception) {
                Log::error('Payout could not be reserved.', ['exception' => $exception::class]);
                return back()->withInput()->with('error', 'We could not submit this payout. Check your withdrawal history before trying again.');
            }

            $this->userNotify($user, $payout);
            return redirect(route('user.payout.index'))->with('success', 'Payout generated successfully');

        }
    }

    public function paystackPayout(Request $request, $trx_id)
    {

        $basicControl = basicControl();
        $payout = Payout::where('trx_id', $trx_id)->where('user_id', Auth::id())->first();
        if (!$payout) {
            abort(404);
        }
        if ((int) $payout->status !== 0) {
            return redirect()->route('user.payout.index')->with('warning', 'This payout request has already been submitted. Check its status in your withdrawal history.');
        }
        $payoutMethod = PayoutMethod::find($payout->payout_method_id);
        if (!$payoutMethod || (int) $payoutMethod->is_active !== 1) {
            return redirect()->route('user.payout.index')->with('error', 'This payout method is temporarily unavailable. Your balance has not been changed.');
        }

        if (empty($request->bank)) {
            return back()->with('error', 'Bank field is required')->withInput();
        }

        $checkAmountValidate = $this->checkAmountValidate($payout->amount, $payout->payout_currency_code, $payout->payout_method_id);
        if (!is_array($checkAmountValidate) || empty($checkAmountValidate['status'])) {
            return back()->withInput()->with('error', $checkAmountValidate['message'] ?? 'This payout method is temporarily unavailable. Please try again later.');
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
            return back()->withErrors($validate)->withInput();
        }

        $params = $payoutMethod->inputForm;
        $reqField = [];
        foreach ($request->except('_token', '_method', 'type', 'currency_code', 'bank') as $k => $v) {
            foreach ($params as $inKey => $inVal) {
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

        $user = Auth::user();
        try {
            $payout = app(PayoutReservationService::class)->reserve($trx_id, $user->id, [
                'information' => $reqField,
            ]);
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Payout could not be reserved.', ['exception' => $exception::class]);
            return back()->withInput()->with('error', 'We could not submit this payout. Check your withdrawal history before trying again.');
        }

        $this->userNotify($user, $payout);
        if (optional($payout->payoutMethod)->is_automatic == 1 && $basicControl->automatic_payout_permission) {
            $providerResponse = $this->automaticPayout($payout);
            if ($providerResponse instanceof \Illuminate\Http\RedirectResponse) {
                return $providerResponse;
            }
            return redirect()->route('user.payout.index')->with('success', 'Payout request submitted. Check its status in your withdrawal history.');
        }

        return redirect()->route('user.payout.index')->with('success', 'Payout generated successfully');
    }


    public function flutterwavePayout(Request $request, $trx_id)
    {
        $user = Auth::user();
        $payout = Payout::with('method')->where('trx_id', $trx_id)->where('user_id', $user->id)->first();
        if (!$payout) {
            abort(404);
        }
        if ((int) $payout->status !== 0) {
            return redirect()->route('user.payout.index')->with('warning', 'This payout request has already been submitted. Check its status in your withdrawal history.');
        }
        $purifiedData = $request->all();
        if (empty($purifiedData['transfer_name'])) {
            return back()->with('alert', 'Transfer field is required');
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

        $rules['currency_code'] = 'required';


        $validate = Validator::make($request->all(), $rules);
        if ($validate->fails()) {

            return back()->withErrors($validate)->withInput();
        }

        $checkAmountValidate = $this->checkAmountValidate($payout->amount, $payout->payout_currency_code, $payout->payout_method_id);

        if (!is_array($checkAmountValidate) || empty($checkAmountValidate['status'])) {
            return back()->withInput()->with('error', $checkAmountValidate['message'] ?? 'This payout method is temporarily unavailable. Please try again later.');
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


            $payoutCurrencies = $payoutMethod->payout_currencies;
            $currencyInfo = collect($payoutCurrencies)->where('name', $request->currency_code)->first();

            if (!$currencyInfo || empty($currencyInfo->conversion_rate)) {
                return back()->withInput()->with('error', 'This payout currency is temporarily unavailable. Your balance has not been changed.');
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
                'payout_currency_code' => $request->currency_code,
            ]);
        } catch (\DomainException | \InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Payout could not be reserved.', ['exception' => $exception::class]);
            return back()->withInput()->with('error', 'We could not submit this payout. Check your withdrawal history before trying again.');
        }

        $this->userNotify($user, $payout);
        return redirect()->route('user.payout.index')->with('success', 'Payout generated successfully');

    }

    public function getBankList(Request $request)
    {
        $currencyCode = $request->currencyCode;
        $methodObj = 'App\\Services\\Payout\\paystack\\Card';
        $data = $methodObj::getBank($currencyCode);
        return $data;
    }

    public function getBankForm(Request $request)
    {
        $bankName = $request->bankName;
        $bankArr = config('banks.' . $bankName);

        if ($bankArr['api'] != null) {

            $methodObj = 'App\\Services\\Payout\\flutterwave\\Card';
            $data = $methodObj::getBank($bankArr['api']);
            $value['bank'] = $data;
        }
        $value['input_form'] = $bankArr['input_form'];
        return $value;
    }

    public function automaticPayout($payout)
    {
        $methodObj = 'App\\Services\\Payout\\' . optional($payout->payoutMethod)->code . '\\Card';
        if (!class_exists($methodObj)) {
            Log::error('Automatic payout provider is unavailable.', ['payout_id' => $payout->id]);
            return redirect()->route('user.payout.index')->with('warning', 'The payout is still pending because its provider is unavailable. Check your withdrawal history before trying again.');
        }

        try {
            $data = $methodObj::payouts($payout);
        } catch (\Throwable $exception) {
            Log::error('Automatic payout provider failed to respond.', [
                'payout_id' => $payout->id,
                'exception' => $exception::class,
            ]);
            return redirect()->route('user.payout.index')->with('warning', 'The provider has not confirmed this payout. It remains pending; check your withdrawal history before trying again.');
        }

        if (!is_array($data) || !array_key_exists('status', $data)) {
            Log::warning('Automatic payout provider did not confirm the request.', ['payout_id' => $payout->id]);
            return redirect()->route('user.payout.index')->with('warning', 'The provider has not confirmed this payout yet. It remains pending; check your withdrawal history before trying again.');
        }

        if ($data['status'] === 'error') {
            try {
                app(PayoutReservationService::class)->failAndRefund($payout->trx_id, (int) $payout->user_id, (string) ($data['data'] ?? 'Provider rejected the payout.'));
                return redirect()->route('user.payout.index')->with('error', 'The provider rejected the payout. The reserved balance has been returned.');
            } catch (\Throwable $exception) {
                Log::critical('Rejected payout could not be refunded.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return redirect()->route('user.payout.index')->with('warning', 'The provider rejected this payout, but the balance update needs support review. Please contact support and do not retry yet.');
            }
        }

        if ($data['status'] !== 'success') {
            Log::warning('Automatic payout provider returned an unrecognized status.', ['payout_id' => $payout->id]);
            return redirect()->route('user.payout.index')->with('warning', 'The provider has not confirmed this payout yet. It remains pending; check your withdrawal history before trying again.');
        }

        $responseId = $data['response_id'] ?? null;
        if ($responseId) {
            try {
                $payout->response_id = $responseId;
                $payout->save();
            } catch (\Throwable $exception) {
                Log::critical('Provider accepted payout, but its confirmation ID could not be stored.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return redirect()->route('user.payout.index')->with('warning', 'The provider accepted this payout but we could not save its confirmation. Contact support before retrying.');
            }
        } elseif (in_array(optional($payout->payoutMethod)->code, ['coinbase', 'perfectmoney'], true)) {
            try {
                app(PayoutReservationService::class)->complete($payout->id);
                return redirect()->route('user.payout.index')->with('success', 'Payout completed successfully.');
            } catch (\Throwable $exception) {
                Log::critical('Synchronous payout completion could not be recorded.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return redirect()->route('user.payout.index')->with('warning', 'The provider accepted this payout, but its status needs support review. Check your withdrawal history before retrying.');
            }
        }

        return redirect()->route('user.payout.index')->with('success', 'Payout submitted. Its status will update after provider confirmation.');
    }

    public function userNotify($user, $payout)
    {
        try {
        $params = [
            'sender' => $user->username,
            'amount' => currencyPosition($payout->amount_in_base_currency+0),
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
            'amount' => currencyPosition($payout->amount_in_base_currency+0),
            'transaction' => $payout->trx_id,
        ];
        $action = [
            "link" => "#",
            "icon" => "fa fa-money-bill-alt text-white"
        ];
        $firebaseAction = "#";
        $this->sendMailSms($user, 'PAYOUT_REQUEST_FROM', $params);
        $this->userPushNotification($user, 'PAYOUT_REQUEST_FROM', $params, $action);
        $this->userFirebasePushNotification($user, 'PAYOUT_REQUEST_FROM', $params, $firebaseAction);
        } catch (\Throwable $exception) {
            Log::warning('Payout request notifications failed.', [
                'payout_id' => $payout->id,
                'exception' => $exception::class,
            ]);
        }
    }

}
