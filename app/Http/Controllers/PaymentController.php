<?php

namespace App\Http\Controllers;

use App\Models\Deposit;
use App\Models\Gateway;
use App\Models\ManagePlan;
use App\Traits\Notify;
use App\Traits\PaymentValidationCheck;
use App\Traits\Upload;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Facades\App\Services\BasicService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;


class PaymentController extends Controller
{

    use Upload, Notify,PaymentValidationCheck;

    public function __construct()
    {
        $this->theme = template();
    }

    public function checkAmount(Request $request)
    {

        $amount = $request->amount;
        $selectedCurrency = $request->selected_currency;
        $selectGateway = $request->select_gateway;
        $selectedCryptoCurrency = $request->selectedCryptoCurrency;
        $data = $this->validationCheck($amount,$selectGateway ,$selectedCurrency , $selectedCryptoCurrency,'payment');
        return response()->json($data);
    }

    public function depositConfirm($trx_id)
    {
        try {
            $deposit = Deposit::with('user', 'depositable')->where(['trx_id' => $trx_id, 'status' => 0])->first();
            if (!$deposit) {
                throw new \RuntimeException('Invalid payment request.');
            }
            $gateway = Gateway::findOrFail($deposit->payment_method_id);
            if (!$gateway) {
                throw new \RuntimeException('Invalid payment gateway.');
            }

            if (999 < $gateway->id) {
                return view(template() . 'user.payment.manual', compact('deposit'));
            }

            $gatewayObj = 'App\\Services\\Gateway\\' . $gateway->code . '\\Payment';
            $data = $gatewayObj::prepareData($deposit, $gateway);
            $data = json_decode($data);
            if (isset($data->error)) {
                return back()->with('error', $data->message);
            }

            if (isset($data->redirect)) {
                return redirect($data->redirect_url);
            }

            $page_title = 'Payment Confirm';
            return view(template() . $data->view, compact('data', 'page_title', 'deposit'));

        } catch (Throwable $exception) {
            Log::warning('Payment page could not be prepared.', [
                'exception' => $exception::class,
            ]);
            session()->flash('warning', 'We could not open the payment page. Check your deposit history before trying again.');
            return redirect()->route('user.fund.index')->with('error', 'This payment method is temporarily unavailable. Please try again later.');
        }
    }

    public function gatewayIpn(Request $request, $code, $trx = null, $type = null)
    {
        if (isset($request->m_orderid)) {
            $trx = $request->m_orderid;
        }

        if ($code == 'coinbasecommerce') {
            try {
                $gateway = Gateway::where('code', $code)->first();
                $postdata = file_get_contents('php://input');
                $res = json_decode($postdata);
                $trx = $res->event->data->metadata->trx ?? null;
                $secret = $gateway->parameters->secret ?? null;
                if (!$gateway || !$trx || !$secret) {
                    return response('Invalid payment callback.', 400);
                }

                $deposit = Deposit::with('user')->where('trx_id', $trx)->orderByDesc('id')->first();
                if (!$deposit) {
                    return response('Payment record not found.', 404);
                }

                $sentSignature = (string) $request->header('X-Cc-Webhook-Signature');
                $expectedSignature = hash_hmac('sha256', $postdata, $secret);
                if (!$sentSignature || !hash_equals($expectedSignature, $sentSignature)) {
                    return response('Invalid payment signature.', 403);
                }

                if (($res->event->type ?? null) === 'charge:confirmed' && (int) $deposit->status === 0) {
                    BasicService::preparePaymentUpgradation($deposit);
                }

                return response('Callback received.', 200);
            } catch (Throwable $exception) {
                Log::error('Coinbase payment callback could not be processed.', [
                    'exception' => $exception::class,
                ]);
                return response('Payment callback could not be processed.', 500);
            }
        }

        try {
            $gateway = Gateway::where('code', $code)->first();
            if (!$gateway) {
                throw new \RuntimeException('Invalid payment gateway.');
            }
            if (isset($trx)) {
                $deposit = Deposit::with('user')->where('trx_id', $trx)->first();
                if (!$deposit) throw new \RuntimeException('Invalid payment request.');
            }

            $gatewayObj = 'App\\Services\\Gateway\\' . $code . '\\Payment';
            $data = $gatewayObj::ipn($request, $gateway, $deposit ?? null, $trx ?? null, $type ?? null);

        } catch (Throwable $exception) {
            Log::warning('Payment provider callback could not be processed.', [
                'gateway' => $code,
                'exception' => $exception::class,
            ]);
            return response('Payment callback could not be processed.', 500);
        }
        if (isset($data['redirect'])) {
            return redirect($data['redirect'])->with($data['status'], $data['msg']);
        }
    }


    public function fromSubmit(Request $request, $trx_id)
    {
        $data = Deposit::where('trx_id', $trx_id)->orderBy('id', 'DESC')->with(['gateway', 'user'])->first();
        if (is_null($data)) {
            return redirect()->route('page')->with('error', 'Invalid Request');
        }
        if (!Auth::check() || (int) $data->user_id !== (int) Auth::id()) {
            return redirect()->route('login')->with('warning', 'Please sign in with the account that started this payment.');
        }
        if ($data->status != 0) {
            return redirect()->route('page')->with('error', 'Invalid Request');
        }

        $params = optional($data->gateway)->parameters;
        $reqData = $request->except('_token', '_method');
        $rules = [];
        if ($params !== null) {
            foreach ($params as $key => $cus) {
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

        $validator = Validator::make($reqData, $rules);
        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        $reqField = [];
        if ($params != null) {
            foreach ($request->except('_token', '_method', 'type') as $k => $v) {
                foreach ($params as $inKey => $inVal) {
                    if ($k == $inKey) {
                        if ($inVal->type == 'file' && $request->hasFile($inKey)) {
                            try {
                                $file = $this->fileUpload($request[$inKey], config('filelocation.deposit.path'), config('filesystems.default'), null, null, null, null, 40);
                                $reqField[$inKey] = [
                                    'field_name' => $inVal->field_name,
                                    'field_value' => $file['path'],
                                    'field_driver' => $file['driver'],
                                    'validation' => $inVal->validation,
                                    'type' => $inVal->type,
                                ];
                            } catch (Throwable $exp) {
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
        }

        try {
            $data->update([
                'information' => $reqField,
                'created_at' => Carbon::now(),
                'status' => 2,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Manual payment proof could not be saved.', [
                'transaction' => $data->trx_id,
                'exception' => $exception::class,
            ]);
            return back()->withInput()->with('error', 'We could not save your payment proof. Please check your deposit history before submitting again.');
        }

        $msg = [
            'username' => optional($data->user)->username,
            'amount' => currencyPosition($data->amount+0),
            'gateway' => optional($data->gateway)->name
        ];
        $action = [
            "name" => optional($data->user)->firstname . ' ' . optional($data->user)->lastname,
            "image" => getFile(optional($data->user)->image_driver, optional($data->user)->image),
            "link" => route('admin.user.payment', $data->user_id),
            "icon" => "fa fa-money-bill-alt text-white"
        ];

        try {
            $this->adminPushNotification('PAYMENT_REQUEST', $msg, $action);
            $this->adminFirebasePushNotification('PAYMENT_REQUEST', $msg, $action);
            $this->adminMail('PAYMENT_REQUEST', $msg);
        } catch (Throwable $exception) {
            Log::warning('Manual payment proof notifications failed.', [
                'transaction' => $data->trx_id,
                'exception' => $exception::class,
            ]);
        }
        session()->flash('success', 'You request has been taken.');
        return redirect()->route('user.fund.index');

    }

    public function success()
    {
        return view('success');
    }

    public function failed()
    {
        return view('failed');
    }


    public function payment(Request $request)
    {
        $validator = validator()->make($request->all(), [
            'gateway' => 'required',
            'supported_currency' => 'required'
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }

        if (!Auth::check()) {
            return redirect()->route('login')->with('warning', 'Please sign in to continue with your payment.');
        }

        try {
            $planIdToken = session()->get('plan_id');
            $amountToken = session()->get('amount');
            if (!$planIdToken || !$amountToken) {
                return redirect()->route('user.plan')->with('error', 'Your payment session expired. Please select the investment plan again.');
            }

            $planId = decrypt($planIdToken);
            $amount = decrypt($amountToken);
            $plan = ManagePlan::where('id', $planId)->where('status', 1)->first();
            if (!$plan || !is_numeric($amount) || (float) $amount <= 0) {
                return redirect()->route('user.plan')->with('error', 'This plan is unavailable. Please choose another plan.');
            }

            $checkAmountValidate = $this->validationCheck($amount, $request->gateway, $request->supported_currency, $request->supported_crypto_currency, 'payment');
            if (!is_array($checkAmountValidate) || ($checkAmountValidate['status'] ?? 'error') !== 'success') {
                return back()->with('error', $checkAmountValidate['msg'] ?? 'This payment option is temporarily unavailable. Please try again later.');
            }

            $deposit = DB::transaction(function () use ($checkAmountValidate, $amount, $plan) {
                $deposit = Deposit::create([
                    'user_id' => Auth::id(),
                    'payment_method_id' => $checkAmountValidate['data']['gateway_id'],
                    'payment_method_currency' => $checkAmountValidate['data']['currency'],
                    'amount' => $amount,
                    'percentage_charge' => $checkAmountValidate['data']['percentage_charge'],
                    'fixed_charge' => $checkAmountValidate['data']['fixed_charge'],
                    'payable_amount' => $checkAmountValidate['data']['payable_amount'],
                    'base_currency_charge' => $checkAmountValidate['data']['base_currency_charge'],
                    'payable_amount_in_base_currency' => $checkAmountValidate['data']['payable_amount_base_in_currency'],
                    'status' => 0,
                ]);
                $plan->depositable()->save($deposit);
                return $deposit;
            }, 3);
            return redirect()->route('payment.process', $deposit->trx_id);
        } catch (Throwable $exception) {
            Log::warning('Plan payment request could not be created.', [
                'exception' => $exception::class,
                'user_id' => Auth::id(),
            ]);
            return back()->with('error', 'We could not start this payment. Check your activity before trying again.');
        }

    }

}
